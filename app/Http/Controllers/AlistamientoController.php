<?php

namespace App\Http\Controllers;

use App\Models\AlistamientoPreparacionServicio;
use App\Models\AlistamientoServicioFijo;
use App\Models\AlistamientoTapiceriaPieza;
use App\Models\AlistamientoVehiculo;
use App\Models\CatalogoRepuestoAlistamiento;
use App\Models\Estado_vehiculo as EstadoVehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Patio;
use App\Models\ProveedorLavanderia;
use App\Models\ProveedorLimpiezaInteriores;
use App\Models\ProveedorPintura;
use App\Models\ProveedorPulido;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_movimiento;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\Alistamiento\AlistamientoEtapa1Service;
use App\Services\Alistamiento\AlistamientoEtapa2Service;
use App\Services\Alistamiento\AlistamientoEtapa3Service;
use App\Services\Alistamiento\AlistamientoProgresoService;
use App\Services\Alistamiento\TarifarioAlistamientoService;
use App\Services\NotificacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AlistamientoController extends Controller
{
    public function index(Request $request): Response
    {
        $usuario = $request->user();
        $esAdminOJefe = $usuario->hasAnyRole(['Administrador', 'Jefe de Alistamiento']);
        $totalItemsBase = count(AlistamientoVehiculo::CHECKLIST_BASE);

        $ordenes = AlistamientoVehiculo::query()
            ->with([
                'responsable:id,name',
                'conductor:id,name',
                'patioDestino:id_patio,nombre',
                'validacionDocumento:id,placa,categoria_ingreso,estado_revision,datos_ingreso,lugar_retiro,usuario_alistamiento_id',
                'vehiculo.marca:id_marca,nombre',
                'vehiculo.clase:id_clase,nombre',
                'vehiculo.tipoVehiculo:id_tipo_vehiculo,nombre',
                'vehiculo.color:id_color,nombre',
                'vehiculo.patio:id_patio,nombre',
                'vehiculo.estado:id_estado,nombre',
                'vehiculo.proveedor:id_proveedor,nombre',
                'vehiculo.imagenPrincipal:id_imagen_vehiculo,id_vehiculo,ruta_imagen,es_principal',
            ])
            ->withCount([
                'solicitudesCompra as alertas_compras_activas_count' => static fn ($q) => $q->whereIn('estado', ['pendiente', 'en_gestion']),
                'solicitudesCompra as compras_total_count',
                'solicitudesCompra as compras_saldadas_count' => static fn ($q) => $q->where('estado', 'comprado'),
            ])
            ->where(static function ($query): void {
                $query->whereIn('estado', ['listo_para_retirar', 'pendiente_retiro', 'pendiente_validacion_documental'])
                    ->orWhere(static function ($sub): void {
                        $sub->whereIn('estado', ['pendiente', 'en_proceso'])
                            ->whereHas('vehiculo.estado', static fn ($q) => $q->where('nombre', 'En Alistamiento'));
                    });
            })
            ->orderByRaw("CASE estado WHEN 'listo_para_retirar' THEN 1 WHEN 'pendiente_retiro' THEN 2 WHEN 'pendiente' THEN 3 WHEN 'en_proceso' THEN 4 WHEN 'pendiente_validacion_documental' THEN 5 ELSE 6 END")
            ->orderByDesc('created_at')
            ->get();

        $ordenesSinVehiculo = $ordenes->filter(static fn (AlistamientoVehiculo $o): bool => $o->vehiculo === null);
        $marcasPorId = $ordenesSinVehiculo->isNotEmpty()
            ? DB::table('marca_vehiculos')->pluck('nombre', 'id_marca')
            : collect();
        $clasesPorId = $ordenesSinVehiculo->isNotEmpty()
            ? DB::table('clase_vehiculos')->pluck('nombre', 'id_clase')
            : collect();
        $coloresPorId = $ordenesSinVehiculo->isNotEmpty()
            ? DB::table('color_vehiculos')->pluck('nombre', 'id_color')
            : collect();
        $proveedoresPorId = $ordenesSinVehiculo->isNotEmpty()
            ? DB::table('proveedores')->pluck('nombre', 'id_proveedor')
            : collect();

        $placasOrdenes = $ordenes->pluck('id_vehiculo')->filter()->unique()->values()->all();
        $serviciosEtapa2PorPlaca = Schema::hasTable('alistamiento_preparacion_servicios')
            ? AlistamientoPreparacionServicio::query()
                ->with('saldadoPor:id,name')
                ->when($placasOrdenes !== [], static fn ($q) => $q->whereIn('id_vehiculo', $placasOrdenes))
                ->get()
                ->groupBy('id_vehiculo')
                ->map(static fn ($grupo) => $grupo->keyBy('tipo_servicio'))
            : collect();

        $placasYaListadas = [];
        $listado = collect();

        foreach ($ordenes as $orden) {
            $vehiculo = $orden->vehiculo;
            $validacion = $orden->validacionDocumento;
            $datosIngreso = is_array($validacion?->datos_ingreso) ? $validacion->datos_ingreso : [];

            $placa = $vehiculo?->id_vehiculo ?? $orden->placa_referencia ?? $validacion?->placa ?? 'SIN-PLACA';
            if ($vehiculo !== null) {
                $placasYaListadas[$vehiculo->id_vehiculo] = true;
            }

            $tipoVehiculoNombre = $vehiculo?->tipoVehiculo?->nombre
                ?? (is_string($datosIngreso['tipo_vehiculo'] ?? null) ? $datosIngreso['tipo_vehiculo'] : null);
            $claseNombre = $vehiculo?->clase?->nombre
                ?? ($clasesPorId[$datosIngreso['id_clase'] ?? null] ?? null);
            $requierePalancas = AlistamientoVehiculo::requierePalancas($tipoVehiculoNombre, $claseNombre);

            $checklist = $orden->checklistNormalizado();
            $completados = count(array_filter($checklist));
            $checklistSencillo = AlistamientoVehiculo::normalizarChecklistSencillo(
                is_array($orden->checklist_sencillo) ? $orden->checklist_sencillo : [],
                $requierePalancas,
            );
            $checklistDocumentacion = AlistamientoVehiculo::normalizarChecklistDocumentacion(
                is_array($orden->checklist_sencillo['documentacion'] ?? null)
                    ? $orden->checklist_sencillo['documentacion']
                    : [],
            );
            $checklistCompletoGuardado = is_array($orden->checklist_completo) ? $orden->checklist_completo : [];

            $fueEntregadoPorConductor = $orden->entregado_alistamiento_en !== null
                || $orden->fecha_recepcion_fisica !== null;

            $tipoChecklist = in_array(
                $orden->tipo_checklist,
                [AlistamientoVehiculo::TIPO_CHECKLIST_SIMPLIFICADO, AlistamientoVehiculo::TIPO_CHECKLIST_COMPLETO],
                true,
            )
                ? $orden->tipo_checklist
                : ($fueEntregadoPorConductor
                    ? AlistamientoVehiculo::determinarTipoChecklist(
                        $checklist,
                        (string) ($checklistCompletoGuardado['repuestos_requeridos'] ?? ''),
                    )
                    : null);

            $fotosGuardadas = is_array($orden->fotos_recepcion) ? array_values($orden->fotos_recepcion) : [];
            $fotosRecepcion = [];
            foreach ($fotosGuardadas as $indice => $rutaFoto) {
                if (is_string($rutaFoto) && trim($rutaFoto) !== '') {
                    $fotosRecepcion[] = [
                        'indice' => $indice,
                        'url' => route('alistamiento.fotos.ver', [$orden->id_alistamiento, $indice]),
                    ];
                }
            }

            $fechaInicio = $orden->fecha_inicio ?? $orden->created_at;
            $rutaImagen = $vehiculo?->imagenPrincipal?->ruta_imagen;

            $imagenUrl = null;
            if (is_string($rutaImagen) && trim($rutaImagen) !== '') {
                $imagenUrl = str_starts_with($rutaImagen, 'http://') || str_starts_with($rutaImagen, 'https://')
                    ? $rutaImagen
                    : Storage::disk('public')->url($rutaImagen);
            }

            $marcaNombre = $vehiculo?->marca?->nombre
                ?? ($marcasPorId[$datosIngreso['id_marca'] ?? null] ?? null)
                ?? ($datosIngreso['marca_nombre'] ?? 'Sin marca');
            $colorNombre = $vehiculo?->color?->nombre
                ?? ($coloresPorId[$datosIngreso['id_color'] ?? null] ?? null)
                ?? ($datosIngreso['color_nombre'] ?? 'Sin color');
            $proveedorNombre = $vehiculo?->proveedor?->nombre
                ?? ($proveedoresPorId[$datosIngreso['id_proveedor'] ?? null] ?? null);

            $inspeccionEtapa1Norm = AlistamientoEtapa1Service::normalizarInspeccion(
                is_array($orden->inspeccion_etapa1) ? $orden->inspeccion_etapa1 : [],
            );
            $etapa2Bloques = AlistamientoEtapa2Service::construirBloquesParaVehiculo(
                $vehiculo?->id_vehiculo,
                $checklistSencillo,
                $vehiculo !== null
                    ? ($serviciosEtapa2PorPlaca->get($vehiculo->id_vehiculo) ?? collect())
                    : collect(),
            );
            $etapa3Bloques = AlistamientoEtapa3Service::construirBloquesParaVehiculo(
                $vehiculo?->id_vehiculo,
                $vehiculo !== null
                    ? ($serviciosEtapa2PorPlaca->get($vehiculo->id_vehiculo) ?? collect())
                    : collect(),
            );
            $categoriaIngresoItem = $vehiculo?->metodo_ingreso ?? $validacion?->categoria_ingreso ?? 'particular';
            $idPatioItem = $orden->patio_destino_id
                ?? ($vehiculo?->patio?->nombre === 'Alistamiento' ? null : $vehiculo?->id_patio);
            $patioDestinoNombreItem = $orden->patioDestino?->nombre ?? $vehiculo?->patio?->nombre;
            $estadoVehiculoItem = $vehiculo?->estado?->nombre ?? 'En Validación Documental';
            $comprasPendientesItem = (int) ($orden->alertas_compras_activas_count ?? 0);
            $comprasTotalItem = (int) ($orden->compras_total_count ?? 0);
            $comprasSaldadasItem = (int) ($orden->compras_saldadas_count ?? 0);

            $progresoEtapas = AlistamientoProgresoService::calcular(
                $categoriaIngresoItem,
                $orden->estado,
                $estadoVehiculoItem,
                $orden->etapa1_guardada_en !== null,
                $inspeccionEtapa1Norm,
                $comprasTotalItem,
                $comprasSaldadasItem,
                $comprasPendientesItem,
                $etapa2Bloques,
                $etapa3Bloques,
                $orden->nivel_combustible,
                $idPatioItem !== null ? (int) $idPatioItem : null,
                $patioDestinoNombreItem,
            );

            $listado->push([
                'id_alistamiento' => $orden->id_alistamiento,
                'id_vehiculo' => $vehiculo?->id_vehiculo,
                'placa' => $placa,
                'en_validacion_documental' => $vehiculo === null,
                'categoria_ingreso' => $categoriaIngresoItem,
                'marca' => $marcaNombre,
                'id_clase' => $vehiculo?->id_clase !== null
                    ? (int) $vehiculo->id_clase
                    : (isset($datosIngreso['id_clase']) ? (int) $datosIngreso['id_clase'] : null),
                'clase' => $claseNombre ?? 'Sin clase',
                'tipo_vehiculo' => $tipoVehiculoNombre ?? $claseNombre ?? 'Estándar',
                'requiere_palancas' => $requierePalancas,
                'modelo' => $vehiculo?->modelo ?? ($datosIngreso['modelo'] ?? 'Sin modelo'),
                'anio' => $vehiculo?->anio ?? ($datosIngreso['anio'] ?? null),
                'color' => $colorNombre,
                'patio' => $vehiculo?->patio?->nombre ?? 'Alistamiento',
                'id_patio' => $idPatioItem,
                'proveedor_nombre' => $proveedorNombre,
                'lugar_retiro' => $orden->lugar_retiro ?? $vehiculo?->lugar_retiro ?? $validacion?->lugar_retiro,
                'conductor_nombre' => $orden->conductor?->name,
                'patio_destino_nombre' => $patioDestinoNombreItem,
                'entregado_alistamiento_en' => $orden->entregado_alistamiento_en?->format('d/m/Y H:i'),
                'fecha_planificada_retiro' => $orden->fecha_planificada_retiro?->format('Y-m-d\TH:i'),
                'fecha_planificada_texto' => $orden->fecha_planificada_retiro?->format('d/m/Y H:i'),
                'retiro_confirmado_en' => $orden->retiro_confirmado_en?->format('d/m/Y H:i'),
                'fecha_recepcion_fisica' => $orden->fecha_recepcion_fisica?->format('d/m/Y H:i'),
                'kilometraje' => $vehiculo?->kilometraje,
                'imagen_url' => $imagenUrl,
                'estado_vehiculo' => $estadoVehiculoItem,
                'estado_alistamiento' => $orden->estado,
                'prioridad' => $orden->prioridad ?: 'media',
                'tipo_checklist' => $tipoChecklist,
                'responsable_nombre' => $orden->responsable?->name,
                'observaciones' => $orden->observaciones ?? '',
                'checklist' => $checklist,
                'checklist_sencillo' => $checklistSencillo,
                'checklist_documentacion' => $checklistDocumentacion,
                'checklist_completo' => [
                    'items' => $checklist,
                    'repuestos_requeridos' => (string) ($checklistCompletoGuardado['repuestos_requeridos'] ?? ''),
                ],
                'inspeccion_etapa1' => $inspeccionEtapa1Norm,
                'etapa1_guardada_en' => $orden->etapa1_guardada_en?->format('d/m/Y H:i'),
                'etapa2_servicios' => $etapa2Bloques,
                'etapa3_servicios' => $etapa3Bloques,
                'nivel_combustible' => $orden->nivel_combustible,
                'alerta_combustible_enviada' => (bool) $orden->alerta_combustible_enviada,
                'progreso_etapas' => $progresoEtapas,
                'fotos_recepcion' => $fotosRecepcion,
                'alertas_compras_activas_count' => $comprasPendientesItem,
                'completados_count' => $completados,
                'total_items' => $totalItemsBase,
                'fecha_inicio' => $fechaInicio?->toDateTimeString(),
                'tiempo_en_alistamiento' => $fechaInicio?->diffForHumans(now(), true) ?? 'Recién ingresado',
            ]);
        }

        // Respaldo para vehículos en estado "En Alistamiento" sin fila en alistamientos_vehiculos
        $vehiculosSinOrden = Vehiculo::query()
            ->with([
                'marca:id_marca,nombre',
                'clase:id_clase,nombre',
                'tipoVehiculo:id_tipo_vehiculo,nombre',
                'color:id_color,nombre',
                'patio:id_patio,nombre',
                'estado:id_estado,nombre',
                'proveedor:id_proveedor,nombre',
                'imagenPrincipal:id_imagen_vehiculo,id_vehiculo,ruta_imagen,es_principal',
            ])
            ->whereHas('estado', static fn ($q) => $q->where('nombre', 'En Alistamiento'))
            ->whereDoesntHave('alistamiento', static fn ($q) => $q->whereIn('estado', ['pendiente_validacion_documental', 'listo_para_retirar', 'pendiente_retiro', 'en_traslado']))
            ->when($placasYaListadas !== [], static fn ($q) => $q->whereNotIn('id_vehiculo', array_keys($placasYaListadas)))
            ->orderByDesc('created_at')
            ->get();

        $placasSinOrden = $vehiculosSinOrden->pluck('id_vehiculo')->filter()->values()->all();
        $serviciosSinOrdenPorPlaca = ($placasSinOrden !== [] && Schema::hasTable('alistamiento_preparacion_servicios'))
            ? AlistamientoPreparacionServicio::query()
                ->with('saldadoPor:id,name')
                ->whereIn('id_vehiculo', $placasSinOrden)
                ->get()
                ->groupBy('id_vehiculo')
                ->map(static fn ($grupo) => $grupo->keyBy('tipo_servicio'))
            : collect();

        foreach ($vehiculosSinOrden as $vehiculo) {
            $tipoVehiculoNombre = $vehiculo->tipoVehiculo?->nombre;
            $claseNombre = $vehiculo->clase?->nombre;
            $requierePalancas = AlistamientoVehiculo::requierePalancas($tipoVehiculoNombre, $claseNombre);

            $rutaImagen = $vehiculo->imagenPrincipal?->ruta_imagen;
            $imagenUrl = is_string($rutaImagen) && trim($rutaImagen) !== ''
                ? (str_starts_with($rutaImagen, 'http://') || str_starts_with($rutaImagen, 'https://')
                    ? $rutaImagen
                    : Storage::disk('public')->url($rutaImagen))
                : null;

            $checklistVacio = array_fill_keys(array_keys(AlistamientoVehiculo::CHECKLIST_BASE), false);

            $etapa2SinOrden = AlistamientoEtapa2Service::construirBloquesParaVehiculo(
                $vehiculo->id_vehiculo,
                AlistamientoVehiculo::checklistSencilloPorDefecto($requierePalancas),
                $serviciosSinOrdenPorPlaca->get($vehiculo->id_vehiculo) ?? collect(),
            );
            $etapa3SinOrden = AlistamientoEtapa3Service::construirBloquesParaVehiculo(
                $vehiculo->id_vehiculo,
                $serviciosSinOrdenPorPlaca->get($vehiculo->id_vehiculo) ?? collect(),
            );
            $idPatioSinOrden = $vehiculo->patio?->nombre === 'Alistamiento' ? null : $vehiculo->id_patio;
            $progresoSinOrden = AlistamientoProgresoService::calcular(
                $vehiculo->metodo_ingreso ?? 'particular',
                'pendiente',
                $vehiculo->estado?->nombre ?? 'En Alistamiento',
                false,
                AlistamientoEtapa1Service::inspeccionPorDefecto(),
                0,
                0,
                0,
                $etapa2SinOrden,
                $etapa3SinOrden,
                null,
                $idPatioSinOrden !== null ? (int) $idPatioSinOrden : null,
                $vehiculo->patio?->nombre,
            );

            $listado->push([
                'id_alistamiento' => null,
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'placa' => $vehiculo->id_vehiculo,
                'en_validacion_documental' => false,
                'categoria_ingreso' => $vehiculo->metodo_ingreso ?? 'particular',
                'marca' => $vehiculo->marca?->nombre ?? 'Sin marca',
                'id_clase' => $vehiculo->id_clase !== null ? (int) $vehiculo->id_clase : null,
                'clase' => $claseNombre ?? 'Sin clase',
                'tipo_vehiculo' => $tipoVehiculoNombre ?? $claseNombre ?? 'Estándar',
                'requiere_palancas' => $requierePalancas,
                'modelo' => $vehiculo->modelo,
                'anio' => $vehiculo->anio,
                'color' => $vehiculo->color?->nombre ?? 'Sin color',
                'patio' => $vehiculo->patio?->nombre ?? 'Alistamiento',
                'id_patio' => $idPatioSinOrden,
                'proveedor_nombre' => $vehiculo->proveedor?->nombre,
                'lugar_retiro' => $vehiculo->lugar_retiro,
                'fecha_planificada_retiro' => null,
                'fecha_planificada_texto' => null,
                'retiro_confirmado_en' => null,
                'fecha_recepcion_fisica' => null,
                'kilometraje' => $vehiculo->kilometraje,
                'imagen_url' => $imagenUrl,
                'estado_vehiculo' => $vehiculo->estado?->nombre ?? 'En Alistamiento',
                'estado_alistamiento' => 'pendiente',
                'prioridad' => 'media',
                'tipo_checklist' => null,
                'responsable_nombre' => null,
                'observaciones' => '',
                'checklist' => $checklistVacio,
                'checklist_sencillo' => AlistamientoVehiculo::checklistSencilloPorDefecto($requierePalancas),
                'checklist_documentacion' => AlistamientoVehiculo::checklistDocumentacionPorDefecto(),
                'checklist_completo' => [
                    'items' => $checklistVacio,
                    'repuestos_requeridos' => '',
                ],
                'inspeccion_etapa1' => AlistamientoEtapa1Service::inspeccionPorDefecto(),
                'etapa1_guardada_en' => null,
                'etapa2_servicios' => $etapa2SinOrden,
                'etapa3_servicios' => $etapa3SinOrden,
                'nivel_combustible' => null,
                'alerta_combustible_enviada' => false,
                'progreso_etapas' => $progresoSinOrden,
                'fotos_recepcion' => [],
                'alertas_compras_activas_count' => 0,
                'completados_count' => 0,
                'total_items' => $totalItemsBase,
                'fecha_inicio' => $vehiculo->created_at?->toDateTimeString(),
                'tiempo_en_alistamiento' => $vehiculo->created_at?->diffForHumans(now(), true) ?? 'Recién ingresado',
            ]);
        }

        $checklistCatalogo = [];
        foreach (AlistamientoVehiculo::CHECKLIST_BASE as $clave => $etiqueta) {
            $checklistCatalogo[] = [
                'clave' => $clave,
                'etiqueta' => $etiqueta,
            ];
        }

        $catalogoItems = Schema::hasTable('catalogo_repuestos_alistamiento')
            ? CatalogoRepuestoAlistamiento::query()
                ->where('activo', true)
                ->orderBy('nombre')
                ->get(['id', 'nombre', 'categoria', 'requiere_estado_llanta'])
            : collect();

        $tapiceriaPiezas = Schema::hasTable('alistamiento_tapiceria_piezas')
            ? AlistamientoTapiceriaPieza::query()
                ->with('proveedor:id_proveedor,nombre')
                ->where('activo', true)
                ->orderBy('id')
                ->get()
                ->map(static fn (AlistamientoTapiceriaPieza $p): array => [
                    'id' => $p->id,
                    'clave' => $p->clave,
                    'nombre' => $p->nombre,
                    'proveedor_nombre' => $p->proveedor?->nombre,
                    'tarifa_unitaria_proveedor' => $p->tarifa_unitaria_proveedor !== null ? (float) $p->tarifa_unitaria_proveedor : null,
                ])
                ->values()
            : collect();

        $servicioVolanteModel = Schema::hasTable('alistamiento_servicios_fijos')
            ? AlistamientoServicioFijo::query()
                ->with('proveedor:id_proveedor,nombre')
                ->where('clave', 'volante')
                ->where('activo', true)
                ->first()
            : null;

        $estadosLlantaCatalogo = [];
        foreach (CatalogoRepuestoAlistamiento::ESTADOS_LLANTA_REQUERIDA as $clave => $etiqueta) {
            $estadosLlantaCatalogo[] = ['clave' => $clave, 'etiqueta' => $etiqueta];
        }

        $proveedoresLavanderia = Schema::hasTable('proveedores_lavanderia')
            ? ProveedorLavanderia::query()
                ->where('activo', true)
                ->orderBy('nombre')
                ->get(['id', 'nombre', 'telefono', 'tarifa_referencial'])
                ->map(static fn (ProveedorLavanderia $p): array => [
                    'id' => $p->id,
                    'nombre' => $p->nombre,
                    'telefono' => $p->telefono,
                    'tarifa_referencial' => $p->tarifa_referencial !== null ? (float) $p->tarifa_referencial : null,
                ])
                ->values()
            : collect();

        $proveedoresPintura = Schema::hasTable('proveedores_pintura')
            ? ProveedorPintura::query()
                ->where('activo', true)
                ->orderBy('nombre')
                ->get(['id', 'nombre', 'telefono', 'tarifa_por_pieza'])
                ->map(static fn (ProveedorPintura $p): array => [
                    'id' => $p->id,
                    'nombre' => $p->nombre,
                    'telefono' => $p->telefono,
                    'tarifa_por_pieza' => $p->tarifa_por_pieza !== null ? (float) $p->tarifa_por_pieza : null,
                ])
                ->values()
            : collect();

        $proveedoresPulido = Schema::hasTable('proveedores_pulido')
            ? ProveedorPulido::query()
                ->where('activo', true)
                ->orderBy('nombre')
                ->get(['id', 'nombre', 'telefono', 'tarifa_referencial'])
                ->map(static fn (ProveedorPulido $p): array => [
                    'id' => $p->id,
                    'nombre' => $p->nombre,
                    'telefono' => $p->telefono,
                    'tarifa_referencial' => $p->tarifa_referencial !== null ? (float) $p->tarifa_referencial : null,
                ])
                ->values()
            : collect();

        $proveedoresLimpiezaInteriores = Schema::hasTable('proveedores_limpieza_interiores')
            ? ProveedorLimpiezaInteriores::query()
                ->where('activo', true)
                ->orderBy('nombre')
                ->get(['id', 'nombre', 'telefono', 'tarifa_referencial'])
                ->map(static fn (ProveedorLimpiezaInteriores $p): array => [
                    'id' => $p->id,
                    'nombre' => $p->nombre,
                    'telefono' => $p->telefono,
                    'tarifa_referencial' => $p->tarifa_referencial !== null ? (float) $p->tarifa_referencial : null,
                ])
                ->values()
            : collect();

        return Inertia::render('Alistamiento/Index', [
            'vehiculos' => $listado->values(),
            'patios' => Patio::query()
                ->where('nombre', '!=', 'Alistamiento')
                ->orderBy('nombre')
                ->get(['id_patio', 'nombre']),
            'usuariosConductor' => User::query()
                ->whereHas('roles', static fn ($q) => $q->where('name', 'Conductor'))
                ->orderBy('name')
                ->get(['id', 'name', 'email']),
            'checklistCatalogo' => $checklistCatalogo,
            'catalogoRepuestos' => $catalogoItems
                ->where('categoria', CatalogoRepuestoAlistamiento::CATEGORIA_REPUESTO)
                ->values(),
            'catalogoAccesorios' => $catalogoItems
                ->where('categoria', CatalogoRepuestoAlistamiento::CATEGORIA_ACCESORIO)
                ->values(),
            'catalogoTapiceriaPiezas' => $tapiceriaPiezas,
            'servicioVolante' => $servicioVolanteModel ? [
                'nombre' => $servicioVolanteModel->nombre,
                'proveedor_nombre' => $servicioVolanteModel->proveedor?->nombre,
                'valor_fijo' => $servicioVolanteModel->valor_fijo !== null ? (float) $servicioVolanteModel->valor_fijo : null,
            ] : null,
            'estadosLlantaCatalogo' => $estadosLlantaCatalogo,
            'proveedoresLavanderia' => $proveedoresLavanderia,
            'proveedoresPintura' => $proveedoresPintura,
            'proveedoresPulido' => $proveedoresPulido,
            'proveedoresLimpiezaInteriores' => $proveedoresLimpiezaInteriores,
            'proveedoresEtapa1' => TarifarioAlistamientoService::obtenerProveedoresEtapa1ConTarifas(),
            'resumen' => [
                'total' => $listado->count(),
                'pendientes_validacion' => $listado->where('estado_alistamiento', 'pendiente_validacion_documental')->count(),
                'listos_retiro' => $listado->where('estado_alistamiento', 'listo_para_retirar')->count(),
                'pendientes_retiro' => $listado->where('estado_alistamiento', 'pendiente_retiro')->count(),
                'esperando_retiro' => $listado->whereIn('estado_alistamiento', ['listo_para_retirar', 'pendiente_retiro'])->count(),
                'con_pendientes_servicios' => $listado->filter(static fn (array $v): bool => (bool) ($v['progreso_etapas']['tiene_pendientes_compras_o_servicios'] ?? false))->count(),
                'listos_para_patio' => $listado->filter(static fn (array $v): bool => (bool) ($v['progreso_etapas']['listo_para_etapa4'] ?? false))->count(),
                'pendientes' => $listado->where('estado_alistamiento', 'pendiente')->count(),
                'en_proceso' => $listado->where('estado_alistamiento', 'en_proceso')->count(),
            ],
            'success' => session('success'),
        ]);
    }

    public function asignarConductor(Request $request, AlistamientoVehiculo $alistamiento): RedirectResponse
    {
        $alistamiento->loadMissing(['vehiculo', 'validacionDocumento']);
        $categoria = strtolower(trim((string) (
            $alistamiento->vehiculo?->metodo_ingreso
            ?? $alistamiento->validacionDocumento?->categoria_ingreso
            ?? 'particular'
        )));

        abort_if(
            $categoria === 'particular',
            409,
            'Los vehículos de categoría Particular ya se encuentran en instalaciones y no requieren asignación de Conductor.',
        );

        abort_unless(
            $alistamiento->estado === 'listo_para_retirar',
            409,
            'Esta unidad aún está pendiente de validación documental y confirmación manual de Listo para Retirar.',
        );

        $validated = $request->validate([
            'conductor_user_id' => ['required', 'integer', 'exists:users,id'],
            'prioridad' => ['nullable', 'string', 'in:alta,media,baja'],
        ], [
            'conductor_user_id.required' => 'Debes seleccionar un Conductor para asignar el retiro.',
            'prioridad.in' => 'La prioridad debe ser Alta, Media o Baja.',
        ]);

        $prioridad = (string) ($validated['prioridad'] ?? 'media');
        $conductor = User::query()->findOrFail((int) $validated['conductor_user_id']);

        DB::transaction(function () use ($alistamiento, $conductor, $prioridad): void {
            $ordenBloqueada = AlistamientoVehiculo::query()
                ->with(['validacionDocumento', 'vehiculo'])
                ->whereKey($alistamiento->id_alistamiento)
                ->lockForUpdate()
                ->firstOrFail();

            $ordenBloqueada->update([
                'conductor_user_id' => $conductor->id,
                'estado' => 'pendiente_retiro',
                'prioridad' => $prioridad,
            ]);

            if ($ordenBloqueada->validacionDocumento !== null) {
                $ordenBloqueada->validacionDocumento->update([
                    'usuario_conductor_id' => $conductor->id,
                ]);
            }

            if ($ordenBloqueada->vehiculo !== null) {
                $ordenBloqueada->vehiculo->update([
                    'usuario_conductor_id' => $conductor->id,
                ]);
            }
        });

        $placa = $alistamiento->id_vehiculo ?? $alistamiento->placa_referencia ?? "#{$alistamiento->id_alistamiento}";
        $etiquetaPrioridad = match ($prioridad) {
            'alta' => 'Alta',
            'baja' => 'Baja',
            default => 'Media',
        };

        NotificacionService::enviarAUsuario($conductor, [
            'categoria' => 'conductor_asignado',
            'prioridad' => $prioridad,
            'titulo' => "Nuevo retiro asignado: {$placa} (Prioridad {$etiquetaPrioridad})",
            'mensaje' => "Se te asignó el retiro del vehículo {$placa}. Ingresa al módulo Conductor para planificar y registrar la recepción.",
            'url_accion' => '/conductor',
            'referencia_placa' => $placa,
            'actor_nombre' => $request->user()?->name ?? 'Sistema',
        ]);

        return back()->with(
            'success',
            "Conductor {$conductor->name} asignado para retirar {$placa} (Prioridad {$etiquetaPrioridad}). La orden ya está disponible en su módulo Conductor.",
        );
    }

    public function planificarRetiro(Request $request, AlistamientoVehiculo $alistamiento): RedirectResponse
    {
        $usuario = $request->user();
        $esAdminOJefe = $usuario->hasAnyRole(['Administrador', 'Jefe de Alistamiento']);

        abort_unless(
            $esAdminOJefe || $alistamiento->user_id === null || $alistamiento->user_id === $usuario->id,
            403,
            'No tienes permiso para gestionar el retiro de esta orden asignada a otro usuario.',
        );

        $validated = $request->validate([
            'fecha_planificada_retiro' => ['nullable', 'date'],
            'confirmar_retiro' => ['nullable', 'boolean'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ]);

        $confirmarRetiro = (bool) ($validated['confirmar_retiro'] ?? false);
        $observaciones = isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
            ? trim((string) $validated['observaciones'])
            : $alistamiento->observaciones;

        DB::transaction(function () use ($usuario, $alistamiento, $validated, $confirmarRetiro, $observaciones): void {
            $ordenBloqueada = AlistamientoVehiculo::query()
                ->with('vehiculo.estado:id_estado,nombre')
                ->whereKey($alistamiento->id_alistamiento)
                ->lockForUpdate()
                ->firstOrFail();

            $datosActualizar = [
                'user_id' => $ordenBloqueada->user_id ?? $usuario->id,
                'observaciones' => $observaciones,
            ];

            if (! empty($validated['fecha_planificada_retiro'])) {
                $datosActualizar['fecha_planificada_retiro'] = $validated['fecha_planificada_retiro'];
            }

            if ($confirmarRetiro) {
                $datosActualizar['retiro_confirmado_en'] = now();

                if ($ordenBloqueada->id_vehiculo !== null) {
                    $estadoVehiculo = $ordenBloqueada->vehiculo?->estado?->nombre;
                    if ($estadoVehiculo === 'En Alistamiento') {
                        $datosActualizar['estado'] = 'pendiente';
                    } else {
                        $datosActualizar['estado'] = 'completado';
                        $datosActualizar['fecha_finalizacion'] = now();
                    }

                    $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Retiro Físico Confirmado']);
                    Movimientos_vehiculo::create([
                        'id_vehiculo' => $ordenBloqueada->id_vehiculo,
                        'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                        'id_usuario' => $usuario->id,
                        'descripcion' => sprintf(
                            'Retiro físico confirmado por %s (ID: %d) desde %s.%s',
                            $usuario->name,
                            $usuario->id,
                            $ordenBloqueada->lugar_retiro ?: 'ubicación registrada',
                            $observaciones ? " Observaciones: {$observaciones}." : '',
                        ),
                        'fecha_movimiento' => now(),
                    ]);
                }
            }

            $ordenBloqueada->update($datosActualizar);
        });

        $placaTexto = $alistamiento->id_vehiculo ?? $alistamiento->placa_referencia ?? "#{$alistamiento->id_alistamiento}";

        return back()->with(
            'success',
            $confirmarRetiro
                ? "Retiro físico confirmado para {$placaTexto}."
                : "Planificación de retiro guardada para {$placaTexto}.",
        );
    }

    public function registrarRecepcion(Request $request, AlistamientoVehiculo $alistamiento): RedirectResponse
    {
        $usuario = $request->user();
        $esAdminOJefe = $usuario->hasAnyRole(['Administrador', 'Jefe de Alistamiento']);

        abort_unless(
            $esAdminOJefe || $alistamiento->user_id === null || $alistamiento->user_id === $usuario->id,
            403,
            'No tienes permiso para registrar la recepción física de esta orden.',
        );

        $validated = $request->validate([
            'checklist_sencillo' => ['nullable', 'array'],
            'checklist_completo' => ['nullable', 'array'],
            'checklist_completo.items' => ['nullable', 'array'],
            'checklist_completo.items.*' => ['nullable'],
            'checklist_completo.repuestos_requeridos' => ['nullable', 'string', 'max:2000'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'fotos_recepcion' => ['nullable', 'array', 'max:15'],
            'fotos_recepcion.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $disk = config('filesystems.default', 'r2');
        $nuevasRutasFotos = [];
        $fotosSubidas = $request->file('fotos_recepcion', []);

        if (is_array($fotosSubidas)) {
            foreach ($fotosSubidas as $foto) {
                $ruta = $foto->store("alistamientos/{$alistamiento->id_alistamiento}/recepcion", $disk);
                if (is_string($ruta)) {
                    $nuevasRutasFotos[] = $ruta;
                }
            }
        }

        $alertaGenerada = false;

        try {
            DB::transaction(function () use (
                $usuario,
                $alistamiento,
                $validated,
                $nuevasRutasFotos,
                &$alertaGenerada,
            ): void {
                $ordenBloqueada = AlistamientoVehiculo::query()
                    ->with([
                        'vehiculo.tipoVehiculo:id_tipo_vehiculo,nombre',
                        'vehiculo.clase:id_clase,nombre',
                        'vehiculo.estado:id_estado,nombre',
                        'validacionDocumento:id,datos_ingreso',
                    ])
                    ->whereKey($alistamiento->id_alistamiento)
                    ->lockForUpdate()
                    ->firstOrFail();

                $datosIngreso = is_array($ordenBloqueada->validacionDocumento?->datos_ingreso)
                    ? $ordenBloqueada->validacionDocumento->datos_ingreso
                    : [];
                $tipoVehiculo = $ordenBloqueada->vehiculo?->tipoVehiculo?->nombre
                    ?? (is_string($datosIngreso['tipo_vehiculo'] ?? null) ? $datosIngreso['tipo_vehiculo'] : null);
                $claseNombre = $ordenBloqueada->vehiculo?->clase?->nombre;
                $requierePalancas = AlistamientoVehiculo::requierePalancas($tipoVehiculo, $claseNombre);

                $sencilloNormalizado = AlistamientoVehiculo::normalizarChecklistSencillo(
                    is_array($validated['checklist_sencillo'] ?? null) ? $validated['checklist_sencillo'] : [],
                    $requierePalancas,
                );

                $itemsCompleto = $this->normalizarChecklist(
                    is_array($validated['checklist_completo']['items'] ?? null)
                        ? $validated['checklist_completo']['items']
                        : $ordenBloqueada->checklistNormalizado(),
                );
                $repuestosRequeridos = trim((string) ($validated['checklist_completo']['repuestos_requeridos'] ?? ''));

                $completoNormalizado = [
                    'items' => $itemsCompleto,
                    'repuestos_requeridos' => $repuestosRequeridos,
                ];

                $fotosExistentes = is_array($ordenBloqueada->fotos_recepcion)
                    ? array_values($ordenBloqueada->fotos_recepcion)
                    : [];
                $fotosFinales = array_values(array_merge($fotosExistentes, $nuevasRutasFotos));

                $observaciones = isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
                    ? trim((string) $validated['observaciones'])
                    : null;

                $nuevoEstado = $ordenBloqueada->estado;
                if ($nuevoEstado === 'pendiente_retiro' && $ordenBloqueada->id_vehiculo !== null) {
                    $nuevoEstado = $ordenBloqueada->vehiculo?->estado?->nombre === 'En Alistamiento'
                        ? 'en_proceso'
                        : 'pendiente_retiro';
                } elseif ($nuevoEstado === 'pendiente') {
                    $nuevoEstado = 'en_proceso';
                }

                $ordenBloqueada->update([
                    'user_id' => $ordenBloqueada->user_id ?? $usuario->id,
                    'estado' => $nuevoEstado,
                    'checklist_verificacion' => $itemsCompleto,
                    'checklist_sencillo' => $sencilloNormalizado,
                    'checklist_completo' => $completoNormalizado,
                    'fotos_recepcion' => $fotosFinales,
                    'observaciones' => $observaciones,
                    'retiro_confirmado_en' => $ordenBloqueada->retiro_confirmado_en ?? now(),
                    'fecha_recepcion_fisica' => $ordenBloqueada->fecha_recepcion_fisica ?? now(),
                ]);

                // Detectar faltantes o fallas y generar/actualizar alerta automática en Compras
                $itemsFaltantes = AlistamientoVehiculo::extraerItemsFaltantesParaCompras(
                    $sencilloNormalizado,
                    $completoNormalizado,
                    $requierePalancas,
                );

                $resumenCompras = SolicitudCompraAlistamiento::sincronizarDesdeRecepcion(
                    $usuario,
                    $ordenBloqueada,
                    $itemsFaltantes,
                    'Alistamiento - Recepción',
                    $observaciones,
                );
                $alertaGenerada = $resumenCompras['total'] > 0;

                if ($ordenBloqueada->id_vehiculo !== null) {
                    $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Recepción Física en Alistamiento']);
                    Movimientos_vehiculo::create([
                        'id_vehiculo' => $ordenBloqueada->id_vehiculo,
                        'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                        'id_usuario' => $usuario->id,
                        'descripcion' => sprintf(
                            'Recepción física registrada por %s (ID: %d) · %d foto(s) de evidencia.%s',
                            $usuario->name,
                            $usuario->id,
                            count($fotosFinales),
                            $alertaGenerada ? ' Se generó alerta automática en Compras por faltantes/repuestos.' : '',
                        ),
                        'fecha_movimiento' => now(),
                    ]);
                }
            });
        } catch (Throwable $exception) {
            if ($nuevasRutasFotos !== []) {
                try {
                    Storage::disk($disk)->delete($nuevasRutasFotos);
                } catch (Throwable $cleanupException) {
                    Log::warning('No se pudieron eliminar fotos temporales de recepción tras fallo.', [
                        'id_alistamiento' => $alistamiento->id_alistamiento,
                        'error' => $cleanupException->getMessage(),
                    ]);
                }
            }

            throw $exception;
        }

        $placaTexto = $alistamiento->id_vehiculo ?? $alistamiento->placa_referencia ?? "#{$alistamiento->id_alistamiento}";

        return back()->with(
            'success',
            $alertaGenerada
                ? "Recepción física guardada para {$placaTexto}. Se envió una alerta automática al módulo de Compras por los faltantes/repuestos detectados."
                : "Recepción física guardada correctamente para {$placaTexto}.",
        );
    }

    public function verFotoRecepcion(AlistamientoVehiculo $alistamiento, int $indice): StreamedResponse
    {
        $fotos = is_array($alistamiento->fotos_recepcion) ? array_values($alistamiento->fotos_recepcion) : [];
        $ruta = $fotos[$indice] ?? null;

        $disk = config('filesystems.default', 'r2');
        abort_unless(is_string($ruta) && Storage::disk($disk)->exists($ruta), 404);

        return Storage::disk($disk)->response($ruta, null, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function guardar(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $validated = $request->validate([
            'checklist' => ['nullable', 'array'],
            'checklist.*' => ['boolean'],
            'id_patio' => ['nullable', 'integer', 'exists:patios,id_patio'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ]);

        $checklistNormalizado = $this->normalizarChecklist($validated['checklist'] ?? []);
        $patioDestinoId = isset($validated['id_patio']) ? (int) $validated['id_patio'] : null;
        $observaciones = isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
            ? trim((string) $validated['observaciones'])
            : null;

        DB::transaction(function () use ($request, $vehiculo, $checklistNormalizado, $patioDestinoId, $observaciones): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->with('estado:id_estado,nombre')
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $vehiculoBloqueado->estado?->nombre === 'En Alistamiento',
                409,
                'Este vehículo ya no se encuentra en estado En Alistamiento.',
            );

            $alistamiento = AlistamientoVehiculo::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $alistamiento === null || $alistamiento->estado !== 'pendiente_validacion_documental',
                409,
                'Esta unidad aún está pendiente de validación documental y confirmación manual de Listo para Retirar.',
            );

            if ($alistamiento === null) {
                $alistamiento = new AlistamientoVehiculo([
                    'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                    'placa_referencia' => $vehiculoBloqueado->id_vehiculo,
                    'lugar_retiro' => $vehiculoBloqueado->lugar_retiro,
                    'fecha_inicio' => now(),
                ]);
            }

            $alistamiento->fill([
                'user_id' => $request->user()->id,
                'patio_destino_id' => $patioDestinoId ?? $alistamiento->patio_destino_id,
                'estado' => 'en_proceso',
                'checklist_verificacion' => $checklistNormalizado,
                'observaciones' => $observaciones,
                'fecha_inicio' => $alistamiento->fecha_inicio ?? now(),
                'retiro_confirmado_en' => $alistamiento->retiro_confirmado_en ?? now(),
            ]);
            $alistamiento->save();
        });

        return back()->with('success', "Avance de alistamiento guardado para {$vehiculo->id_vehiculo}.");
    }

    public function finalizar(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $validated = $request->validate([
            'id_patio' => ['required', 'integer', 'exists:patios,id_patio'],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ], [
            'id_patio.required' => 'Debes seleccionar el patio destino antes de aprobar y enviar el vehículo a Inventario.',
        ]);

        $patioDestino = Patio::query()->findOrFail((int) $validated['id_patio']);
        $observaciones = isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
            ? trim((string) $validated['observaciones'])
            : null;

        DB::transaction(function () use ($request, $vehiculo, $patioDestino, $observaciones): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->with('estado:id_estado,nombre')
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $vehiculoBloqueado->estado?->nombre === 'En Alistamiento',
                409,
                'Este vehículo ya no se encuentra en estado En Alistamiento.',
            );

            $alistamiento = AlistamientoVehiculo::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $alistamiento === null || $alistamiento->estado !== 'pendiente_validacion_documental',
                409,
                'Esta unidad aún está pendiente de validación documental y confirmación manual de Listo para Retirar.',
            );

            if ($alistamiento === null) {
                $alistamiento = new AlistamientoVehiculo([
                    'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                    'placa_referencia' => $vehiculoBloqueado->id_vehiculo,
                    'lugar_retiro' => $vehiculoBloqueado->lugar_retiro,
                    'fecha_inicio' => now(),
                ]);
            }

            $alistamiento->fill([
                'user_id' => $request->user()->id,
                'patio_destino_id' => $patioDestino->id_patio,
                'estado' => 'completado',
                'observaciones' => $observaciones,
                'fecha_inicio' => $alistamiento->fecha_inicio ?? now(),
                'retiro_confirmado_en' => $alistamiento->retiro_confirmado_en ?? now(),
                'fecha_recepcion_fisica' => $alistamiento->fecha_recepcion_fisica ?? now(),
                'fecha_finalizacion' => now(),
            ]);
            $alistamiento->save();

            $estadoDisponible = EstadoVehiculo::firstOrCreate(['nombre' => 'Disponible']);
            $vehiculoBloqueado->update([
                'id_estado' => $estadoDisponible->id_estado,
                'id_patio' => $patioDestino->id_patio,
            ]);

            $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Alistamiento Finalizado']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                'id_usuario' => $request->user()->id,
                'descripcion' => sprintf(
                    'Alistamiento finalizado por %s (ID: %d) · Patio asignado: %s.%s Vehículo pasado a estado Disponible en Inventario.',
                    $request->user()->name,
                    $request->user()->id,
                    $patioDestino->nombre,
                    $observaciones ? " Nota: {$observaciones}." : '',
                ),
                'fecha_movimiento' => now(),
            ]);
        });

        NotificacionService::enviarARol(
            ['Jefe de Patio', 'Vendedor'],
            [
                'categoria' => 'inventario_patio',
                'prioridad' => 'media',
                'titulo' => "Vehículo disponible en patio: {$vehiculo->id_vehiculo}",
                'mensaje' => "La unidad {$vehiculo->id_vehiculo} completó sus 4 etapas de Alistamiento y quedó Disponible en el patio {$patioDestino->nombre}.",
                'url_accion' => '/vehiculos/inventario',
                'referencia_placa' => $vehiculo->id_vehiculo,
                'actor_nombre' => $request->user()->name,
            ],
            $request->user()->id,
        );

        return back()->with('success', "Alistamiento finalizado para {$vehiculo->id_vehiculo}. La unidad pasó a Disponible en Inventario (Patio: {$patioDestino->nombre}).");
    }

    public function guardarEtapa1(
        Request $request,
        Vehiculo $vehiculo,
        AlistamientoEtapa1Service $etapa1Service,
    ): RedirectResponse {
        $validated = $request->validate([
            'inspeccion' => ['required', 'array'],
        ]);

        $resultado = $etapa1Service->guardarYSincronizarCompras(
            $request->user(),
            $vehiculo,
            $validated['inspeccion'],
        );

        $mensaje = $resultado['ordenes_creadas'] > 0
            ? "Etapa 1 guardada para {$vehiculo->id_vehiculo}: se enviaron {$resultado['ordenes_creadas']} solicitud(es) automáticas al módulo de Compras."
            : "Inspección de Etapa 1 guardada para {$vehiculo->id_vehiculo} (sin nuevos requerimientos pendientes para Compras).";

        return back()->with('success', $mensaje);
    }

    public function crearItemCatalogo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'nombre' => ['required', 'string', 'max:120'],
            'categoria' => [
                'required',
                'string',
                Rule::in([
                    CatalogoRepuestoAlistamiento::CATEGORIA_REPUESTO,
                    CatalogoRepuestoAlistamiento::CATEGORIA_ACCESORIO,
                ]),
            ],
        ]);

        $nombreLimpio = trim($validated['nombre']);
        $esLlanta = $validated['categoria'] === CatalogoRepuestoAlistamiento::CATEGORIA_REPUESTO
            && str_contains(mb_strtolower($nombreLimpio, 'UTF-8'), 'llanta');

        $item = CatalogoRepuestoAlistamiento::query()->firstOrCreate(
            [
                'nombre' => $nombreLimpio,
                'categoria' => $validated['categoria'],
            ],
            [
                'requiere_estado_llanta' => $esLlanta,
                'activo' => true,
            ],
        );

        if (! $item->activo) {
            $item->update(['activo' => true]);
        }

        return response()->json([
            'item' => [
                'id' => $item->id,
                'nombre' => $item->nombre,
                'categoria' => $item->categoria,
                'requiere_estado_llanta' => $item->requiere_estado_llanta,
            ],
        ]);
    }

    public function configurarEtapa2Servicio(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $validated = $request->validate([
            'tipo_servicio' => ['required', 'string', Rule::in(array_keys(AlistamientoPreparacionServicio::TIPOS))],
            'estado' => ['required', 'string', Rule::in(['pendiente', 'en_proceso', 'no_aplica'])],
            'proveedor_lavanderia_id' => ['nullable', 'integer', 'exists:proveedores_lavanderia,id'],
            'proveedor_pintura_id' => ['nullable', 'integer', 'exists:proveedores_pintura,id'],
            'proveedor_nombre' => ['nullable', 'string', 'max:180'],
            'cantidad_piezas' => ['nullable', 'integer', 'min:1', 'max:30'],
            'descripcion_trabajo' => ['nullable', 'string', 'max:2000'],
        ]);

        $servicio = AlistamientoEtapa2Service::guardarConfiguracionServicio(
            $request->user(),
            $vehiculo,
            $validated,
        );

        $etiqueta = AlistamientoPreparacionServicio::TIPOS[$servicio->tipo_servicio] ?? $servicio->tipo_servicio;
        $mensaje = $servicio->estado === 'no_aplica'
            ? "Etapa 2 ({$etiqueta}) marcado como No Aplica / Resuelto sin costo externo para {$vehiculo->id_vehiculo}."
            : "Detalle de Etapa 2 ({$etiqueta}) guardado para {$vehiculo->id_vehiculo}.";

        return back()->with('success', $mensaje);
    }

    public function saldarEtapa2Servicio(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $validated = $request->validate([
            'tipo_servicio' => ['required', 'string', Rule::in(array_keys(AlistamientoPreparacionServicio::TIPOS))],
            'proveedor_lavanderia_id' => ['nullable', 'integer', 'exists:proveedores_lavanderia,id'],
            'proveedor_pintura_id' => ['nullable', 'integer', 'exists:proveedores_pintura,id'],
            'proveedor_nombre' => ['nullable', 'string', 'max:180'],
            'cantidad_piezas' => ['nullable', 'integer', 'min:1', 'max:30'],
            'descripcion_trabajo' => ['nullable', 'string', 'max:2000'],
            'monto_final' => ['required', 'numeric', 'min:0.01', 'max:999999.99'],
            'numero_factura' => ['nullable', 'string', 'max:80'],
            'archivo_factura' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'archivo_comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'fecha_comprobante' => ['nullable', 'date'],
            'nombre_pagador' => ['nullable', 'string', 'max:180'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'banco_comprobante' => ['nullable', 'string', 'max:120'],
            'lectura_manual_forzada' => ['nullable', 'boolean'],
            'datos_ocr_comprobante' => ['nullable', 'string', 'max:8000'],
        ], [
            'monto_final.required' => 'Debes ingresar el monto real pagado por el servicio.',
            'archivo_factura.required' => 'Es obligatorio adjuntar la factura (PDF o imagen).',
            'archivo_comprobante.required' => 'Es obligatorio adjuntar el comprobante de pago (PDF o imagen).',
        ]);

        $servicio = AlistamientoEtapa2Service::saldarServicio($request, $vehiculo, $validated);
        $etiqueta = AlistamientoPreparacionServicio::TIPOS[$servicio->tipo_servicio] ?? $servicio->tipo_servicio;

        return back()->with(
            'success',
            "Servicio de {$etiqueta} saldado ($".number_format((float) $servicio->monto_final, 2).") para {$vehiculo->id_vehiculo} y sumado a los gastos acumulados.",
        );
    }

    public function verArchivoEtapa2(
        Request $request,
        AlistamientoPreparacionServicio $servicio,
        string $tipo,
    ): StreamedResponse {
        return AlistamientoEtapa2Service::servirArchivoPrivado($request, $servicio, $tipo);
    }

    public function configurarEtapa3Servicio(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $validated = $request->validate([
            'tipo_servicio' => ['required', 'string', Rule::in(array_keys(AlistamientoPreparacionServicio::TIPOS_ETAPA3))],
            'estado' => ['required', 'string', Rule::in(['pendiente', 'en_proceso', 'no_aplica'])],
            'proveedor_pulido_id' => ['nullable', 'integer', 'exists:proveedores_pulido,id'],
            'proveedor_limpieza_interiores_id' => ['nullable', 'integer', 'exists:proveedores_limpieza_interiores,id'],
            'proveedor_nombre' => ['nullable', 'string', 'max:180'],
            'descripcion_trabajo' => ['nullable', 'string', 'max:2000'],
        ]);

        $servicio = AlistamientoEtapa3Service::guardarConfiguracionServicio(
            $request->user(),
            $vehiculo,
            $validated,
        );

        $etiqueta = AlistamientoPreparacionServicio::TIPOS_ETAPA3[$servicio->tipo_servicio] ?? $servicio->tipo_servicio;
        $mensaje = $servicio->estado === 'no_aplica'
            ? "Etapa 3 ({$etiqueta}) marcado como No requiere para {$vehiculo->id_vehiculo}."
            : "Detalle de Etapa 3 ({$etiqueta}) guardado para {$vehiculo->id_vehiculo}.";

        return back()->with('success', $mensaje);
    }

    public function saldarEtapa3Servicio(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $validated = $request->validate([
            'tipo_servicio' => ['required', 'string', Rule::in(array_keys(AlistamientoPreparacionServicio::TIPOS_ETAPA3))],
            'proveedor_pulido_id' => ['nullable', 'integer', 'exists:proveedores_pulido,id'],
            'proveedor_limpieza_interiores_id' => ['nullable', 'integer', 'exists:proveedores_limpieza_interiores,id'],
            'proveedor_nombre' => ['nullable', 'string', 'max:180'],
            'descripcion_trabajo' => ['nullable', 'string', 'max:2000'],
            'monto_final' => ['required', 'numeric', 'min:0.01', 'max:999999.99'],
            'numero_factura' => ['nullable', 'string', 'max:80'],
            'archivo_factura' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'archivo_comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'fecha_comprobante' => ['nullable', 'date'],
            'nombre_pagador' => ['nullable', 'string', 'max:180'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'banco_comprobante' => ['nullable', 'string', 'max:120'],
            'lectura_manual_forzada' => ['nullable', 'boolean'],
            'datos_ocr_comprobante' => ['nullable', 'string', 'max:8000'],
        ], [
            'monto_final.required' => 'Debes ingresar el monto real pagado por el servicio.',
            'archivo_factura.required' => 'Es obligatorio adjuntar la factura (PDF o imagen).',
            'archivo_comprobante.required' => 'Es obligatorio adjuntar el comprobante de pago (PDF o imagen).',
        ]);

        $servicio = AlistamientoEtapa3Service::saldarServicio($request, $vehiculo, $validated);
        $etiqueta = AlistamientoPreparacionServicio::TIPOS_ETAPA3[$servicio->tipo_servicio] ?? $servicio->tipo_servicio;

        return back()->with(
            'success',
            "Servicio de {$etiqueta} saldado ($".number_format((float) $servicio->monto_final, 2).") para {$vehiculo->id_vehiculo} y sumado a los gastos acumulados.",
        );
    }

    public function guardarCombustibleEtapa3(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $validated = $request->validate([
            'nivel_combustible' => [
                'required',
                'string',
                Rule::in(['reserva', '1/4', 'menos_1/2', '1/2', '3/4', 'lleno']),
            ],
        ], [
            'nivel_combustible.required' => 'Debes seleccionar el nivel de combustible actual del vehículo.',
            'nivel_combustible.in' => 'El nivel de combustible seleccionado no es válido.',
        ]);

        $resultado = AlistamientoEtapa3Service::guardarNivelCombustible(
            $request->user(),
            $vehiculo,
            (string) $validated['nivel_combustible'],
        );

        $mensaje = $resultado['alerta_creada']
            ? "Nivel de combustible ({$resultado['etiqueta_nivel']}) guardado para {$vehiculo->id_vehiculo}. Se envió alerta y solicitud automática de abastecimiento a Compras."
            : "Nivel de combustible ({$resultado['etiqueta_nivel']}) guardado para {$vehiculo->id_vehiculo}.";

        return back()->with('success', $mensaje);
    }

    public function verArchivoEtapa3(
        Request $request,
        AlistamientoPreparacionServicio $servicio,
        string $tipo,
    ): StreamedResponse {
        return AlistamientoEtapa3Service::servirArchivoPrivado($request, $servicio, $tipo);
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @return array<string, bool>
     */
    private function normalizarChecklist(array $entrada): array
    {
        $resultado = [];
        foreach (array_keys(AlistamientoVehiculo::CHECKLIST_BASE) as $clave) {
            $valor = $entrada[$clave] ?? false;
            $resultado[$clave] = is_bool($valor)
                ? $valor
                : (filter_var($valor, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false);
        }

        return $resultado;
    }
}

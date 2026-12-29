<?php

namespace App\Http\Controllers;

use App\Models\AlistamientoInternoActividad;
use App\Models\AlistamientoInternoOrden;
use App\Models\AlistamientoPreparacionServicio;
use App\Models\AlistamientoServicioFijo;
use App\Models\AlistamientoTapiceriaPieza;
use App\Models\AlistamientoVehiculo;
use App\Models\CatalogoRepuestoAlistamiento;
use App\Models\Estado_vehiculo as EstadoVehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Patio;
use App\Models\Proveedor;
use App\Models\ProveedorAlistamiento;
use App\Models\ProveedorLavanderia;
use App\Models\ProveedorLimpiezaInteriores;
use App\Models\ProveedorPintura;
use App\Models\ProveedorPulido;
use App\Models\RegistroPago;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_movimiento;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\Alistamiento\AlistamientoEtapa1Service;
use App\Services\Alistamiento\AlistamientoEtapa2Service;
use App\Services\Alistamiento\AlistamientoEtapa3Service;
use App\Services\Alistamiento\AlistamientoProgresoService;
use App\Services\Alistamiento\TarifarioAlistamientoService;
use App\Services\ContabilidadService;
use App\Services\Costos\CostoVehiculoService;
use App\Services\NotificacionService;
use App\Services\Vehiculos\RecomendadorPatioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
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
                'solicitudesCompra as alertas_compras_activas_count' => static fn ($q) => $q
                    ->whereIn('estado', ['pendiente', 'en_gestion']),
                'solicitudesCompra as compras_repuestos_activas_count' => static fn ($q) => $q
                    ->where('categoria_solicitud', SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA)
                    ->whereIn('estado', ['pendiente', 'en_gestion']),
                'solicitudesCompra as servicios_externos_pendientes_count' => static fn ($q) => $q
                    ->where('categoria_solicitud', SolicitudCompraAlistamiento::CATEGORIA_SERVICIO)
                    ->whereIn('estado', ['pendiente', 'en_gestion']),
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

            $inspeccionRaw = is_array($orden->inspeccion_etapa1) ? $orden->inspeccion_etapa1 : [];
            if ($orden->requiere_lijado_externo !== null) {
                $inspeccionRaw['requiere_lijado_externo'] = (bool) $orden->requiere_lijado_externo;
            }
            if (is_array($orden->orden_trabajo_interno) && $orden->orden_trabajo_interno !== []) {
                $inspeccionRaw['orden_trabajo_interno'] = $orden->orden_trabajo_interno;
            }
            $inspeccionEtapa1Norm = AlistamientoEtapa1Service::normalizarInspeccion($inspeccionRaw);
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
                'ya_en_concesionario' => (bool) ($orden->ya_en_concesionario || $vehiculo?->ya_en_concesionario),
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
                'requiere_lijado_externo' => (bool) ($inspeccionEtapa1Norm['requiere_lijado_externo'] ?? false),
                'orden_trabajo_interno' => $inspeccionEtapa1Norm['orden_trabajo_interno'] ?? null,
                'tipo_pulido_externo' => in_array($orden->tipo_pulido_externo, ['pulir', 'pasar_maquina'], true)
                    ? $orden->tipo_pulido_externo
                    : 'pulir',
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
                'requiere_lijado_externo' => false,
                'orden_trabajo_interno' => AlistamientoEtapa1Service::inspeccionPorDefecto()['orden_trabajo_interno'],
                'tipo_pulido_externo' => 'pulir',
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

        // Recomendación inteligente de patio: una sola consulta de inventario para todos los vehículos en Alistamiento.
        $recomendadorPatio = app(RecomendadorPatioService::class);
        $inventarioPatios = $listado->isNotEmpty()
            ? $recomendadorPatio->cargarInventarioDisponible()
            : collect();
        $listado = $listado->map(function (array $item) use ($recomendadorPatio, $inventarioPatios): array {
            $modelo = trim((string) ($item['modelo'] ?? ''));
            $item['recomendacion_patio'] = $modelo !== '' && $modelo !== 'Sin modelo'
                ? $recomendadorPatio->recomendarParaModelo(
                    $modelo,
                    isset($item['id_vehiculo']) ? (string) $item['id_vehiculo'] : null,
                    $inventarioPatios,
                )
                : null;

            return $item;
        });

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

        $vehiculosCatalogoOrden = Vehiculo::query()
            ->with(['marca:id_marca,nombre', 'color:id_color,nombre', 'estado:id_estado,nombre'])
            ->whereDoesntHave('estado', static fn ($q) => $q->whereIn('nombre', ['Vendido', 'Cancelado']))
            ->orderByDesc('updated_at')
            ->get(['id_vehiculo', 'id_marca', 'id_color', 'id_estado', 'modelo', 'anio'])
            ->map(static fn (Vehiculo $v): array => [
                'id_vehiculo' => $v->id_vehiculo,
                'placa' => $v->id_vehiculo,
                'marca' => $v->marca?->nombre ?? 'Sin marca',
                'modelo' => $v->modelo ?? 'Sin modelo',
                'anio' => $v->anio,
                'color' => $v->color?->nombre ?? '',
                'estado' => $v->estado?->nombre ?? 'Activo',
            ])
            ->values();

        $resolverEtapaActual = static function (array $v): string {
            $progreso = $v['progreso_etapas'] ?? [];
            if ((bool) ($progreso['listo_para_etapa4'] ?? false)) {
                return 'etapa_4';
            }

            $etapasPorClave = [];
            foreach (($progreso['etapas'] ?? []) as $etapa) {
                if (isset($etapa['clave'])) {
                    $etapasPorClave[(string) $etapa['clave']] = (string) ($etapa['estado'] ?? 'pendiente');
                }
            }

            if (($etapasPorClave['etapa1'] ?? 'pendiente') !== 'completado') {
                return 'etapa_1';
            }
            if (($etapasPorClave['etapa2'] ?? 'pendiente') !== 'completado') {
                return 'etapa_2';
            }
            if (($etapasPorClave['etapa3'] ?? 'pendiente') !== 'completado') {
                return 'etapa_3';
            }

            return 'etapa_4';
        };

        $listado = $listado->map(static function (array $v) use ($resolverEtapaActual): array {
            $v['etapa_actual'] = $resolverEtapaActual($v);

            return $v;
        })->values();

        return Inertia::render('Alistamiento/Index', [
            'vehiculos' => $listado,
            'vehiculosCatalogoOrden' => $vehiculosCatalogoOrden,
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
            'catalogoOrdenTrabajoInterno' => AlistamientoInternoActividad::obtenerCatalogoInternoAgrupado(),
            ...$this->obtenerDatosServiciosExternos(),
            'resumen' => [
                'total' => $listado->count(),
                'etapa_1' => $listado->where('etapa_actual', 'etapa_1')->count(),
                'etapa_2' => $listado->where('etapa_actual', 'etapa_2')->count(),
                'etapa_3' => $listado->where('etapa_actual', 'etapa_3')->count(),
                'etapa_4' => $listado->where('etapa_actual', 'etapa_4')->count(),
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

        abort_unless(
            $alistamiento->estado === 'listo_para_retirar',
            409,
            'Esta unidad aún está pendiente de validación documental y confirmación manual de Listo para Retirar.',
        );

        $esParticular = $categoria === 'particular';
        $yaEnConcesionario = $esParticular && $request->boolean('ya_en_concesionario');

        $validated = $request->validate([
            'ya_en_concesionario' => ['nullable', 'boolean'],
            'conductor_user_id' => [$yaEnConcesionario ? 'nullable' : 'required', 'integer', 'exists:users,id'],
            'prioridad' => ['nullable', 'string', 'in:alta,media,baja'],
        ], [
            'conductor_user_id.required' => 'Debes seleccionar un Conductor para asignar el retiro.',
            'prioridad.in' => 'La prioridad debe ser Alta, Media o Baja.',
        ]);

        $placa = $alistamiento->id_vehiculo ?? $alistamiento->placa_referencia ?? "#{$alistamiento->id_alistamiento}";

        if ($yaEnConcesionario) {
            $usuarioActual = $request->user();
            $ahora = now();

            DB::transaction(function () use ($alistamiento, $usuarioActual, $ahora): void {
                $ordenBloqueada = AlistamientoVehiculo::query()
                    ->with(['validacionDocumento', 'vehiculo'])
                    ->whereKey($alistamiento->id_alistamiento)
                    ->lockForUpdate()
                    ->firstOrFail();

                $ordenBloqueada->update([
                    'conductor_user_id' => null,
                    'ya_en_concesionario' => true,
                    'estado' => 'pendiente',
                    'fecha_recepcion_fisica' => $ahora,
                    'entregado_alistamiento_en' => $ahora,
                    'fecha_inicio' => $ordenBloqueada->fecha_inicio ?? $ahora,
                ]);

                if ($ordenBloqueada->validacionDocumento !== null) {
                    $ordenBloqueada->validacionDocumento->update([
                        'usuario_conductor_id' => null,
                    ]);
                }

                if ($ordenBloqueada->vehiculo !== null) {
                    $estadoAlistamiento = EstadoVehiculo::firstOrCreate(['nombre' => 'En Alistamiento']);

                    $ordenBloqueada->vehiculo->update([
                        'ya_en_concesionario' => true,
                        'usuario_conductor_id' => null,
                        'id_estado' => $estadoAlistamiento->id_estado,
                    ]);

                    $tipoMovimiento = Tipo_movimiento::firstOrCreate([
                        'nombre' => 'Recepción Directa en Alistamiento',
                    ]);

                    Movimientos_vehiculo::create([
                        'id_vehiculo' => $ordenBloqueada->vehiculo->id_vehiculo,
                        'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                        'id_usuario' => $usuarioActual->id,
                        'descripcion' => 'Vehículo Particular confirmado en concesionario sin asignación de conductor; ingresa directamente a Etapa 1 de Alistamiento.',
                        'fecha_movimiento' => $ahora,
                    ]);
                }
            });

            return back()->with(
                'success',
                "Recepción directa confirmada para {$placa}. El vehículo ingresó a Etapa 1 de Alistamiento.",
            );
        }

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
                'ya_en_concesionario' => false,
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
                    'ya_en_concesionario' => false,
                    'usuario_conductor_id' => $conductor->id,
                ]);
            }
        });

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
        $kilometrajePrevio = max(0, (int) ($vehiculo->kilometraje ?? 0));

        $validated = $request->validate([
            'checklist' => ['nullable', 'array'],
            'checklist.*' => ['boolean'],
            'id_patio' => ['nullable', 'integer', 'exists:patios,id_patio'],
            'kilometraje' => ['nullable', 'integer', 'min:'.$kilometrajePrevio],
            'tipo_pulido_externo' => ['nullable', 'string', 'in:pulir,pasar_maquina'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ], [
            'kilometraje.integer' => 'El kilometraje debe ser un número entero válido.',
            'kilometraje.min' => 'El kilometraje actual no puede ser menor al registrado previamente ('.number_format($kilometrajePrevio, 0, ',', '.').' km).',
        ]);

        $checklistNormalizado = $this->normalizarChecklist($validated['checklist'] ?? []);
        $patioDestinoId = isset($validated['id_patio']) ? (int) $validated['id_patio'] : null;
        $kilometraje = array_key_exists('kilometraje', $validated) && $validated['kilometraje'] !== null
            ? (int) $validated['kilometraje']
            : null;
        $tipoPulidoExterno = in_array($validated['tipo_pulido_externo'] ?? null, ['pulir', 'pasar_maquina'], true)
            ? (string) $validated['tipo_pulido_externo']
            : 'pulir';
        $observaciones = isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
            ? trim((string) $validated['observaciones'])
            : null;

        DB::transaction(function () use ($request, $vehiculo, $checklistNormalizado, $patioDestinoId, $kilometraje, $tipoPulidoExterno, $observaciones): void {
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

            $datosGuardar = [
                'user_id' => $request->user()->id,
                'patio_destino_id' => $patioDestinoId ?? $alistamiento->patio_destino_id,
                'estado' => 'en_proceso',
                'checklist_verificacion' => $checklistNormalizado,
                'observaciones' => $observaciones,
                'fecha_inicio' => $alistamiento->fecha_inicio ?? now(),
                'retiro_confirmado_en' => $alistamiento->retiro_confirmado_en ?? now(),
            ];
            if (Schema::hasColumn('alistamientos_vehiculos', 'tipo_pulido_externo')) {
                $datosGuardar['tipo_pulido_externo'] = $tipoPulidoExterno;
            }
            $alistamiento->fill($datosGuardar);
            $alistamiento->save();

            if (Schema::hasTable('alistamiento_interno_ordenes') && Schema::hasColumn('alistamiento_interno_ordenes', 'tipo_pulido_externo')) {
                AlistamientoInternoOrden::query()
                    ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                    ->where('modulo', AlistamientoInternoOrden::MODULO_EXTERNO)
                    ->where('estado', AlistamientoInternoOrden::ESTADO_PENDIENTE)
                    ->update(['tipo_pulido_externo' => $tipoPulidoExterno]);
            }

            if ($kilometraje !== null) {
                $vehiculoBloqueado->update([
                    'kilometraje' => $kilometraje,
                ]);
            }
        });

        return back()->with('success', "Avance de alistamiento guardado para {$vehiculo->id_vehiculo}.");
    }

    public function finalizar(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $kilometrajePrevio = max(0, (int) ($vehiculo->kilometraje ?? 0));

        $validated = $request->validate([
            'id_patio' => ['required', 'integer', 'exists:patios,id_patio'],
            'kilometraje' => ['required', 'integer', 'min:'.$kilometrajePrevio],
            'tipo_pulido_externo' => ['nullable', 'string', 'in:pulir,pasar_maquina'],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ], [
            'id_patio.required' => 'Debes seleccionar el patio destino antes de aprobar y enviar el vehículo a Inventario.',
            'kilometraje.required' => 'Debes ingresar el kilometraje actual del vehículo antes de finalizar la Etapa 4.',
            'kilometraje.integer' => 'El kilometraje debe ser un número entero válido.',
            'kilometraje.min' => 'El kilometraje actual no puede ser menor al registrado previamente ('.number_format($kilometrajePrevio, 0, ',', '.').' km).',
        ]);

        $patioDestino = Patio::query()->findOrFail((int) $validated['id_patio']);
        $kilometraje = $request->integer('kilometraje');
        $kilometrajeFormateado = number_format($kilometraje, 0, ',', '.');
        $tipoPulidoExterno = in_array($validated['tipo_pulido_externo'] ?? null, ['pulir', 'pasar_maquina'], true)
            ? (string) $validated['tipo_pulido_externo']
            : 'pulir';
        $observaciones = isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
            ? trim((string) $validated['observaciones'])
            : null;

        DB::transaction(function () use ($request, $vehiculo, $patioDestino, $kilometraje, $kilometrajeFormateado, $tipoPulidoExterno, $observaciones): void {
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

            $datosFinalizar = [
                'user_id' => $request->user()->id,
                'patio_destino_id' => $patioDestino->id_patio,
                'estado' => 'completado',
                'observaciones' => $observaciones,
                'fecha_inicio' => $alistamiento->fecha_inicio ?? now(),
                'retiro_confirmado_en' => $alistamiento->retiro_confirmado_en ?? now(),
                'fecha_recepcion_fisica' => $alistamiento->fecha_recepcion_fisica ?? now(),
                'fecha_finalizacion' => now(),
            ];
            if (Schema::hasColumn('alistamientos_vehiculos', 'tipo_pulido_externo')) {
                $datosFinalizar['tipo_pulido_externo'] = $tipoPulidoExterno;
            }
            $alistamiento->fill($datosFinalizar);
            $alistamiento->save();

            if (Schema::hasTable('alistamiento_interno_ordenes') && Schema::hasColumn('alistamiento_interno_ordenes', 'tipo_pulido_externo')) {
                AlistamientoInternoOrden::query()
                    ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                    ->where('modulo', AlistamientoInternoOrden::MODULO_EXTERNO)
                    ->where('estado', AlistamientoInternoOrden::ESTADO_PENDIENTE)
                    ->update(['tipo_pulido_externo' => $tipoPulidoExterno]);
            }

            $estadoDisponible = EstadoVehiculo::firstOrCreate(['nombre' => 'Disponible']);
            $vehiculoBloqueado->update([
                'id_estado' => $estadoDisponible->id_estado,
                'id_patio' => $patioDestino->id_patio,
                'kilometraje' => $kilometraje,
            ]);

            $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Alistamiento Finalizado']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                'id_usuario' => $request->user()->id,
                'descripcion' => sprintf(
                    'Etapa 4 finalizada: vehículo asignado a patio %s con kilometraje verificado de %s km. Registrado por %s (ID: %d).%s Vehículo pasado a estado Disponible en Inventario.',
                    $patioDestino->nombre,
                    $kilometrajeFormateado,
                    $request->user()->name,
                    $request->user()->id,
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

        $partesMsg = [];
        if (($resultado['servicios_creados'] ?? 0) > 0) {
            $partesMsg[] = "{$resultado['servicios_creados']} servicio(s) en la pestaña Servicios de Alistamiento";
        }
        if (($resultado['repuestos_creados'] ?? 0) > 0) {
            $partesMsg[] = "{$resultado['repuestos_creados']} repuesto(s)/herramienta(s) en Compras";
        }

        $mensaje = $partesMsg !== []
            ? "Etapa 1 guardada para {$vehiculo->id_vehiculo}: se registraron ".implode(' y ', $partesMsg).'.'
            : "Inspección de Etapa 1 guardada para {$vehiculo->id_vehiculo} (sin nuevos requerimientos pendientes).";

        return back()->with('success', $mensaje);
    }

    public function crearOrdenCompra(
        Request $request,
        AlistamientoEtapa1Service $etapa1Service,
    ): RedirectResponse {
        $validated = $request->validate([
            'vehiculo_id' => ['required', 'string', 'max:20', 'exists:vehiculos,id_vehiculo'],
            'repuestos' => ['nullable', 'array'],
            'accesorios' => ['nullable', 'array'],
            'observacion_general' => ['nullable', 'string', 'max:500'],
        ], [
            'vehiculo_id.required' => 'Debes seleccionar el vehículo / placa para la orden de compra.',
            'vehiculo_id.exists' => 'El vehículo seleccionado no existe en el inventario.',
        ]);

        $inspeccion = AlistamientoEtapa1Service::normalizarInspeccion([
            'repuestos' => $validated['repuestos'] ?? [],
            'accesorios' => $validated['accesorios'] ?? [],
        ]);

        $cantRepuestos = count($inspeccion['repuestos'] ?? []);
        $cantAccesorios = count($inspeccion['accesorios'] ?? []);

        if ($cantRepuestos === 0 && $cantAccesorios === 0) {
            throw ValidationException::withMessages([
                'repuestos' => 'Debes agregar al menos 1 repuesto o accesorio antes de enviar la orden a Compras.',
            ]);
        }

        $usuario = $request->user();
        $vehiculo = Vehiculo::query()
            ->with('marca:id_marca,nombre')
            ->whereKey($validated['vehiculo_id'])
            ->firstOrFail();

        $ordenes = $etapa1Service->construirOrdenesCompras($inspeccion, $vehiculo);
        $observacionGeneral = isset($validated['observacion_general']) && trim((string) $validated['observacion_general']) !== ''
            ? trim((string) $validated['observacion_general'])
            : 'Orden de compra adicional creada desde Alistamiento';

        $vehiculoDescripcion = trim(implode(' ', array_filter([
            $vehiculo->marca?->nombre,
            $vehiculo->modelo,
            $vehiculo->anio !== null ? (string) $vehiculo->anio : null,
        ]))) ?: null;

        DB::transaction(function () use (
            $vehiculo,
            $usuario,
            $ordenes,
            $observacionGeneral,
            $vehiculoDescripcion,
            $cantRepuestos,
            $cantAccesorios,
        ): void {
            $ordenAlistamiento = AlistamientoVehiculo::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->latest('id_alistamiento')
                ->first();

            foreach ($ordenes as $ord) {
                SolicitudCompraAlistamiento::query()->create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'placa_referencia' => $vehiculo->id_vehiculo,
                    'vehiculo_descripcion' => $vehiculoDescripcion,
                    'id_alistamiento' => $ordenAlistamiento?->id_alistamiento,
                    'solicitante_user_id' => $usuario?->id,
                    'origen' => 'Alistamiento - Orden adicional',
                    'categoria_solicitud' => SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA,
                    'categoria_item' => $ord['categoria_item'],
                    'tipo_orden' => $ord['tipo_orden'],
                    'items_faltantes' => [$ord['item_payload']],
                    'observaciones' => $observacionGeneral,
                    'estado' => 'pendiente',
                ]);
            }

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Orden de Compra Adicional']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario?->id,
                'descripcion' => sprintf(
                    'Orden de compra adicional creada desde Alistamiento (%d repuesto(s) / %d accesorio(s)) para vehículo %s por %s.',
                    $cantRepuestos,
                    $cantAccesorios,
                    $vehiculo->id_vehiculo,
                    $usuario?->name ?? 'Usuario',
                ),
                'fecha_movimiento' => now(),
            ]);
        });

        $totalItems = count($ordenes);
        NotificacionService::enviarARol(
            ['Compras', 'Administrador'],
            [
                'categoria' => 'compras_solicitud',
                'prioridad' => 'media',
                'titulo' => "Orden de compra adicional ({$vehiculo->id_vehiculo})",
                'mensaje' => ($usuario?->name ?? 'Alistamiento')." envió {$totalItems} requerimiento(s) adicional(es) ({$cantRepuestos} repuesto(s), {$cantAccesorios} accesorio(s)) para {$vehiculo->id_vehiculo}.",
                'url_accion' => '/compras',
                'referencia_placa' => $vehiculo->id_vehiculo,
                'actor_nombre' => $usuario?->name ?? 'Alistamiento',
            ],
            $usuario?->id,
        );

        return back()->with(
            'success',
            "Orden de compra adicional enviada a Compras para {$vehiculo->id_vehiculo}: {$cantRepuestos} repuesto(s) y {$cantAccesorios} accesorio(s).",
        );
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

    public function guardarEtapa2(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $validated = $request->validate([
            'servicios' => ['required', 'array'],
            'servicios.*.requiere' => ['nullable', 'boolean'],
            'servicios.*.descripcion_trabajo' => ['nullable', 'string', 'max:2000'],
        ]);

        $resultado = AlistamientoEtapa2Service::guardarEtapa2YEnviarAServicios(
            $request->user(),
            $vehiculo,
            $validated['servicios'],
        );

        $mensaje = $resultado['enviados'] > 0
            ? "Etapa 2 guardada para {$vehiculo->id_vehiculo}: se enviaron {$resultado['enviados']} servicio(s) (".implode(', ', $resultado['nombres']).') a la pestaña Servicios de Alistamiento.'
            : "Etapa 2 guardada para {$vehiculo->id_vehiculo} sin servicios externos pendientes.";

        return back()->with('success', $mensaje);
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
            'responsable_traslado_id' => ['nullable', 'integer', 'exists:users,id'],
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
            'proveedor_id' => ['nullable', 'integer', 'exists:proveedores,id_proveedor'],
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

    /**
     * Crea una nueva solicitud de servicio externo desde Etapa 3 permitiendo múltiples solicitudes por vehículo
     * (todas en estado 'solicitado') y asignando su proveedor para trazabilidad.
     */
    public function solicitarServicioEtapa3(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $validated = $request->validate([
            'tipo_servicio' => ['required', 'string', 'max:80'],
            'nombre_servicio' => ['nullable', 'string', 'max:150'],
            'proveedor_id' => ['required', 'integer', 'exists:proveedores,id_proveedor'],
            'descripcion_trabajo' => ['nullable', 'string', 'max:2000'],
        ], [
            'tipo_servicio.required' => 'Selecciona el servicio a solicitar.',
            'proveedor_id.required' => 'Debes seleccionar el proveedor asignado para este servicio.',
        ]);

        $usuario = $request->user();
        $proveedor = Proveedor::query()->findOrFail((int) $validated['proveedor_id']);
        $tipoServicio = strtolower(trim((string) $validated['tipo_servicio']));
        $etiquetaServicio = trim((string) ($validated['nombre_servicio'] ?? ''))
            ?: (AlistamientoPreparacionServicio::TODOS_TIPOS[$tipoServicio] ?? ucfirst(str_replace('_', ' ', $tipoServicio)));
        $descripcion = isset($validated['descripcion_trabajo']) && trim((string) $validated['descripcion_trabajo']) !== ''
            ? trim((string) $validated['descripcion_trabajo'])
            : null;

        DB::transaction(function () use ($usuario, $vehiculo, $proveedor, $tipoServicio, $etiquetaServicio, $descripcion): void {
            $orden = AlistamientoVehiculo::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->latest('id_alistamiento')
                ->first();

            $itemPayload = [
                'categoria' => $etiquetaServicio,
                'item' => "Servicio de {$etiquetaServicio}",
                'cantidad' => 1,
                'motivo' => 'Solicitado en Etapa 3 de Alistamiento',
                'detalle' => $descripcion ?? '',
            ];

            $datosCrear = [
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'placa_referencia' => $vehiculo->id_vehiculo,
                'id_alistamiento' => $orden?->id_alistamiento,
                'solicitante_user_id' => $usuario->id,
                'origen' => 'Etapa 3',
                'categoria_solicitud' => SolicitudCompraAlistamiento::CATEGORIA_SERVICIO,
                'categoria_item' => $etiquetaServicio,
                'tipo_orden' => $tipoServicio,
                'proveedor_id' => $proveedor->id_proveedor,
                'proveedor_alistamiento_nombre' => $proveedor->nombre,
                'items_faltantes' => [$itemPayload],
                'observaciones' => $descripcion ?: "Servicio de {$etiquetaServicio} solicitado para {$proveedor->nombre} desde Etapa 3.",
                'estado' => 'pendiente',
            ];

            if (Schema::hasColumn('solicitudes_compra_alistamiento', 'estado_servicio')) {
                $datosCrear['estado_servicio'] = SolicitudCompraAlistamiento::ESTADO_SERVICIO_SOLICITADO;
            }

            SolicitudCompraAlistamiento::query()->create($datosCrear);

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Solicitud de Servicio (Etapa 3 Alistamiento)']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => sprintf(
                    'Servicio "%s" solicitado con proveedor %s en Etapa 3 por %s.',
                    $etiquetaServicio,
                    $proveedor->nombre,
                    $usuario->name,
                ),
                'fecha_movimiento' => now(),
            ]);
        });

        return back()->with(
            'success',
            "Servicio «{$etiquetaServicio}» solicitado con {$proveedor->nombre} para {$vehiculo->id_vehiculo} (estado: Solicitado).",
        );
    }

    /**
     * Marca una solicitud de servicio como 'en_proceso' garantizando exclusividad simultánea por vehículo
     * y generando automáticamente la solicitud de movimiento físico hacia el proveedor en `ubicacion_movimientos`.
     */
    public function iniciarProcesoServicio(Request $request, SolicitudCompraAlistamiento $solicitud): RedirectResponse
    {
        abort_unless(
            $solicitud->categoria_solicitud === SolicitudCompraAlistamiento::CATEGORIA_SERVICIO,
            409,
            'Esta solicitud no corresponde a un servicio externo de Alistamiento.',
        );

        $validated = $request->validate([
            'responsable_traslado_id' => ['required', 'integer', 'exists:users,id'],
            'proveedor_id' => ['nullable', 'integer', 'exists:proveedores,id_proveedor'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ], [
            'responsable_traslado_id.required' => 'Debes asignar un Vendedor o Conductor como responsable del traslado hacia el proveedor.',
        ]);

        $usuario = $request->user();
        $responsable = User::query()->findOrFail((int) $validated['responsable_traslado_id']);

        if (! $responsable->hasAnyRole(['Vendedor', 'Conductor'])) {
            throw ValidationException::withMessages([
                'responsable_traslado_id' => 'El responsable del traslado debe tener rol Vendedor o Conductor.',
            ]);
        }

        $nombreServicioResumen = '';
        $nombreProveedorResumen = '';

        DB::transaction(function () use (
            $solicitud,
            $validated,
            $usuario,
            $responsable,
            &$nombreServicioResumen,
            &$nombreProveedorResumen,
        ): void {
            $solBloqueada = SolicitudCompraAlistamiento::query()
                ->with(['vehiculo', 'proveedor:id_proveedor,nombre', 'proveedorAlistamiento:id,nombre'])
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($solBloqueada->estado === 'comprado' || $solBloqueada->estado_servicio === SolicitudCompraAlistamiento::ESTADO_SERVICIO_COMPLETADO) {
                throw ValidationException::withMessages([
                    'solicitud' => 'Este servicio ya fue finalizado anteriormente.',
                ]);
            }

            if ($solBloqueada->estado_servicio === SolicitudCompraAlistamiento::ESTADO_SERVICIO_EN_PROCESO) {
                throw ValidationException::withMessages([
                    'solicitud' => 'Este servicio ya se encuentra en proceso.',
                ]);
            }

            $vehiculo = $solBloqueada->vehiculo;
            if ($vehiculo === null) {
                throw ValidationException::withMessages([
                    'solicitud' => 'El vehículo aún no ha sido creado en el inventario para gestionar su traslado físico.',
                ]);
            }

            // Validación estricta de exclusividad simultánea: 1 solo servicio en_proceso por vehículo
            $otroEnProceso = SolicitudCompraAlistamiento::query()
                ->with(['proveedor:id_proveedor,nombre', 'proveedorAlistamiento:id,nombre'])
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->where('categoria_solicitud', SolicitudCompraAlistamiento::CATEGORIA_SERVICIO)
                ->where('estado_servicio', SolicitudCompraAlistamiento::ESTADO_SERVICIO_EN_PROCESO)
                ->where('id', '!=', $solBloqueada->id)
                ->lockForUpdate()
                ->first();

            if ($otroEnProceso !== null) {
                $otroItems = is_array($otroEnProceso->items_faltantes) ? $otroEnProceso->items_faltantes : [];
                $otroNombre = trim((string) ($otroItems[0]['item'] ?? ''))
                    ?: ($otroEnProceso->categoria_item ?: ucfirst((string) $otroEnProceso->tipo_orden));
                $otroProveedor = $otroEnProceso->proveedor?->nombre
                    ?? $otroEnProceso->proveedorAlistamiento?->nombre
                    ?? $otroEnProceso->proveedor_alistamiento_nombre
                    ?? 'Proveedor asignado';

                throw ValidationException::withMessages([
                    'servicio' => "Este vehículo ya tiene un servicio en proceso ({$otroNombre} en {$otroProveedor}). Finalízalo antes de iniciar otro.",
                ]);
            }

            $proveedor = ! empty($validated['proveedor_id'])
                ? Proveedor::query()->findOrFail((int) $validated['proveedor_id'])
                : $solBloqueada->proveedor;

            $proveedorNombre = $proveedor?->nombre
                ?? $solBloqueada->proveedorAlistamiento?->nombre
                ?? $solBloqueada->proveedor_alistamiento_nombre;

            if (! is_string($proveedorNombre) || trim($proveedorNombre) === '') {
                throw ValidationException::withMessages([
                    'proveedor_id' => 'Debes asignar un proveedor antes de marcar el servicio como En proceso.',
                ]);
            }

            $itemsSol = is_array($solBloqueada->items_faltantes) ? $solBloqueada->items_faltantes : [];
            $nombreServicio = trim((string) ($solBloqueada->categoria_item ?? ''))
                ?: (trim((string) ($itemsSol[0]['item'] ?? '')) ?: ucfirst((string) $solBloqueada->tipo_orden));

            $nombreServicioResumen = $nombreServicio;
            $nombreProveedorResumen = trim($proveedorNombre);

            $movimiento = UbicacionVehiculoController::registrarSolicitudDesdeServicioProveedor(
                $usuario,
                $vehiculo,
                $nombreProveedorResumen,
                $nombreServicioResumen,
                $responsable->id,
                isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
                    ? trim((string) $validated['observaciones'])
                    : "Traslado hacia {$nombreProveedorResumen} - {$nombreServicioResumen} para iniciar servicio de Alistamiento.",
            );

            $ahora = now();
            $datosUpdate = [
                'estado' => 'en_gestion',
                'proveedor_id' => $proveedor?->id_proveedor ?? $solBloqueada->proveedor_id,
                'proveedor_alistamiento_nombre' => $nombreProveedorResumen,
            ];

            if (Schema::hasColumn('solicitudes_compra_alistamiento', 'estado_servicio')) {
                $datosUpdate['estado_servicio'] = SolicitudCompraAlistamiento::ESTADO_SERVICIO_EN_PROCESO;
                $datosUpdate['ubicacion_movimiento_id'] = $movimiento?->id;
                $datosUpdate['fecha_inicio_proceso'] = $ahora;
            }

            if (! empty($validated['observaciones'])) {
                $datosUpdate['observaciones'] = trim((string) $validated['observaciones']);
            }

            $solBloqueada->update($datosUpdate);

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Inicio de Servicio Externo (Alistamiento)']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => sprintf(
                    'Servicio "%s" iniciado en proveedor %s por %s. Traslado asignado a %s (Movimiento #%s).',
                    $nombreServicioResumen,
                    $nombreProveedorResumen,
                    $usuario->name,
                    $responsable->name,
                    $movimiento?->id ?? 'N/A',
                ),
                'fecha_movimiento' => $ahora,
            ]);
        });

        return back()->with(
            'success',
            "Servicio «{$nombreServicioResumen}» en {$nombreProveedorResumen} marcado como En proceso y solicitud de movimiento físico generada.",
        );
    }

    /**
     * Cierra operativamente un servicio ('completado') y opcionalmente dispara el movimiento físico de regreso
     * hacia un patio, bodega o Alistamiento con su Conductor o Vendedor asignado.
     */
    public function finalizarProcesoServicio(Request $request, SolicitudCompraAlistamiento $solicitud): RedirectResponse
    {
        abort_unless(
            $solicitud->categoria_solicitud === SolicitudCompraAlistamiento::CATEGORIA_SERVICIO,
            409,
            'Esta solicitud no corresponde a un servicio externo de Alistamiento.',
        );

        $generarRetorno = $request->boolean('generar_movimiento_retorno') || $request->filled('destino_retorno_id');

        $validated = $request->validate([
            'generar_movimiento_retorno' => ['nullable', 'boolean'],
            'destino_retorno_id' => [$generarRetorno ? 'required' : 'nullable', 'integer', 'exists:patios,id_patio'],
            'responsable_traslado_id' => [$generarRetorno ? 'required' : 'nullable', 'integer', 'exists:users,id'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ], [
            'destino_retorno_id.required' => 'Selecciona el patio o bodega destino para el movimiento de retorno.',
            'responsable_traslado_id.required' => 'Asigna un Conductor o Vendedor para el movimiento de retorno.',
        ]);

        $usuario = $request->user();
        $movimientoRetornoId = null;

        DB::transaction(function () use ($solicitud, $validated, $usuario, $generarRetorno, &$movimientoRetornoId): void {
            $solBloqueada = SolicitudCompraAlistamiento::query()
                ->with(['vehiculo', 'proveedor:id_proveedor,nombre'])
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            $ahora = now();
            $datosUpdate = [];

            if (Schema::hasColumn('solicitudes_compra_alistamiento', 'estado_servicio')) {
                $datosUpdate['estado_servicio'] = SolicitudCompraAlistamiento::ESTADO_SERVICIO_COMPLETADO;
                $datosUpdate['fecha_finalizacion'] = $ahora;
            }

            if (isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== '') {
                $datosUpdate['observaciones'] = trim((string) $validated['observaciones']);
            }

            if ($generarRetorno && $solBloqueada->vehiculo !== null && ! empty($validated['destino_retorno_id']) && ! empty($validated['responsable_traslado_id'])) {
                $patioDestino = Patio::query()->findOrFail((int) $validated['destino_retorno_id']);
                $movRetorno = UbicacionVehiculoController::registrarSolicitudRetornoDesdeProveedor(
                    $usuario,
                    $solBloqueada->vehiculo,
                    $patioDestino,
                    (int) $validated['responsable_traslado_id'],
                    "Retorno desde {$solBloqueada->proveedor_alistamiento_nombre} al finalizar servicio {$solBloqueada->categoria_item}.",
                );
                if ($movRetorno !== null && Schema::hasColumn('solicitudes_compra_alistamiento', 'ubicacion_movimiento_retorno_id')) {
                    $datosUpdate['ubicacion_movimiento_retorno_id'] = $movRetorno->id;
                    $movimientoRetornoId = $movRetorno->id;
                }
            }

            $solBloqueada->update($datosUpdate);

            if ($solBloqueada->id_vehiculo !== null) {
                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Finalización de Servicio Externo (Alistamiento)']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $solBloqueada->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => sprintf(
                        'Servicio "%s" marcado como Completado por %s.%s',
                        $solBloqueada->categoria_item ?: 'Servicio externo',
                        $usuario->name,
                        $movimientoRetornoId !== null ? " Solicitud de retorno generada (Movimiento #{$movimientoRetornoId})." : '',
                    ),
                    'fecha_movimiento' => $ahora,
                ]);
            }
        });

        return back()->with(
            'success',
            $movimientoRetornoId !== null
                ? "Servicio marcado como Completado y solicitud de traslado de retorno (#{$movimientoRetornoId}) generada."
                : 'Servicio marcado como Completado correctamente.',
        );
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

    public function guardarChecklistElectricoServicio(Request $request, SolicitudCompraAlistamiento $solicitud): RedirectResponse
    {
        abort_unless(
            $solicitud->categoria_solicitud === SolicitudCompraAlistamiento::CATEGORIA_SERVICIO,
            409,
            'Esta solicitud no corresponde a un servicio externo de Alistamiento.',
        );

        $validated = $request->validate([
            'todo_electrico_ok' => ['required', 'boolean'],
            'fallos_electricos' => ['nullable', 'array'],
            'fallos_electricos.*' => ['string', 'max:100'],
            'fallos_electricos_detalle' => ['nullable', 'string', 'max:500'],
        ]);

        $usuario = $request->user();
        $todoOk = (bool) $validated['todo_electrico_ok'];
        $fallos = $todoOk
            ? []
            : array_values(array_unique(array_filter(array_map(
                static fn (mixed $v): string => trim((string) $v),
                is_array($validated['fallos_electricos'] ?? null) ? $validated['fallos_electricos'] : [],
            ))));
        $detalle = $todoOk
            ? ''
            : trim((string) ($validated['fallos_electricos_detalle'] ?? ''));

        $datosElectricos = [
            'todo_electrico_ok' => $todoOk,
            'fallos_electricos' => $fallos,
            'fallos_electricos_detalle' => $detalle,
        ];

        $placa = $solicitud->id_vehiculo ?? $solicitud->placa_referencia ?? "SRV-{$solicitud->id}";
        $ahora = now();

        DB::transaction(function () use ($solicitud, $usuario, $datosElectricos, $todoOk, $fallos, $detalle, $ahora): void {
            $solBloqueada = SolicitudCompraAlistamiento::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            $solBloqueada->update([
                'checklist_electrico_completado' => true,
                'checklist_electrico_datos' => $datosElectricos,
                'checklist_electrico_at' => $ahora,
                'checklist_electrico_user_id' => $usuario->id,
            ]);

            // Sincronizar con el checklist_sencillo del vehículo en Alistamiento
            $orden = $solBloqueada->id_alistamiento !== null
                ? AlistamientoVehiculo::query()->whereKey($solBloqueada->id_alistamiento)->lockForUpdate()->first()
                : ($solBloqueada->id_vehiculo !== null
                    ? AlistamientoVehiculo::query()->where('id_vehiculo', $solBloqueada->id_vehiculo)->latest('id_alistamiento')->lockForUpdate()->first()
                    : null);

            if ($orden !== null) {
                $sencillo = is_array($orden->checklist_sencillo) ? $orden->checklist_sencillo : [];
                $sencillo['todo_electrico_ok'] = $todoOk;
                $sencillo['fallos_electricos'] = $fallos;
                $sencillo['fallos_electricos_detalle'] = $detalle;
                $orden->update(['checklist_sencillo' => $sencillo]);
            }

            if ($solBloqueada->id_vehiculo !== null) {
                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Verificación Eléctrica Previa a Cierre de Servicio']);
                $resumenElec = $todoOk
                    ? 'Sin novedades eléctricas (Todo está bien)'
                    : 'Novedades detectadas: '.($fallos !== [] ? implode(', ', $fallos) : 'Sin ítem específico').($detalle !== '' ? " · {$detalle}" : '');

                Movimientos_vehiculo::create([
                    'id_vehiculo' => $solBloqueada->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => "Verificación del Sistema Eléctrico completada por {$usuario->name} para servicio #{$solBloqueada->id}: {$resumenElec}.",
                    'fecha_movimiento' => $ahora,
                ]);
            }
        });

        return back()->with(
            'success',
            "Verificación del Sistema Eléctrico guardada para {$placa}. Ya puedes liquidar y cerrar el servicio.",
        );
    }

    public function completarServicio(Request $request, SolicitudCompraAlistamiento $solicitud): RedirectResponse
    {
        abort_unless(
            $solicitud->categoria_solicitud === SolicitudCompraAlistamiento::CATEGORIA_SERVICIO,
            409,
            'Esta solicitud corresponde a repuestos/herramientas y debe gestionarse desde el módulo de Compras.',
        );

        if (! (bool) $solicitud->checklist_electrico_completado) {
            throw ValidationException::withMessages([
                'checklist_electrico' => '⚡ Complete primero la verificación del Sistema Eléctrico para habilitar el cierre y liquidación del servicio.',
            ]);
        }

        $validated = $request->validate([
            'proveedor_id' => ['required_without:proveedor_alistamiento_id', 'nullable', 'integer', 'exists:proveedores,id_proveedor'],
            'proveedor_alistamiento_id' => ['required_without:proveedor_id', 'nullable', 'integer', 'exists:proveedores_alistamiento,id'],
            'valor_servicio' => ['required', 'numeric', 'min:0.01', 'max:999999.99'],
            'numero_factura' => ['nullable', 'string', 'max:80'],
            'archivo_factura' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'archivo_comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'fecha_comprobante' => ['nullable', 'date'],
            'nombre_pagador' => ['nullable', 'string', 'max:180'],
            'beneficiario' => ['nullable', 'string', 'max:180'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'banco_comprobante' => ['nullable', 'string', 'max:120'],
            'lectura_manual_forzada' => ['nullable', 'boolean'],
            'datos_ocr_comprobante' => ['nullable', 'string', 'max:8000'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ], [
            'proveedor_id.required_without' => 'Debes seleccionar un proveedor para liquidar el servicio.',
            'proveedor_alistamiento_id.required_without' => 'Debes seleccionar un proveedor para liquidar el servicio.',
            'valor_servicio.required' => 'Debes ingresar el valor real del servicio.',
            'archivo_factura.required' => 'Es obligatorio adjuntar la factura (PDF o imagen).',
            'archivo_comprobante.required' => 'Es obligatorio adjuntar el comprobante de pago (PDF o imagen).',
        ]);

        $usuario = $request->user();
        $placa = $solicitud->id_vehiculo ?? $solicitud->placa_referencia ?? "SRV-{$solicitud->id}";
        $carpeta = "alistamiento/servicios/{$placa}";

        $rutaFactura = $request->file('archivo_factura')->store($carpeta, 'local');
        $rutaComprobante = $request->file('archivo_comprobante')->store($carpeta, 'local');

        if (! is_string($rutaFactura) || ! is_string($rutaComprobante)) {
            if (is_string($rutaFactura)) {
                Storage::disk('local')->delete($rutaFactura);
            }
            if (is_string($rutaComprobante)) {
                Storage::disk('local')->delete($rutaComprobante);
            }
            throw new RuntimeException('No se pudieron almacenar los respaldos privados del servicio.');
        }

        $valorServicio = round((float) $validated['valor_servicio'], 2);

        try {
            DB::transaction(function () use (
                $request,
                $solicitud,
                $validated,
                $usuario,
                $rutaFactura,
                $rutaComprobante,
                $valorServicio,
            ): void {
                $solBloqueada = SolicitudCompraAlistamiento::query()
                    ->whereKey($solicitud->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($solBloqueada->estado === 'comprado') {
                    throw ValidationException::withMessages([
                        'solicitud' => 'Este servicio ya fue liquidado y marcado como completado anteriormente.',
                    ]);
                }

                $provAlistamiento = ! empty($validated['proveedor_alistamiento_id'])
                    ? ProveedorAlistamiento::query()->findOrFail((int) $validated['proveedor_alistamiento_id'])
                    : null;

                if (! empty($validated['proveedor_id'])) {
                    $proveedor = Proveedor::query()->findOrFail((int) $validated['proveedor_id']);
                } else {
                    $proveedor = Proveedor::query()->firstOrCreate(
                        ['nombre' => $provAlistamiento->nombre],
                        [
                            'ruc' => $provAlistamiento->ruc_ci,
                            'telefono' => $provAlistamiento->telefono,
                            'direccion' => $provAlistamiento->direccion,
                            'tipo' => 'Taller / Alistamiento',
                        ],
                    );
                }

                $numeroFactura = isset($validated['numero_factura']) && trim((string) $validated['numero_factura']) !== ''
                    ? trim((string) $validated['numero_factura'])
                    : null;
                $observaciones = isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
                    ? trim((string) $validated['observaciones'])
                    : $solBloqueada->observaciones;

                $datosOcr = null;
                if (is_string($validated['datos_ocr_comprobante'] ?? null) && trim($validated['datos_ocr_comprobante']) !== '') {
                    $dec = json_decode($validated['datos_ocr_comprobante'], true);
                    if (is_array($dec)) {
                        $datosOcr = $dec;
                    }
                }

                $fechaComp = isset($validated['fecha_comprobante']) && trim((string) $validated['fecha_comprobante']) !== ''
                    ? trim((string) $validated['fecha_comprobante'])
                    : null;
                $nombrePagador = isset($validated['nombre_pagador']) && trim((string) $validated['nombre_pagador']) !== ''
                    ? trim((string) $validated['nombre_pagador'])
                    : null;
                $numComp = isset($validated['numero_comprobante']) && trim((string) $validated['numero_comprobante']) !== ''
                    ? trim((string) $validated['numero_comprobante'])
                    : null;
                $bancoComp = isset($validated['banco_comprobante']) && trim((string) $validated['banco_comprobante']) !== ''
                    ? trim((string) $validated['banco_comprobante'])
                    : null;
                $lecturaManual = (bool) ($validated['lectura_manual_forzada'] ?? false);
                $ahora = now();

                $updateSol = [
                    'estado' => 'comprado',
                    'proveedor_id' => $proveedor->id_proveedor,
                    'monto_final' => $valorServicio,
                    'numero_factura' => $numeroFactura,
                    'ruta_factura' => $rutaFactura,
                    'ruta_comprobante' => $rutaComprobante,
                    'saldado_por_user_id' => $usuario->id,
                    'fecha_saldado' => $ahora,
                    'servicio_completado_at' => $ahora,
                    'servicio_completado_user_id' => $usuario->id,
                    'fecha_comprobante' => $fechaComp,
                    'nombre_pagador' => $nombrePagador,
                    'numero_comprobante' => $numComp,
                    'monto_comprobante' => $valorServicio,
                    'banco_comprobante' => $bancoComp,
                    'lectura_manual_forzada' => $lecturaManual,
                    'datos_ocr_comprobante' => $datosOcr,
                    'observaciones' => $observaciones,
                ];

                if (Schema::hasColumn('solicitudes_compra_alistamiento', 'estado_servicio')) {
                    $updateSol['estado_servicio'] = SolicitudCompraAlistamiento::ESTADO_SERVICIO_COMPLETADO;
                    $updateSol['fecha_finalizacion'] = $solBloqueada->fecha_finalizacion ?? $ahora;
                }

                if ($provAlistamiento !== null && Schema::hasColumn('solicitudes_compra_alistamiento', 'proveedor_alistamiento_id')) {
                    $updateSol['proveedor_alistamiento_id'] = $provAlistamiento->id;
                    $updateSol['proveedor_alistamiento_nombre'] = $provAlistamiento->nombre;
                }

                $solBloqueada->update($updateSol);

                // Si el servicio provino de Etapa 2, marcar también el registro de Etapa 2 como saldado
                $servicioEtapa2 = null;
                if ($solBloqueada->id_vehiculo !== null
                    && $solBloqueada->origen === 'Etapa 2'
                    && is_string($solBloqueada->tipo_orden)
                    && array_key_exists($solBloqueada->tipo_orden, AlistamientoPreparacionServicio::TIPOS)
                    && Schema::hasTable('alistamiento_preparacion_servicios')) {
                    $servicioEtapa2 = AlistamientoPreparacionServicio::query()->updateOrCreate(
                        [
                            'id_vehiculo' => $solBloqueada->id_vehiculo,
                            'tipo_servicio' => $solBloqueada->tipo_orden,
                        ],
                        [
                            'orden_alistamiento_id' => $solBloqueada->id_alistamiento,
                            'es_opcional' => true,
                            'proveedor_nombre' => $proveedor->nombre,
                            'monto_final' => $valorServicio,
                            'numero_factura' => $numeroFactura,
                            'ruta_factura' => $rutaFactura,
                            'ruta_comprobante' => $rutaComprobante,
                            'saldado_por_user_id' => $usuario->id,
                            'fecha_saldado' => $ahora,
                            'estado' => 'saldado',
                        ],
                    );
                }

                // Sincronizar asiento en Módulo Contable centralizado (idempotente)
                app(ContabilidadService::class)->registrarDesdeModulo([
                    'tipo_movimiento' => 'egreso',
                    'origen_modulo' => $servicioEtapa2 !== null ? 'Alistamiento - Etapa 2' : 'Alistamiento - Servicios',
                    'referencia_tabla' => $servicioEtapa2 !== null
                        ? 'alistamiento_preparacion_servicios'
                        : 'solicitudes_compra_alistamiento',
                    'referencia_id' => $servicioEtapa2 !== null ? $servicioEtapa2->id : $solBloqueada->id,
                    'id_vehiculo' => $solBloqueada->id_vehiculo ?? $solBloqueada->placa_referencia,
                    'id_proveedor' => $proveedor->id_proveedor,
                    'user_id' => $usuario->id,
                    'numero_factura' => $numeroFactura,
                    'clave_acceso_sri' => $request->input('clave_acceso_sri') ?: null,
                    'fecha_emision_factura' => $request->input('fecha_emision_factura') ?: ($fechaComp ?? now()->format('Y-m-d')),
                    'ruc_emisor' => $request->input('ruc_emisor') ?: ($proveedor->ruc_cedula ?? null),
                    'razon_social_emisor' => $request->input('razon_social_emisor') ?: $proveedor->nombre,
                    'subtotal_0' => $request->filled('subtotal_0') ? (float) $request->input('subtotal_0') : null,
                    'subtotal_iva' => $request->filled('subtotal_iva') ? (float) $request->input('subtotal_iva') : null,
                    'porcentaje_iva' => $request->filled('porcentaje_iva') ? (float) $request->input('porcentaje_iva') : null,
                    'valor_iva' => $request->filled('valor_iva') ? (float) $request->input('valor_iva') : null,
                    'total_factura' => $valorServicio,
                    'retencion_ir_id' => $request->filled('retencion_ir_id') ? (int) $request->input('retencion_ir_id') : null,
                    'retencion_iva_id' => $request->filled('retencion_iva_id') ? (int) $request->input('retencion_iva_id') : null,
                    'numero_comprobante' => $numComp,
                    'fecha_hora_comprobante' => $fechaComp,
                    'nombre_pagador' => $nombrePagador,
                    'beneficiario' => $proveedor->nombre,
                    'ruta_factura' => $rutaFactura,
                    'ruta_comprobante' => $rutaComprobante,
                    'estado' => 'pagado',
                    'datos_ocr_json' => $datosOcr,
                ]);

                if (Schema::hasTable('registro_pagos')) {
                    RegistroPago::query()->create([
                        'modulo_origen' => 'alistamiento_servicios',
                        'referencia_id' => $solBloqueada->id,
                        'id_vehiculo' => $solBloqueada->id_vehiculo,
                        'proveedor_id' => $proveedor->id_proveedor,
                        'user_id' => $usuario->id,
                        'fecha_comprobante' => $fechaComp,
                        'nombre_pagador' => $nombrePagador,
                        'numero_comprobante' => $numComp,
                        'monto_comprobante' => $valorServicio,
                        'banco_comprobante' => $bancoComp,
                        'ruta_comprobante' => $rutaComprobante,
                        'lectura_manual_forzada' => $lecturaManual,
                        'datos_ocr_comprobante' => $datosOcr,
                        'observaciones' => $observaciones,
                    ]);
                }

                if ($solBloqueada->id_vehiculo !== null) {
                    $vehiculoBloqueado = Vehiculo::query()
                        ->with('clase:id_clase,nombre')
                        ->whereKey($solBloqueada->id_vehiculo)
                        ->lockForUpdate()
                        ->first();

                    if ($vehiculoBloqueado !== null) {
                        $conceptoServicio = CostoVehiculoService::conceptoDesdeSolicitudCompra(
                            $solBloqueada,
                            $vehiculoBloqueado,
                        );

                        CostoVehiculoService::registrarDesdeOrigenExterno(
                            $vehiculoBloqueado,
                            $servicioEtapa2 !== null ? 'Alistamiento - Etapa 2' : 'Alistamiento - Servicios',
                            $servicioEtapa2 !== null ? $servicioEtapa2->id : $solBloqueada->id,
                            [
                                'user_id' => $usuario->id,
                                'proveedor_id' => $proveedor->id_proveedor,
                                'categoria' => CostoVehiculoService::categoriaDesdeSolicitudCompra($solBloqueada),
                                'concepto' => $conceptoServicio,
                                'monto' => $valorServicio,
                                'fecha_pago' => $fechaComp ?? now()->format('Y-m-d'),
                                'nombre_pagador' => $nombrePagador,
                                'numero_comprobante' => $numComp,
                                'numero_factura' => $numeroFactura,
                                'banco_comprobante' => $bancoComp,
                                'ruta_comprobante' => $rutaComprobante,
                                'ruta_factura' => $rutaFactura,
                                'lectura_manual_forzada' => $lecturaManual,
                                'datos_ocr_json' => $datosOcr,
                                'observaciones' => $observaciones,
                            ],
                        );

                        $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Servicio Externo Alistamiento']);
                        Movimientos_vehiculo::create([
                            'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                            'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                            'id_usuario' => $usuario->id,
                            'descripcion' => sprintf(
                                'Servicio externo liquidado por %s · %s · Proveedor: %s%s · Valor: $%s (sumado a gastos acumulados del vehículo).',
                                $usuario->name,
                                $conceptoServicio,
                                $proveedor->nombre,
                                $numeroFactura ? " · Factura: {$numeroFactura}" : '',
                                number_format($valorServicio, 2, '.', ','),
                            ),
                            'fecha_movimiento' => $ahora,
                        ]);
                    }
                }
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete([$rutaFactura, $rutaComprobante]);
            throw $e;
        }

        return back()->with(
            'success',
            'Servicio externo liquidado ($'.number_format($valorServicio, 2).") para {$placa} y cargado a Costos del vehículo.",
        );
    }

    public function verArchivoServicio(
        Request $request,
        SolicitudCompraAlistamiento $solicitud,
        string $tipo,
    ): StreamedResponse {
        abort_unless(in_array($tipo, ['factura', 'comprobante'], true), 404);

        $ruta = $tipo === 'factura' ? $solicitud->ruta_factura : $solicitud->ruta_comprobante;
        abort_unless(
            is_string($ruta) && $ruta !== '' && Storage::disk('local')->exists($ruta),
            404,
        );

        if ($request->boolean('download')) {
            $ext = pathinfo($ruta, PATHINFO_EXTENSION) ?: 'pdf';
            $placa = $solicitud->id_vehiculo ?? $solicitud->placa_referencia ?? $solicitud->id;

            return Storage::disk('local')->download(
                $ruta,
                "{$tipo}-servicio-{$placa}-{$solicitud->id}.{$ext}",
                ['X-Content-Type-Options' => 'nosniff'],
            );
        }

        return Storage::disk('local')->response($ruta, null, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Construye el listado de servicios externos pendientes/completados para la pestaña "Servicios".
     *
     * @return array{
     *     serviciosExternos: list<array<string, mixed>>,
     *     proveedoresGenerales: Collection,
     *     proveedoresAlistamientoCatalogo: Collection,
     *     resumenServicios: array{pendientes: int, completados: int, total: int, monto_total: float}
     * }
     */
    private function obtenerDatosServiciosExternos(): array
    {
        if (! Schema::hasTable('solicitudes_compra_alistamiento')
            || ! Schema::hasColumn('solicitudes_compra_alistamiento', 'categoria_solicitud')) {
            return [
                'serviciosExternos' => [],
                'proveedoresGenerales' => collect(),
                'proveedoresAlistamientoCatalogo' => collect(),
                'resumenServicios' => [
                    'pendientes' => 0,
                    'completados' => 0,
                    'total' => 0,
                    'monto_total' => 0.0,
                ],
            ];
        }

        $solicitudesServicio = SolicitudCompraAlistamiento::query()
            ->with([
                'vehiculo.marca:id_marca,nombre',
                'vehiculo.clase:id_clase,nombre',
                'vehiculo.color:id_color,nombre',
                'vehiculo.estado:id_estado,nombre',
                'alistamiento.validacionDocumento:id,datos_ingreso',
                'solicitante:id,name',
                'proveedor:id_proveedor,nombre',
                'proveedorAlistamiento:id,rubro,nombre,modalidad_cobro',
                'servicioCompletadoPor:id,name',
                'checklistElectricoPor:id,name',
                'saldadoPor:id,name',
                ...(Schema::hasTable('ubicacion_movimientos') && Schema::hasColumn('solicitudes_compra_alistamiento', 'ubicacion_movimiento_id')
                    ? ['ubicacionMovimiento:id,estado,ubicacion_destino_nombre,responsable_traslado_id']
                    : []),
            ])
            ->where('categoria_solicitud', SolicitudCompraAlistamiento::CATEGORIA_SERVICIO)
            ->orderByRaw("CASE estado WHEN 'pendiente' THEN 1 WHEN 'en_gestion' THEN 2 WHEN 'comprado' THEN 3 ELSE 4 END")
            ->orderByDesc('created_at')
            ->get();

        $sinVehiculo = $solicitudesServicio->filter(static fn (SolicitudCompraAlistamiento $s): bool => $s->vehiculo === null);
        $marcasPorId = $sinVehiculo->isNotEmpty()
            ? DB::table('marca_vehiculos')->pluck('nombre', 'id_marca')
            : collect();
        $coloresPorId = $sinVehiculo->isNotEmpty()
            ? DB::table('color_vehiculos')->pluck('nombre', 'id_color')
            : collect();

        $items = $solicitudesServicio->map(function (SolicitudCompraAlistamiento $s) use ($marcasPorId, $coloresPorId): array {
            $vehiculo = $s->vehiculo;
            $placa = $vehiculo?->id_vehiculo ?? $s->placa_referencia ?? "SRV-{$s->id}";
            $datosIngreso = is_array($s->alistamiento?->validacionDocumento?->datos_ingreso)
                ? $s->alistamiento->validacionDocumento->datos_ingreso
                : [];
            $marca = $vehiculo?->marca?->nombre
                ?? ($marcasPorId[$datosIngreso['id_marca'] ?? null] ?? null)
                ?? ($datosIngreso['marca_nombre'] ?? 'Sin marca');
            $color = $vehiculo?->color?->nombre
                ?? ($coloresPorId[$datosIngreso['id_color'] ?? null] ?? null)
                ?? ($datosIngreso['color_nombre'] ?? '');

            $itemsFaltantes = is_array($s->items_faltantes) ? $s->items_faltantes : [];
            $tituloServicio = trim((string) ($itemsFaltantes[0]['item'] ?? '')) ?: ($s->categoria_item ?: 'Servicio externo');
            $detalleServicio = trim((string) ($itemsFaltantes[0]['detalle'] ?? '')) ?: trim((string) ($itemsFaltantes[0]['motivo'] ?? ''));

            $completado = $s->estado === 'comprado';

            return [
                'id' => $s->id,
                'id_vehiculo' => $vehiculo?->id_vehiculo,
                'placa' => $placa,
                'marca' => $marca,
                'modelo' => $vehiculo?->modelo ?? ($datosIngreso['modelo'] ?? 'Sin modelo'),
                'anio' => $vehiculo?->anio ?? ($datosIngreso['anio'] ?? null),
                'color' => $color,
                'clase_vehiculo' => $vehiculo?->clase?->nombre,
                'estado_vehiculo' => $vehiculo?->estado?->nombre ?? 'En proceso',
                'servicio_titulo' => $tituloServicio,
                'servicio_detalle' => $detalleServicio,
                'categoria_item' => $s->categoria_item ?: 'Servicio',
                'tipo_orden' => $s->tipo_orden,
                'origen' => $s->origen ?: 'Alistamiento - Etapa 1',
                'solicitante_nombre' => $s->solicitante?->name ?? 'Alistamiento',
                'proveedor_id' => $s->proveedor_id,
                'proveedor_alistamiento_id' => $s->proveedor_alistamiento_id,
                'proveedor_nombre' => $s->proveedor?->nombre
                    ?? $s->proveedorAlistamiento?->nombre
                    ?? $s->proveedor_alistamiento_nombre,
                'cantidad_piezas' => $s->cantidad_piezas,
                'piezas_esponja' => (int) ($s->piezas_esponja ?? 0),
                'cantidad_placas' => $s->cantidad_placas,
                'tipo_trabajo_placa' => $s->tipo_trabajo_placa,
                'tipo_trabajo_placa_etiqueta' => $s->tipo_trabajo_placa
                    ? (SolicitudCompraAlistamiento::TIPOS_TRABAJO_PLACA[$s->tipo_trabajo_placa] ?? $s->tipo_trabajo_placa)
                    : null,
                'modalidad_cobro' => $s->modalidad_cobro,
                'monto_estimado' => $s->monto_estimado !== null ? (float) $s->monto_estimado : null,
                'valor_servicio' => $s->monto_final !== null ? (float) $s->monto_final : null,
                'numero_factura' => $s->numero_factura,
                'factura_url' => $s->ruta_factura ? route('alistamiento.servicios.archivo.ver', [$s->id, 'factura']) : null,
                'comprobante_url' => $s->ruta_comprobante ? route('alistamiento.servicios.archivo.ver', [$s->id, 'comprobante']) : null,
                'completado' => $completado,
                'estado' => $completado ? 'completado' : 'pendiente',
                'estado_servicio' => $s->estado_servicio ?? ($completado ? 'completado' : 'solicitado'),
                'ubicacion_movimiento_id' => $s->ubicacion_movimiento_id,
                'ubicacion_movimiento_estado' => $s->relationLoaded('ubicacionMovimiento') ? $s->ubicacionMovimiento?->estado : null,
                'ubicacion_movimiento_destino' => $s->relationLoaded('ubicacionMovimiento') ? $s->ubicacionMovimiento?->ubicacion_destino_nombre : null,
                'ubicacion_movimiento_retorno_id' => $s->ubicacion_movimiento_retorno_id,
                'fecha_inicio_proceso' => $s->fecha_inicio_proceso?->format('d/m/Y H:i'),
                'fecha_finalizacion' => $s->fecha_finalizacion?->format('d/m/Y H:i'),
                'completado_por' => $s->servicioCompletadoPor?->name ?? $s->saldadoPor?->name,
                'completado_at' => ($s->servicio_completado_at ?? $s->fecha_saldado)?->format('d/m/Y H:i'),
                'checklist_electrico_completado' => (bool) $s->checklist_electrico_completado,
                'checklist_electrico_datos' => is_array($s->checklist_electrico_datos) ? $s->checklist_electrico_datos : null,
                'checklist_electrico_at' => $s->checklist_electrico_at?->format('d/m/Y H:i'),
                'checklist_electrico_por' => $s->checklistElectricoPor?->name,
                'observaciones' => $s->observaciones ?? '',
                'fecha_solicitud' => $s->created_at?->format('d/m/Y H:i'),
            ];
        })->values();

        $proveedoresAlistamientoCatalogo = Schema::hasTable('proveedores_alistamiento')
            ? ProveedorAlistamiento::query()
                ->where('activo', true)
                ->orderBy('rubro')
                ->orderBy('nombre')
                ->get(['id', 'rubro', 'nombre', 'modalidad_cobro', 'tarifa_base'])
                ->map(static fn (ProveedorAlistamiento $p): array => [
                    'id' => $p->id,
                    'rubro' => $p->rubro,
                    'rubro_etiqueta' => ProveedorAlistamiento::RUBROS_ETAPA1[$p->rubro] ?? ucfirst($p->rubro),
                    'nombre' => $p->nombre,
                    'modalidad_cobro' => $p->modalidad_cobro,
                    'tarifa_base' => $p->tarifa_base !== null ? (float) $p->tarifa_base : null,
                ])
                ->values()
            : collect();

        $pendientesCount = $items->where('completado', false)->count();
        $completadosCount = $items->where('completado', true)->count();

        $responsablesTraslado = User::query()
            ->whereHas('roles', static fn ($q) => $q->whereIn('name', ['Conductor', 'Vendedor']))
            ->with('roles:id,name')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (User $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'roles' => $u->roles->pluck('name')->values()->all(),
            ])
            ->values()
            ->all();

        return [
            'serviciosExternos' => $items->all(),
            'proveedoresGenerales' => Proveedor::query()->orderBy('nombre')->get(['id_proveedor', 'nombre', 'tipo']),
            'proveedoresAlistamientoCatalogo' => $proveedoresAlistamientoCatalogo,
            'responsablesTraslado' => $responsablesTraslado,
            'resumenServicios' => [
                'pendientes' => $pendientesCount,
                'completados' => $completadosCount,
                'total' => $items->count(),
                'monto_total' => round((float) $items->where('completado', true)->sum('valor_servicio'), 2),
            ],
        ];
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

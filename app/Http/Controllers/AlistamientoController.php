<?php

namespace App\Http\Controllers;

use App\Models\AlistamientoVehiculo;
use App\Models\Estado_vehiculo as EstadoVehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Patio;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_movimiento;
use App\Models\User;
use App\Models\Vehiculo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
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

            $listado->push([
                'id_alistamiento' => $orden->id_alistamiento,
                'id_vehiculo' => $vehiculo?->id_vehiculo,
                'placa' => $placa,
                'en_validacion_documental' => $vehiculo === null,
                'categoria_ingreso' => $vehiculo?->metodo_ingreso ?? $validacion?->categoria_ingreso ?? 'particular',
                'marca' => $marcaNombre,
                'clase' => $claseNombre ?? 'Sin clase',
                'tipo_vehiculo' => $tipoVehiculoNombre ?? $claseNombre ?? 'Estándar',
                'requiere_palancas' => $requierePalancas,
                'modelo' => $vehiculo?->modelo ?? ($datosIngreso['modelo'] ?? 'Sin modelo'),
                'anio' => $vehiculo?->anio ?? ($datosIngreso['anio'] ?? null),
                'color' => $colorNombre,
                'patio' => $vehiculo?->patio?->nombre ?? 'Alistamiento',
                'id_patio' => $orden->patio_destino_id
                    ?? ($vehiculo?->patio?->nombre === 'Alistamiento' ? null : $vehiculo?->id_patio),
                'proveedor_nombre' => $proveedorNombre,
                'lugar_retiro' => $orden->lugar_retiro ?? $vehiculo?->lugar_retiro ?? $validacion?->lugar_retiro,
                'conductor_nombre' => $orden->conductor?->name,
                'patio_destino_nombre' => $orden->patioDestino?->nombre ?? $vehiculo?->patio?->nombre,
                'entregado_alistamiento_en' => $orden->entregado_alistamiento_en?->format('d/m/Y H:i'),
                'fecha_planificada_retiro' => $orden->fecha_planificada_retiro?->format('Y-m-d\TH:i'),
                'fecha_planificada_texto' => $orden->fecha_planificada_retiro?->format('d/m/Y H:i'),
                'retiro_confirmado_en' => $orden->retiro_confirmado_en?->format('d/m/Y H:i'),
                'fecha_recepcion_fisica' => $orden->fecha_recepcion_fisica?->format('d/m/Y H:i'),
                'kilometraje' => $vehiculo?->kilometraje,
                'imagen_url' => $imagenUrl,
                'estado_vehiculo' => $vehiculo?->estado?->nombre ?? 'En Validación Documental',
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
                'fotos_recepcion' => $fotosRecepcion,
                'alertas_compras_activas_count' => (int) ($orden->alertas_compras_activas_count ?? 0),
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

            $listado->push([
                'id_alistamiento' => null,
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'placa' => $vehiculo->id_vehiculo,
                'en_validacion_documental' => false,
                'categoria_ingreso' => $vehiculo->metodo_ingreso ?? 'particular',
                'marca' => $vehiculo->marca?->nombre ?? 'Sin marca',
                'clase' => $claseNombre ?? 'Sin clase',
                'tipo_vehiculo' => $tipoVehiculoNombre ?? $claseNombre ?? 'Estándar',
                'requiere_palancas' => $requierePalancas,
                'modelo' => $vehiculo->modelo,
                'anio' => $vehiculo->anio,
                'color' => $vehiculo->color?->nombre ?? 'Sin color',
                'patio' => $vehiculo->patio?->nombre ?? 'Alistamiento',
                'id_patio' => $vehiculo->patio?->nombre === 'Alistamiento' ? null : $vehiculo->id_patio,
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
            'resumen' => [
                'total' => $listado->count(),
                'pendientes_validacion' => $listado->where('estado_alistamiento', 'pendiente_validacion_documental')->count(),
                'listos_retiro' => $listado->where('estado_alistamiento', 'listo_para_retirar')->count(),
                'pendientes_retiro' => $listado->where('estado_alistamiento', 'pendiente_retiro')->count(),
                'pendientes' => $listado->where('estado_alistamiento', 'pendiente')->count(),
                'en_proceso' => $listado->where('estado_alistamiento', 'en_proceso')->count(),
            ],
            'success' => session('success'),
        ]);
    }

    public function asignarConductor(Request $request, AlistamientoVehiculo $alistamiento): RedirectResponse
    {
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

                if ($itemsFaltantes !== []) {
                    $alertaGenerada = true;
                    $placaRef = $ordenBloqueada->id_vehiculo ?? $ordenBloqueada->placa_referencia ?? 'SIN-PLACA';

                    $alertaActiva = SolicitudCompraAlistamiento::query()
                        ->where('id_alistamiento', $ordenBloqueada->id_alistamiento)
                        ->whereIn('estado', ['pendiente', 'en_gestion'])
                        ->lockForUpdate()
                        ->first();

                    if ($alertaActiva !== null) {
                        $alertaActiva->update([
                            'id_vehiculo' => $ordenBloqueada->id_vehiculo,
                            'placa_referencia' => $placaRef,
                            'solicitante_user_id' => $usuario->id,
                            'items_faltantes' => $itemsFaltantes,
                            'observaciones' => $observaciones,
                        ]);
                    } else {
                        SolicitudCompraAlistamiento::create([
                            'id_vehiculo' => $ordenBloqueada->id_vehiculo,
                            'placa_referencia' => $placaRef,
                            'id_alistamiento' => $ordenBloqueada->id_alistamiento,
                            'solicitante_user_id' => $usuario->id,
                            'items_faltantes' => $itemsFaltantes,
                            'observaciones' => $observaciones,
                            'estado' => 'pendiente',
                        ]);
                    }
                }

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
            'checklist' => ['nullable', 'array'],
            'checklist.*' => ['boolean'],
            'id_patio' => ['required', 'integer', 'exists:patios,id_patio'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ], [
            'id_patio.required' => 'Debes seleccionar el patio destino antes de aprobar y enviar el vehículo a Inventario.',
        ]);

        $checklistNormalizado = $this->normalizarChecklist($validated['checklist'] ?? []);
        $patioDestino = Patio::query()->findOrFail((int) $validated['id_patio']);
        $observaciones = isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
            ? trim((string) $validated['observaciones'])
            : null;

        DB::transaction(function () use ($request, $vehiculo, $checklistNormalizado, $patioDestino, $observaciones): void {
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
                'checklist_verificacion' => $checklistNormalizado,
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

            $completados = count(array_filter($checklistNormalizado));
            $total = count(AlistamientoVehiculo::CHECKLIST_BASE);

            $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Alistamiento Finalizado']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                'id_usuario' => $request->user()->id,
                'descripcion' => sprintf(
                    'Alistamiento finalizado por %s (ID: %d) · Patio asignado: %s · Checklist verificado: %d/%d ítems.%s Vehículo pasado a estado Disponible en Inventario.',
                    $request->user()->name,
                    $request->user()->id,
                    $patioDestino->nombre,
                    $completados,
                    $total,
                    $observaciones ? " Observaciones: {$observaciones}." : '',
                ),
                'fecha_movimiento' => now(),
            ]);
        });

        return back()->with('success', "Alistamiento finalizado para {$vehiculo->id_vehiculo}. La unidad pasó a Disponible en Inventario (Patio: {$patioDestino->nombre}).");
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

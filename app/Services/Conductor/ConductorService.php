<?php

namespace App\Services\Conductor;

use App\Models\AlistamientoVehiculo;
use App\Models\BodegaSolicitudRecepcion;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\CustodiaDocumentoVehiculo;
use App\Models\Documentos_vehiculo;
use App\Models\Estado_vehiculo as EstadoVehiculo;
use App\Models\Imagen_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_combustible;
use App\Models\Tipo_movimiento;
use App\Models\Transmision;
use App\Models\UbicacionMovimiento;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use App\Services\NotificacionService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class ConductorService
{
    /**
     * Construye el payload completo para la vista `Conductor/Index`.
     *
     * @return array<string, mixed>
     */
    public function construirDatosIndex(User $usuario): array
    {
        $esAdmin = $usuario->hasRole('Administrador');
        $totalItemsBase = count(AlistamientoVehiculo::CHECKLIST_BASE);

        $ordenes = AlistamientoVehiculo::query()
            ->with([
                'conductor:id,name',
                'patioDestino:id_patio,nombre',
                'validacionDocumento:id,placa,categoria_ingreso,estado_revision,datos_ingreso,lugar_retiro,usuario_conductor_id',
                'vehiculo.marca:id_marca,nombre',
                'vehiculo.clase:id_clase,nombre',
                'vehiculo.tipoVehiculo:id_tipo_vehiculo,nombre',
                'vehiculo.color:id_color,nombre',
                'vehiculo.patio:id_patio,nombre',
                'vehiculo.estado:id_estado,nombre',
                'vehiculo.proveedor:id_proveedor,nombre',
                'vehiculo.imagenPrincipal:id_imagen_vehiculo,id_vehiculo,ruta_imagen,es_principal',
                'vehiculo.custodias' => static fn ($q) => $q
                    ->with([
                        'usuarioEntrega:id,name',
                        'usuarioRecepcion:id,name',
                        'patioDestino:id_patio,nombre',
                        'patioActual:id_patio,nombre',
                    ])
                    ->orderByDesc('id_custodia'),
            ])
            ->withCount([
                'solicitudesCompra as alertas_compras_activas_count' => static fn ($q) => $q->whereIn('estado', ['pendiente', 'en_gestion']),
            ])
            ->whereIn('estado', ['pendiente_retiro', 'en_traslado'])
            ->whereNull('entregado_alistamiento_en')
            ->when(! $esAdmin, static function ($query) use ($usuario): void {
                $query->where(static function ($sub) use ($usuario): void {
                    $sub->where('conductor_user_id', $usuario->id)
                        ->orWhereNull('conductor_user_id');
                });
            })
            ->orderByRaw("CASE prioridad WHEN 'alta' THEN 1 WHEN 'media' THEN 2 WHEN 'baja' THEN 3 ELSE 4 END ASC")
            ->orderBy('created_at', 'asc')
            ->get();

        $ordenesSinVehiculo = $ordenes->filter(static fn (AlistamientoVehiculo $o): bool => $o->vehiculo === null);
        $marcasPorId = $ordenesSinVehiculo->isNotEmpty() ? DB::table('marca_vehiculos')->pluck('nombre', 'id_marca') : collect();
        $clasesPorId = $ordenesSinVehiculo->isNotEmpty() ? DB::table('clase_vehiculos')->pluck('nombre', 'id_clase') : collect();
        $coloresPorId = $ordenesSinVehiculo->isNotEmpty() ? DB::table('color_vehiculos')->pluck('nombre', 'id_color') : collect();
        $proveedoresPorId = $ordenesSinVehiculo->isNotEmpty() ? DB::table('proveedores')->pluck('nombre', 'id_proveedor') : collect();

        $placasOrdenes = $ordenes
            ->map(static fn (AlistamientoVehiculo $o): ?string => $o->id_vehiculo ?? $o->placa_referencia)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $movimientosActivosPorPlaca = ($placasOrdenes !== [] && Schema::hasTable('ubicacion_movimientos'))
            ? UbicacionMovimiento::query()
                ->whereIn('vehiculo_id', $placasOrdenes)
                ->whereIn('estado', [
                    UbicacionMovimiento::ESTADO_AUTORIZADO_EN_TRASLADO,
                    UbicacionMovimiento::ESTADO_PENDIENTE_APROBACION,
                ])
                ->orderByDesc('id')
                ->get()
                ->unique('vehiculo_id')
                ->keyBy('vehiculo_id')
            : collect();

        $patioAlistamientoDefault = Patio::query()
            ->whereRaw('LOWER(nombre) = ?', ['alistamiento'])
            ->first(['id_patio', 'nombre', ...(Schema::hasColumn('patios', 'tipo') ? ['tipo'] : [])]);

        $listado = $ordenes->map(function (AlistamientoVehiculo $orden) use (
            $totalItemsBase,
            $marcasPorId,
            $clasesPorId,
            $coloresPorId,
            $proveedoresPorId,
            $movimientosActivosPorPlaca,
            $patioAlistamientoDefault,
        ): array {
            $vehiculo = $orden->vehiculo;
            $validacion = $orden->validacionDocumento;
            $datosIngreso = is_array($validacion?->datos_ingreso) ? $validacion->datos_ingreso : [];

            $placa = $vehiculo?->id_vehiculo ?? $orden->placa_referencia ?? $validacion?->placa ?? 'SIN-PLACA';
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

            $rutaImagen = $vehiculo?->imagenPrincipal?->ruta_imagen;
            $imagenUrl = is_string($rutaImagen) && trim($rutaImagen) !== ''
                ? (str_starts_with($rutaImagen, 'http://') || str_starts_with($rutaImagen, 'https://')
                    ? $rutaImagen
                    : Storage::disk('public')->url($rutaImagen))
                : null;

            $marcaNombre = $vehiculo?->marca?->nombre
                ?? ($marcasPorId[$datosIngreso['id_marca'] ?? null] ?? null)
                ?? ($datosIngreso['marca_nombre'] ?? 'Sin marca');
            $colorNombre = $vehiculo?->color?->nombre
                ?? ($coloresPorId[$datosIngreso['id_color'] ?? null] ?? null)
                ?? ($datosIngreso['color_nombre'] ?? 'Sin color');
            $proveedorNombre = $vehiculo?->proveedor?->nombre
                ?? ($proveedoresPorId[$datosIngreso['id_proveedor'] ?? null] ?? null);
            $fechaInicio = $orden->fecha_inicio ?? $orden->created_at;

            $custodiaActual = [];
            if ($vehiculo !== null) {
                foreach (CustodiaDocumentoVehiculo::ITEMS as $claveItem => $etiquetaItem) {
                    /** @var CustodiaDocumentoVehiculo|null $ultimo */
                    $ultimo = $vehiculo->custodias->firstWhere('item', $claveItem);
                    $custodiaActual[] = [
                        'item' => $claveItem,
                        'etiqueta' => $etiquetaItem,
                        'id_custodia' => $ultimo?->id_custodia,
                        'estado' => $ultimo?->estado ?? 'sin_asignar',
                        'usuario_entrega' => $ultimo?->usuarioEntrega?->name,
                        'usuario_recepcion' => $ultimo?->usuarioRecepcion?->name,
                        'usuario_recepcion_id' => $ultimo?->usuario_recepcion_id,
                        'patio_destino' => $ultimo?->patioDestino?->nombre,
                        'patio_actual' => $ultimo?->patioActual?->nombre ?? $vehiculo->patio?->nombre ?? 'Sin asignar',
                        'solicitado_en' => $ultimo?->solicitado_en?->toIso8601String(),
                        'recibido_en' => $ultimo?->recibido_en?->toIso8601String(),
                        'observacion' => $ultimo?->observacion,
                    ];
                }
            }

            return [
                'id_alistamiento' => $orden->id_alistamiento,
                'id_vehiculo' => $vehiculo?->id_vehiculo,
                'placa' => $placa,
                'en_validacion_documental' => $vehiculo === null,
                'categoria_ingreso' => $vehiculo?->metodo_ingreso ?? $validacion?->categoria_ingreso ?? 'empresa',
                'marca' => $marcaNombre,
                'clase' => $claseNombre ?? 'Sin clase',
                'tipo_vehiculo' => $tipoVehiculoNombre ?? $claseNombre ?? 'Estándar',
                'requiere_palancas' => $requierePalancas,
                'modelo' => $vehiculo?->modelo ?? ($datosIngreso['modelo'] ?? 'Sin modelo'),
                'anio' => $vehiculo?->anio ?? ($datosIngreso['anio'] ?? null),
                'color' => $colorNombre,
                'patio' => $orden->patioDestino?->nombre ?? $vehiculo?->patio?->nombre ?? 'Por definir',
                'patio_destino_id' => $orden->patio_destino_id ?? $vehiculo?->id_patio,
                'proveedor_nombre' => $proveedorNombre,
                'lugar_retiro' => $orden->lugar_retiro ?? $vehiculo?->lugar_retiro ?? $validacion?->lugar_retiro,
                'conductor_nombre' => $orden->conductor?->name,
                'fecha_planificada_retiro' => $orden->fecha_planificada_retiro?->format('Y-m-d\TH:i'),
                'fecha_planificada_texto' => $orden->fecha_planificada_retiro?->format('d/m/Y H:i'),
                'fecha_recepcion_fisica' => $orden->fecha_recepcion_fisica?->format('d/m/Y H:i'),
                'imagen_url' => $imagenUrl,
                'estado_vehiculo' => $vehiculo?->estado?->nombre ?? 'En Validación Documental',
                'estado_conductor' => $orden->estado,
                'prioridad' => $orden->prioridad ?: 'media',
                'created_at_ts' => $orden->created_at?->getTimestamp() ?? 0,
                'observaciones' => $orden->observaciones ?? '',
                'checklist_sencillo' => $checklistSencillo,
                'checklist_documentacion' => $checklistDocumentacion,
                'checklist_completo' => [
                    'items' => $checklist,
                    'repuestos_requeridos' => (string) ($checklistCompletoGuardado['repuestos_requeridos'] ?? ''),
                ],
                'fotos_recepcion' => $fotosRecepcion,
                'alertas_compras_activas_count' => (int) ($orden->alertas_compras_activas_count ?? 0),
                'custodia_actual' => $custodiaActual,
                'ubicacion_destino_sugerida' => (function () use ($movimientosActivosPorPlaca, $placa, $orden, $patioAlistamientoDefault): array {
                    /** @var UbicacionMovimiento|null $movActivo */
                    $movActivo = $movimientosActivosPorPlaca->get($placa);
                    if ($movActivo !== null) {
                        return [
                            'movimiento_id' => $movActivo->id,
                            'tipo' => $movActivo->ubicacion_destino_tipo,
                            'id' => $movActivo->ubicacion_destino_id,
                            'nombre' => $movActivo->ubicacion_destino_nombre,
                        ];
                    }
                    if ($orden->patioDestino !== null) {
                        return [
                            'movimiento_id' => null,
                            'tipo' => 'patio',
                            'id' => (int) $orden->patioDestino->id_patio,
                            'nombre' => $orden->patioDestino->nombre,
                        ];
                    }

                    return [
                        'movimiento_id' => null,
                        'tipo' => 'patio',
                        'id' => $patioAlistamientoDefault !== null ? (int) $patioAlistamientoDefault->id_patio : null,
                        'nombre' => $patioAlistamientoDefault?->nombre ?? 'Alistamiento',
                    ];
                })(),
                'completados_count' => $completados,
                'total_items' => $totalItemsBase,
                'tiempo_asignado' => $fechaInicio?->diffForHumans(now(), true) ?? 'Recién asignado',
            ];
        })->values();

        $checklistCatalogo = [];
        foreach (AlistamientoVehiculo::CHECKLIST_BASE as $clave => $etiqueta) {
            $checklistCatalogo[] = [
                'clave' => $clave,
                'etiqueta' => $etiqueta,
            ];
        }

        $usuario->load('patio:id_patio,nombre');

        return [
            'ordenes' => $listado,
            'patios' => Patio::query()
                ->when(Schema::hasColumn('patios', 'activo'), static fn ($q) => $q->where('activo', true))
                ->orderBy('nombre')
                ->get(['id_patio', 'nombre', ...(Schema::hasColumn('patios', 'tipo') ? ['tipo'] : [])]),
            'usuariosAdministrativos' => User::query()
                ->with('patio:id_patio,nombre')
                ->whereHas('roles', static fn ($q) => $q->whereIn('name', [
                    'Administracion',
                    'Administración',
                    'Administrativo',
                    'Administrador',
                ]))
                ->orderBy('name')
                ->get(['id', 'name', 'id_patio']),
            'usuarioActual' => [
                'id' => $usuario->id,
                'name' => $usuario->name,
                'id_patio' => $usuario->id_patio,
                'patio_nombre' => $usuario->patio?->nombre,
                'es_admin' => $usuario->hasRole('Administrador'),
                'es_administrativo' => $usuario->hasAnyRole([
                    'Administracion',
                    'Administración',
                    'Administrativo',
                    'Administrador',
                ]),
            ],
            'checklistCatalogo' => $checklistCatalogo,
            'resumen' => [
                'total' => $listado->count(),
                'pendientes_retiro' => $listado->where('estado_conductor', 'pendiente_retiro')->count(),
                'en_traslado' => $listado->where('estado_conductor', 'en_traslado')->count(),
            ],
            'success' => session('success'),
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function planificarRetiro(User $usuario, AlistamientoVehiculo $alistamiento, array $validated): string
    {
        $this->verificarAccesoOrden(
            $usuario,
            $alistamiento,
            'No tienes permiso para gestionar este traslado asignado a otro conductor.',
        );

        $iniciarTraslado = filter_var($validated['iniciar_traslado'] ?? false, FILTER_VALIDATE_BOOLEAN);

        DB::transaction(function () use ($usuario, $alistamiento, $validated, $iniciarTraslado): void {
            $ordenBloqueada = AlistamientoVehiculo::query()
                ->whereKey($alistamiento->id_alistamiento)
                ->lockForUpdate()
                ->firstOrFail();

            $datos = [
                'conductor_user_id' => $ordenBloqueada->conductor_user_id ?? $usuario->id,
            ];

            if (! empty($validated['fecha_planificada_retiro'])) {
                $datos['fecha_planificada_retiro'] = $validated['fecha_planificada_retiro'];
            }

            if (array_key_exists('observaciones', $validated) && trim((string) $validated['observaciones']) !== '') {
                $datos['observaciones'] = trim((string) $validated['observaciones']);
            }

            if ($iniciarTraslado && $ordenBloqueada->estado === 'pendiente_retiro') {
                $datos['estado'] = 'en_traslado';
            }

            $ordenBloqueada->update($datos);
        });

        $placa = $alistamiento->id_vehiculo ?? $alistamiento->placa_referencia ?? "#{$alistamiento->id_alistamiento}";

        return $iniciarTraslado
            ? "Traslado iniciado para {$placa}."
            : "Fecha de retiro guardada para {$placa}.";
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function registrarRecepcionYEntrega(
        Request $request,
        AlistamientoVehiculo $alistamiento,
        array $validated,
    ): string {
        $usuario = $request->user();
        $this->verificarAccesoOrden(
            $usuario,
            $alistamiento,
            'No tienes permiso para registrar la recepción de esta unidad.',
        );

        $entregarAlistamiento = filter_var($validated['entregar_a_alistamiento'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $disk = config('filesystems.default', 'r2');
        $nuevasRutasFotos = $this->almacenarFotosSubidas($request, $alistamiento, $disk);
        $alertaGenerada = false;

        try {
            DB::transaction(function () use (
                $usuario,
                $alistamiento,
                $validated,
                $nuevasRutasFotos,
                $entregarAlistamiento,
                &$alertaGenerada,
            ): void {
                $ordenBloqueada = AlistamientoVehiculo::query()
                    ->with([
                        'vehiculo.tipoVehiculo:id_tipo_vehiculo,nombre',
                        'vehiculo.clase:id_clase,nombre',
                        'vehiculo.estado:id_estado,nombre',
                        'validacionDocumento',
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
                $docNormalizado = AlistamientoVehiculo::normalizarChecklistDocumentacion(
                    is_array($validated['checklist_documentacion'] ?? null)
                        ? $validated['checklist_documentacion']
                        : (is_array($ordenBloqueada->checklist_sencillo['documentacion'] ?? null)
                            ? $ordenBloqueada->checklist_sencillo['documentacion']
                            : []),
                );
                $sencilloNormalizado['documentacion'] = $docNormalizado;

                $itemsCompleto = $this->normalizarChecklist(
                    is_array($validated['checklist_completo']['items'] ?? null)
                        ? $validated['checklist_completo']['items']
                        : $ordenBloqueada->checklistNormalizado(),
                );
                $completoNormalizado = [
                    'items' => $itemsCompleto,
                    'repuestos_requeridos' => trim((string) ($validated['checklist_completo']['repuestos_requeridos'] ?? '')),
                ];

                $tipoChecklist = in_array(
                    $validated['tipo_checklist'] ?? null,
                    [AlistamientoVehiculo::TIPO_CHECKLIST_SIMPLIFICADO, AlistamientoVehiculo::TIPO_CHECKLIST_COMPLETO],
                    true,
                )
                    ? (string) $validated['tipo_checklist']
                    : AlistamientoVehiculo::determinarTipoChecklist(
                        $itemsCompleto,
                        $completoNormalizado['repuestos_requeridos'],
                    );

                $fotosExistentes = is_array($ordenBloqueada->fotos_recepcion)
                    ? array_values($ordenBloqueada->fotos_recepcion)
                    : [];
                $fotosFinales = array_values(array_merge($fotosExistentes, $nuevasRutasFotos));
                $observaciones = isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
                    ? trim((string) $validated['observaciones'])
                    : null;

                $ubicacionConfirmada = $entregarAlistamiento
                    ? $this->resolverUbicacionEntregaConfirmada($validated)
                    : null;

                $patioTransitorio = $entregarAlistamiento
                    ? ($ubicacionConfirmada['patio'] ?? Patio::firstOrCreate(['nombre' => 'Alistamiento']))
                    : null;
                $ahora = now();

                $ordenBloqueada->update([
                    'conductor_user_id' => $ordenBloqueada->conductor_user_id ?? $usuario->id,
                    'estado' => $entregarAlistamiento ? 'pendiente' : 'en_traslado',
                    'tipo_checklist' => $tipoChecklist,
                    'checklist_verificacion' => $itemsCompleto,
                    'checklist_sencillo' => $sencilloNormalizado,
                    'checklist_completo' => $completoNormalizado,
                    'fotos_recepcion' => $fotosFinales,
                    'observaciones' => $observaciones,
                    'retiro_confirmado_en' => $ordenBloqueada->retiro_confirmado_en ?? $ahora,
                    'fecha_recepcion_fisica' => $ordenBloqueada->fecha_recepcion_fisica ?? $ahora,
                    'entregado_alistamiento_en' => $entregarAlistamiento ? $ahora : $ordenBloqueada->entregado_alistamiento_en,
                ]);

                if ($entregarAlistamiento) {
                    $this->procesarEntregaVehiculoYCustodia(
                        $usuario,
                        $ordenBloqueada,
                        $docNormalizado,
                        $patioTransitorio,
                        $ahora,
                    );

                    if ($ubicacionConfirmada !== null && $ordenBloqueada->vehiculo !== null) {
                        $this->aplicarUbicacionConfirmadaYCompletarMovimiento(
                            $usuario,
                            $ordenBloqueada->vehiculo,
                            $ubicacionConfirmada,
                            $observaciones,
                            $ahora,
                        );
                    }

                    $this->sincronizarSolicitudBodega(
                        $usuario,
                        $ordenBloqueada,
                        $sencilloNormalizado,
                        $requierePalancas,
                        $observaciones,
                    );
                }

                $resumenCompras = $this->sincronizarAlertaCompras(
                    $usuario,
                    $ordenBloqueada,
                    $sencilloNormalizado,
                    $completoNormalizado,
                    $requierePalancas,
                    $observaciones,
                );
                $alertaGenerada = $resumenCompras['total'] > 0;

                if ($alertaGenerada) {
                    $placaAlerta = $ordenBloqueada->id_vehiculo ?? $ordenBloqueada->placa_referencia ?? "#{$ordenBloqueada->id_alistamiento}";
                    $totalReq = $resumenCompras['total'];
                    $listaItemsTexto = implode(', ', $resumenCompras['nombres']);
                    NotificacionService::enviarARol(
                        ['Compras', 'Administrador'],
                        [
                            'categoria' => 'compras_faltantes',
                            'prioridad' => 'alta',
                            'titulo' => "Placa {$placaAlerta}: {$totalReq} requerimiento(s) reportados por Conductor",
                            'mensaje' => "El conductor {$usuario->name} reportó {$totalReq} requerimiento(s) individual(es) para {$placaAlerta}: {$listaItemsTexto}.",
                            'url_accion' => '/compras',
                            'referencia_placa' => $placaAlerta,
                            'actor_nombre' => $usuario->name,
                        ],
                        $usuario->id,
                    );
                }

                if ($ordenBloqueada->id_vehiculo !== null) {
                    $this->registrarMovimientoKardex(
                        $usuario,
                        $ordenBloqueada->id_vehiculo,
                        $entregarAlistamiento,
                        $docNormalizado,
                        count($fotosFinales),
                        $alertaGenerada,
                    );
                }
            });
        } catch (Throwable $exception) {
            if ($nuevasRutasFotos !== []) {
                try {
                    Storage::disk($disk)->delete($nuevasRutasFotos);
                } catch (Throwable $cleanupException) {
                    Log::warning('No se pudieron eliminar fotos temporales del conductor tras fallo.', [
                        'id_alistamiento' => $alistamiento->id_alistamiento,
                        'error' => $cleanupException->getMessage(),
                    ]);
                }
            }

            throw $exception;
        }

        $placaTexto = $alistamiento->id_vehiculo ?? $alistamiento->placa_referencia ?? "#{$alistamiento->id_alistamiento}";
        $sufijoCompras = $alertaGenerada ? ' Se envió alerta automática al módulo de Compras.' : '';

        return $entregarAlistamiento
            ? "Entrega confirmada para {$placaTexto}. La unidad pasó a la bandeja de Alistamiento.{$sufijoCompras}"
            : "Avance de recepción guardado para {$placaTexto}.{$sufijoCompras}";
    }

    /**
     * Resuelve la ubicación física confirmada por el conductor al finalizar la entrega.
     *
     * @param  array<string, mixed>  $validated
     * @return array{tipo: string, id: ?int, nombre: string, patio: ?Patio}
     */
    private function resolverUbicacionEntregaConfirmada(array $validated): array
    {
        $tipoRaw = trim((string) ($validated['ubicacion_confirmada_tipo'] ?? ''));
        $idRaw = isset($validated['ubicacion_confirmada_id']) && is_numeric($validated['ubicacion_confirmada_id'])
            ? (int) $validated['ubicacion_confirmada_id']
            : null;
        $nombreRaw = trim((string) ($validated['ubicacion_confirmada_nombre'] ?? ''));

        if ($tipoRaw === UbicacionMovimiento::TIPO_PROVEEDOR_SERVICIO) {
            if ($nombreRaw === '') {
                throw ValidationException::withMessages([
                    'ubicacion_confirmada_nombre' => 'Debes indicar el nombre de la ubicación del proveedor de servicio.',
                ]);
            }

            return [
                'tipo' => UbicacionMovimiento::TIPO_PROVEEDOR_SERVICIO,
                'id' => null,
                'nombre' => $nombreRaw,
                'patio' => null,
            ];
        }

        if ($idRaw !== null) {
            $patio = Patio::query()->findOrFail($idRaw);
            $tipoReal = ($patio->tipo ?? Patio::TIPO_PATIO) === Patio::TIPO_BODEGA
                ? UbicacionMovimiento::TIPO_BODEGA
                : UbicacionMovimiento::TIPO_PATIO;

            return [
                'tipo' => $tipoReal,
                'id' => (int) $patio->id_patio,
                'nombre' => (string) $patio->nombre,
                'patio' => $patio,
            ];
        }

        $patioDefault = Patio::firstOrCreate(['nombre' => 'Alistamiento']);

        return [
            'tipo' => UbicacionMovimiento::TIPO_PATIO,
            'id' => (int) $patioDefault->id_patio,
            'nombre' => (string) $patioDefault->nombre,
            'patio' => $patioDefault,
        ];
    }

    /**
     * Actualiza la ubicación física real del vehículo, completa el movimiento activo en `ubicacion_movimientos`
     * (si existe) y deja trazabilidad en el Kardex (`movimientos_vehiculos`).
     *
     * @param  array{tipo: string, id: ?int, nombre: string, patio: ?Patio}  $ubicacionConfirmada
     */
    private function aplicarUbicacionConfirmadaYCompletarMovimiento(
        User $usuario,
        Vehiculo $vehiculo,
        array $ubicacionConfirmada,
        ?string $observaciones,
        Carbon $ahora,
    ): void {
        $datosVehiculo = [];
        if (Schema::hasColumn('vehiculos', 'ubicacion_actual_tipo')) {
            $datosVehiculo['ubicacion_actual_tipo'] = $ubicacionConfirmada['tipo'];
            $datosVehiculo['ubicacion_actual_nombre'] = $ubicacionConfirmada['nombre'];
        }
        if (
            in_array($ubicacionConfirmada['tipo'], [UbicacionMovimiento::TIPO_PATIO, UbicacionMovimiento::TIPO_BODEGA], true)
            && $ubicacionConfirmada['id'] !== null
        ) {
            $datosVehiculo['id_patio'] = $ubicacionConfirmada['id'];
        }

        if ($datosVehiculo !== []) {
            $vehiculo->update($datosVehiculo);
        }

        if (Schema::hasTable('ubicacion_movimientos')) {
            $movActivo = UbicacionMovimiento::query()
                ->where('vehiculo_id', $vehiculo->id_vehiculo)
                ->whereIn('estado', [
                    UbicacionMovimiento::ESTADO_AUTORIZADO_EN_TRASLADO,
                    UbicacionMovimiento::ESTADO_PENDIENTE_APROBACION,
                ])
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($movActivo !== null) {
                $movActivo->update([
                    'ubicacion_destino_tipo' => $ubicacionConfirmada['tipo'],
                    'ubicacion_destino_id' => $ubicacionConfirmada['id'],
                    'ubicacion_destino_nombre' => $ubicacionConfirmada['nombre'],
                    'responsable_traslado_id' => $movActivo->responsable_traslado_id ?? $usuario->id,
                    'estado' => UbicacionMovimiento::ESTADO_COMPLETADO,
                    'fecha_entrega' => $ahora,
                    'observaciones' => $observaciones ?: $movActivo->observaciones,
                ]);
            }
        }

        $tipoMovUbicacion = Tipo_movimiento::firstOrCreate(['nombre' => 'Entrega Física Confirmada por Conductor']);
        Movimientos_vehiculo::create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'id_tipo_movimiento' => $tipoMovUbicacion->id_tipo_movimiento,
            'id_usuario' => $usuario->id,
            'descripcion' => sprintf(
                'Conductor %s confirmó ubicación física de entrega: %s (%s).',
                $usuario->name,
                $ubicacionConfirmada['nombre'],
                $ubicacionConfirmada['tipo'],
            ),
            'fecha_movimiento' => $ahora,
        ]);
    }

    private function verificarAccesoOrden(User $usuario, AlistamientoVehiculo $alistamiento, string $mensaje): void
    {
        $esAdmin = $usuario->hasRole('Administrador');

        abort_unless(
            $esAdmin || $alistamiento->conductor_user_id === null || $alistamiento->conductor_user_id === $usuario->id,
            403,
            $mensaje,
        );
    }

    /**
     * @return list<string>
     */
    private function almacenarFotosSubidas(Request $request, AlistamientoVehiculo $alistamiento, string $disk): array
    {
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

        return $nuevasRutasFotos;
    }

    /**
     * @param  array{tiene_matricula: bool, tiene_rtv: bool, tiene_llaves: bool, cantidad_llaves_recibidas: int, observacion: string}  $docNormalizado
     */
    private function procesarEntregaVehiculoYCustodia(
        User $usuario,
        AlistamientoVehiculo $ordenBloqueada,
        array $docNormalizado,
        ?Patio $patioTransitorio,
        Carbon $ahora,
    ): void {
        $estadoAlistamiento = EstadoVehiculo::firstOrCreate(['nombre' => 'En Alistamiento']);

        if ($ordenBloqueada->vehiculo === null && $ordenBloqueada->validacionDocumento !== null) {
            $vehiculoCreado = $this->asegurarVehiculoDesdeValidacion(
                $ordenBloqueada->validacionDocumento,
                $ordenBloqueada,
                $estadoAlistamiento->id_estado,
                $patioTransitorio?->id_patio,
            );
            $ordenBloqueada->update([
                'id_vehiculo' => $vehiculoCreado->id_vehiculo,
                'placa_referencia' => $vehiculoCreado->id_vehiculo,
            ]);
            $ordenBloqueada->setRelation('vehiculo', $vehiculoCreado);
        } elseif ($ordenBloqueada->vehiculo !== null) {
            $vehiculoActual = $ordenBloqueada->vehiculo;
            $updatesVehiculo = [];

            if ($patioTransitorio !== null && $vehiculoActual->id_patio === null) {
                $updatesVehiculo['id_patio'] = $patioTransitorio->id_patio;
            }

            $estadoActual = $vehiculoActual->estado?->nombre;
            if (! in_array($estadoActual, ['Vendido', 'Pendiente entrega documentación física'], true)) {
                $updatesVehiculo['id_estado'] = $estadoAlistamiento->id_estado;
            }

            if ($updatesVehiculo !== []) {
                $vehiculoActual->update($updatesVehiculo);
            }
        }

        if ($ordenBloqueada->vehiculo === null) {
            return;
        }

        $vehiculoOficial = $ordenBloqueada->vehiculo;
        $patioCustodiaId = $vehiculoOficial->id_patio
            ?? $patioTransitorio?->id_patio
            ?? Patio::firstOrCreate(['nombre' => 'Alistamiento'])->id_patio;

        $itemsRecibidos = [];
        $etiquetasRecibidas = [];
        $etiquetasFaltantes = [];

        if ($docNormalizado['tiene_matricula']) {
            $itemsRecibidos[] = 'matricula';
            $etiquetasRecibidas[] = 'Matrícula';
        } else {
            $etiquetasFaltantes[] = 'Matrícula';
        }

        if ($docNormalizado['tiene_rtv']) {
            $itemsRecibidos[] = 'rtv';
            $etiquetasRecibidas[] = 'RTV';
        } else {
            $etiquetasFaltantes[] = 'RTV';
        }

        if ($docNormalizado['tiene_llaves']) {
            $itemsRecibidos[] = 'llaves';
            $cantLlaves = max(1, (int) $docNormalizado['cantidad_llaves_recibidas']);
            $etiquetasRecibidas[] = "Llaves ({$cantLlaves})";

            $updatesLlaves = [];
            if ((int) ($vehiculoOficial->cantidad_llaves_confirmadas ?? 0) < $cantLlaves) {
                $updatesLlaves['cantidad_llaves_confirmadas'] = $cantLlaves;
            }
            if (! empty($docNormalizado['estado_duplicado_llave'])) {
                $updatesLlaves['recibio_duplicado'] = (bool) ($docNormalizado['recibio_duplicado'] ?? false);
                $updatesLlaves['tiene_segunda_llave'] = (bool) ($docNormalizado['tiene_segunda_llave'] ?? false);
                $updatesLlaves['estado_duplicado_llave'] = (string) $docNormalizado['estado_duplicado_llave'];
            }
            if ($updatesLlaves !== []) {
                $vehiculoOficial->update($updatesLlaves);
            }
        } else {
            $etiquetasFaltantes[] = 'Llaves';
        }

        $notaNoEntregados = $etiquetasFaltantes !== []
            ? ' · No entregado por proveedor: '.implode(', ', $etiquetasFaltantes)
            : '';
        $notaConductorDoc = $docNormalizado['observacion'] !== ''
            ? ' · Obs.: '.$docNormalizado['observacion']
            : '';

        foreach ($itemsRecibidos as $itemCustodia) {
            $yaExiste = CustodiaDocumentoVehiculo::query()
                ->where('id_vehiculo', $vehiculoOficial->id_vehiculo)
                ->where('item', $itemCustodia)
                ->whereIn('estado', ['pendiente_recepcion', 'recibido'])
                ->exists();

            if (! $yaExiste) {
                CustodiaDocumentoVehiculo::create([
                    'id_vehiculo' => $vehiculoOficial->id_vehiculo,
                    'item' => $itemCustodia,
                    'estado' => 'pendiente_recepcion',
                    'usuario_entrega_id' => $usuario->id,
                    'usuario_recepcion_id' => null,
                    'patio_destino_id' => $patioCustodiaId,
                    'patio_actual_id' => $vehiculoOficial->id_patio ?? $patioCustodiaId,
                    'observacion' => sprintf(
                        'Recibido por Conductor %s (%s): %s%s%s.',
                        $usuario->name,
                        $ahora->format('d/m/Y H:i'),
                        implode(', ', $etiquetasRecibidas),
                        $notaNoEntregados,
                        $notaConductorDoc,
                    ),
                    'solicitado_en' => $ahora,
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $sencilloNormalizado
     * @param  array<string, mixed>  $completoNormalizado
     * @return array{total: int, nombres: list<string>}
     */
    private function sincronizarAlertaCompras(
        User $usuario,
        AlistamientoVehiculo $ordenBloqueada,
        array $sencilloNormalizado,
        array $completoNormalizado,
        bool $requierePalancas,
        ?string $observaciones,
    ): array {
        $itemsFaltantes = AlistamientoVehiculo::extraerItemsFaltantesParaCompras(
            $sencilloNormalizado,
            $completoNormalizado,
            $requierePalancas,
        );

        return SolicitudCompraAlistamiento::sincronizarDesdeRecepcion(
            $usuario,
            $ordenBloqueada,
            $itemsFaltantes,
            'Conductor - Recepción',
            $observaciones,
        );
    }

    /**
     * @param  array{tiene_matricula: bool, tiene_rtv: bool, tiene_llaves: bool, cantidad_llaves_recibidas: int, observacion: string}  $docNormalizado
     */
    private function registrarMovimientoKardex(
        User $usuario,
        string $idVehiculo,
        bool $entregarAlistamiento,
        array $docNormalizado,
        int $cantidadFotos,
        bool $alertaGenerada,
    ): void {
        $sinDocumentosFisicos = ! $docNormalizado['tiene_matricula']
            && ! $docNormalizado['tiene_rtv']
            && ! $docNormalizado['tiene_llaves'];
        $detalleDocsKardex = $entregarAlistamiento
            ? ($sinDocumentosFisicos
                ? ' Entregado sin matrícula física, sin RTV ni llaves físicas.'
                : sprintf(
                    ' Documentación/llaves recibidas por Conductor: %s.',
                    implode(', ', array_filter([
                        $docNormalizado['tiene_matricula'] ? 'Matrícula' : null,
                        $docNormalizado['tiene_rtv'] ? 'RTV' : null,
                        $docNormalizado['tiene_llaves'] ? 'Llaves ('.$docNormalizado['cantidad_llaves_recibidas'].')' : null,
                    ])),
                ))
            : '';

        $tipoMovimiento = Tipo_movimiento::firstOrCreate([
            'nombre' => $entregarAlistamiento
                ? 'Entrega de Conductor a Alistamiento'
                : 'Recepción Física por Conductor',
        ]);

        Movimientos_vehiculo::create([
            'id_vehiculo' => $idVehiculo,
            'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
            'id_usuario' => $usuario->id,
            'descripcion' => sprintf(
                '%s por Conductor %s (ID: %d) · %d foto(s) de evidencia.%s%s',
                $entregarAlistamiento ? 'Vehículo entregado a Alistamiento' : 'Recepción física registrada',
                $usuario->name,
                $usuario->id,
                $cantidadFotos,
                $detalleDocsKardex,
                $alertaGenerada ? ' Se generó alerta automática en Compras por faltantes/repuestos.' : '',
            ),
            'fecha_movimiento' => now(),
        ]);
    }

    private function asegurarVehiculoDesdeValidacion(
        ValidacionDocumento $validacion,
        AlistamientoVehiculo $orden,
        int $idEstadoAlistamiento,
        ?int $patioDestinoId,
    ): Vehiculo {
        $placa = strtoupper(trim((string) ($validacion->placa ?: $orden->placa_referencia)));
        $existente = Vehiculo::query()->find($placa);

        if ($existente !== null) {
            $updates = ['id_estado' => $idEstadoAlistamiento];
            if ($patioDestinoId !== null) {
                $updates['id_patio'] = $patioDestinoId;
            }
            $existente->update($updates);

            return $existente;
        }

        $datos = is_array($validacion->datos_ingreso) ? $validacion->datos_ingreso : [];
        $metodoIngreso = strtolower(trim((string) ($validacion->categoria_ingreso ?? 'empresa'))) ?: 'empresa';

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => $placa,
            'id_marca' => $datos['id_marca'] ?? Marca_vehiculo::firstOrCreate(['nombre' => 'POR DEFINIR'])->id_marca,
            'id_clase' => $datos['id_clase'] ?? Clase_Vehiculo::firstOrCreate(['nombre' => 'POR DEFINIR'])->id_clase,
            'id_pais' => $datos['id_pais'] ?? Pais::firstOrCreate(['nombre' => 'POR DEFINIR'])->id_pais,
            'id_color' => $datos['id_color'] ?? Color_vehiculo::firstOrCreate(['nombre' => 'POR DEFINIR'])->id_color,
            'id_tipo_combustible' => $datos['id_tipo_combustible'] ?? Tipo_combustible::firstOrCreate(['nombre' => 'POR DEFINIR'])->id_tipo_combustible,
            'id_transmision' => $datos['id_transmision'] ?? Transmision::firstOrCreate(['nombre' => 'POR DEFINIR'])->id_transmision,
            'id_patio' => $patioDestinoId,
            'id_estado' => $idEstadoAlistamiento,
            'id_proveedor' => $datos['id_proveedor'] ?? null,
            'id_tipo_contrato' => $validacion->id_tipo_contrato,
            'metodo_ingreso' => $metodoIngreso,
            'modelo' => (string) ($datos['modelo'] ?? 'POR DEFINIR'),
            'anio' => (int) ($datos['anio'] ?? date('Y')),
            'motor' => (string) ($datos['motor'] ?? "PEND-{$placa}"),
            'chasis' => (string) ($datos['chasis'] ?? "PEND-{$placa}"),
            'cilindraje' => (string) ($datos['cilindraje'] ?? 'POR DEFINIR'),
            'kilometraje' => isset($datos['kilometraje']) ? (int) $datos['kilometraje'] : 0,
            'costo_adquisicion' => isset($datos['costo_adquisicion']) ? (float) $datos['costo_adquisicion'] : 0,
            'precio_venta' => isset($datos['precio_venta']) ? (float) $datos['precio_venta'] : null,
            'fecha_caducidad_revision' => $datos['fecha_caducidad_revision'] ?? null,
            'lugar_retiro' => $orden->lugar_retiro ?? $validacion->lugar_retiro,
            'usuario_conductor_id' => $orden->conductor_user_id ?? $validacion->usuario_conductor_id,
            'cantidad_llaves_confirmadas' => (int) ($validacion->cantidad_llaves_confirmadas ?? 0),
            'llaves_en_posesion' => false,
            'cantidad_llaves_fisicas' => 0,
        ]);

        if ($validacion->id_tipo_contrato !== null) {
            Documentos_vehiculo::firstOrCreate(
                ['id_vehiculo' => $vehiculo->id_vehiculo],
                ['id_tipo_contrato' => $validacion->id_tipo_contrato],
            );
        }

        $imagenesGuardadas = is_array($datos['imagenes'] ?? null) ? $datos['imagenes'] : [];
        foreach ($imagenesGuardadas as $index => $rutaImagen) {
            if (is_string($rutaImagen) && trim($rutaImagen) !== '') {
                Imagen_vehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'ruta_imagen' => $rutaImagen,
                    'es_principal' => $index === 0,
                ]);
            }
        }

        return $vehiculo;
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

    /**
     * Genera o actualiza la solicitud pendiente de recepción de herramientas en Bodega
     * para los accesorios que el conductor reportó como presentes al entregar el vehículo.
     *
     * @param  array<string, mixed>  $sencillo
     */
    private function sincronizarSolicitudBodega(
        User $usuario,
        AlistamientoVehiculo $ordenBloqueada,
        array $sencillo,
        bool $requierePalancas,
        ?string $observaciones,
    ): void {
        if ($ordenBloqueada->id_vehiculo === null) {
            return;
        }

        $itemsPresentes = AlistamientoVehiculo::extraerItemsPresentesParaBodega(
            $sencillo,
            $requierePalancas,
        );

        if ($itemsPresentes === []) {
            return;
        }

        $solicitudExistente = BodegaSolicitudRecepcion::query()
            ->where('orden_alistamiento_id', $ordenBloqueada->id_alistamiento)
            ->first();

        if ($solicitudExistente !== null) {
            if ($solicitudExistente->estado === 'pendiente') {
                $solicitudExistente->update([
                    'items_reportados' => $itemsPresentes,
                    'observaciones_conductor' => $observaciones,
                ]);
            }

            return;
        }

        BodegaSolicitudRecepcion::query()->create([
            'id_vehiculo' => $ordenBloqueada->id_vehiculo,
            'orden_alistamiento_id' => $ordenBloqueada->id_alistamiento,
            'conductor_user_id' => $ordenBloqueada->conductor_user_id ?? $usuario->id,
            'estado' => 'pendiente',
            'items_reportados' => $itemsPresentes,
            'observaciones_conductor' => $observaciones,
        ]);

        $resumenHerramientas = implode(', ', array_column($itemsPresentes, 'nombre'));
        NotificacionService::enviarARol(
            ['Bodega', 'Administrador'],
            [
                'categoria' => 'bodega_recepcion',
                'prioridad' => 'media',
                'titulo' => "Solicitud de recibimiento en Bodega: {$ordenBloqueada->id_vehiculo}",
                'mensaje' => "El conductor {$usuario->name} entrega herramientas ({$resumenHerramientas}) para ingreso en Bodega.",
                'url_accion' => '/bodega',
                'referencia_placa' => $ordenBloqueada->id_vehiculo,
                'actor_nombre' => $usuario->name,
            ],
            $usuario->id,
        );
    }
}

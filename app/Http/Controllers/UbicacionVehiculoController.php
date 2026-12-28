<?php

namespace App\Http\Controllers;

use App\Models\Movimientos_vehiculo;
use App\Models\Patio;
use App\Models\Tipo_movimiento;
use App\Models\UbicacionMovimiento;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\NotificacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UbicacionVehiculoController extends Controller
{
    public function index(Request $request): Response|JsonResponse
    {
        $usuario = $request->user();
        $this->asegurarAccesoConsulta($usuario);

        $esGestor = $this->esGestorUbicaciones($usuario);
        $patiosACargoIds = $this->obtenerPatiosACargoIds($usuario);

        $estadoFiltro = trim((string) $request->query('estado', ''));
        $vehiculoFiltro = strtoupper(trim((string) $request->query('vehiculo_id', '')));

        $movimientosQuery = UbicacionMovimiento::query()
            ->with([
                'vehiculo.marca:id_marca,nombre',
                'vehiculo.estado:id_estado,nombre',
                'vehiculo.patio:id_patio,nombre,tipo',
                'solicitante:id,name',
                'autorizador:id,name',
                'responsableTraslado:id,name',
            ])
            ->orderByDesc('id');

        if (! $esGestor) {
            $movimientosQuery->where('responsable_traslado_id', $usuario->id);
        }

        if ($estadoFiltro !== '' && in_array($estadoFiltro, UbicacionMovimiento::ESTADOS, true)) {
            $movimientosQuery->where('estado', $estadoFiltro);
        }

        if ($vehiculoFiltro !== '') {
            $movimientosQuery->where('vehiculo_id', $vehiculoFiltro);
        }

        $movimientos = $movimientosQuery
            ->limit(150)
            ->get()
            ->map(fn (UbicacionMovimiento $mov): array => [
                'id' => $mov->id,
                'vehiculo_id' => $mov->vehiculo_id,
                'marca' => $mov->vehiculo?->marca?->nombre ?? 'Sin marca',
                'modelo' => $mov->vehiculo?->modelo ?? 'Sin modelo',
                'anio' => $mov->vehiculo?->anio,
                'estado_vehiculo' => $mov->vehiculo?->estado?->nombre ?? 'Sin estado',
                'ubicacion_origen_tipo' => $mov->ubicacion_origen_tipo,
                'ubicacion_origen_id' => $mov->ubicacion_origen_id,
                'ubicacion_origen_nombre' => $mov->ubicacion_origen_nombre,
                'ubicacion_destino_tipo' => $mov->ubicacion_destino_tipo,
                'ubicacion_destino_id' => $mov->ubicacion_destino_id,
                'ubicacion_destino_nombre' => $mov->ubicacion_destino_nombre,
                'solicitado_por' => $mov->solicitado_por,
                'solicitante_nombre' => $mov->solicitante?->name,
                'autorizado_por' => $mov->autorizado_por,
                'autorizador_nombre' => $mov->autorizador?->name,
                'rol_autorizador_requerido' => $mov->rol_autorizador_requerido,
                'responsable_traslado_id' => $mov->responsable_traslado_id,
                'responsable_traslado_nombre' => $mov->responsableTraslado?->name,
                'estado' => $mov->estado,
                'motivo' => $mov->motivo,
                'observaciones' => $mov->observaciones,
                'fecha_solicitud' => $mov->fecha_solicitud?->format('d/m/Y H:i'),
                'fecha_autorizacion' => $mov->fecha_autorizacion?->format('d/m/Y H:i'),
                'fecha_entrega' => $mov->fecha_entrega?->format('d/m/Y H:i'),
                'puede_autorizar' => $mov->estado === UbicacionMovimiento::ESTADO_PENDIENTE_APROBACION
                    && $this->puedeAutorizarMovimiento($usuario, $mov),
                'puede_completar' => $mov->estado === UbicacionMovimiento::ESTADO_AUTORIZADO_EN_TRASLADO
                    && $this->puedeCompletarMovimiento($usuario, $mov),
            ])
            ->values()
            ->all();

        $vehiculos = $esGestor
            ? Vehiculo::query()
                ->with(['marca:id_marca,nombre', 'patio:id_patio,nombre,tipo', 'estado:id_estado,nombre'])
                ->whereDoesntHave('estado', static fn ($q) => $q->whereIn('nombre', ['Inactivo', 'Entregado']))
                ->orderBy('id_vehiculo')
                ->get()
                ->map(static function (Vehiculo $v): array {
                    $patioTipo = $v->patio?->tipo === Patio::TIPO_BODEGA
                        ? UbicacionMovimiento::TIPO_BODEGA
                        : UbicacionMovimiento::TIPO_PATIO;

                    return [
                        'id_vehiculo' => $v->id_vehiculo,
                        'marca' => $v->marca?->nombre ?? 'Sin marca',
                        'modelo' => $v->modelo ?? 'Sin modelo',
                        'anio' => $v->anio,
                        'estado' => $v->estado?->nombre ?? 'Sin estado',
                        'id_patio' => $v->id_patio,
                        'ubicacion_actual_tipo' => $v->ubicacion_actual_tipo ?: $patioTipo,
                        'ubicacion_actual_nombre' => $v->ubicacion_actual_nombre ?: ($v->patio?->nombre ?? 'Sin ubicación'),
                    ];
                })
                ->values()
                ->all()
            : [];

        $patios = Patio::query()
            ->when(Schema::hasColumn('patios', 'activo'), static fn ($q) => $q->where('activo', true))
            ->orderBy('nombre')
            ->get(['id_patio', 'nombre', ...(Schema::hasColumn('patios', 'tipo') ? ['tipo'] : [])])
            ->map(static fn (Patio $p): array => [
                'id_patio' => (int) $p->id_patio,
                'nombre' => $p->nombre,
                'tipo' => $p->tipo ?? Patio::TIPO_PATIO,
            ])
            ->values()
            ->all();

        $responsablesTraslado = User::query()
            ->whereHas('roles', static fn ($q) => $q->whereIn('name', ['Vendedor', 'Conductor']))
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

        $payload = [
            'movimientos' => $movimientos,
            'vehiculos' => $vehiculos,
            'patios' => $patios,
            'responsablesTraslado' => $responsablesTraslado,
            'permisosUsuario' => [
                'es_gestor' => $esGestor,
                'es_admin' => $usuario->hasRole('Administrador'),
                'es_jefe_alistamiento' => $usuario->hasRole('Jefe de Alistamiento'),
                'es_jefe_patio' => (bool) $usuario->es_jefe_patio,
                'patios_a_cargo_ids' => $patiosACargoIds,
            ],
            'filtros' => [
                'estado' => $estadoFiltro,
                'vehiculo_id' => $vehiculoFiltro,
            ],
        ];

        if ($request->wantsJson()) {
            return response()->json($payload);
        }

        return Inertia::render('Ubicaciones/Index', $payload);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $usuario = $request->user();
        $this->asegurarAccesoGestion($usuario);

        $validated = $request->validate([
            'vehiculo_id' => ['required', 'string', 'exists:vehiculos,id_vehiculo'],
            'ubicacion_destino_tipo' => ['required', 'string', Rule::in(UbicacionMovimiento::TIPOS_UBICACION)],
            'ubicacion_destino_id' => ['nullable', 'integer', 'exists:patios,id_patio'],
            'ubicacion_destino_nombre' => ['nullable', 'string', 'max:180'],
            'proveedor_nombre' => ['nullable', 'string', 'max:120'],
            'tipo_servicio' => ['nullable', 'string', 'max:60'],
            'responsable_traslado_id' => ['required', 'integer', 'exists:users,id'],
            'motivo' => ['nullable', 'string', 'max:500'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ], [
            'vehiculo_id.required' => 'Selecciona el vehículo a trasladar.',
            'ubicacion_destino_tipo.required' => 'Selecciona el tipo de ubicación destino.',
            'responsable_traslado_id.required' => 'Debes asignar un responsable de traslado (Vendedor o Conductor).',
        ]);

        $responsable = User::query()->findOrFail((int) $validated['responsable_traslado_id']);
        if (! $responsable->hasAnyRole(['Vendedor', 'Conductor'])) {
            throw ValidationException::withMessages([
                'responsable_traslado_id' => 'El responsable de traslado asignado debe tener rol Vendedor o Conductor.',
            ]);
        }

        /** @var UbicacionMovimiento $movimiento */
        $movimiento = DB::transaction(function () use ($usuario, $validated, $responsable): UbicacionMovimiento {
            $vehiculo = Vehiculo::query()
                ->with(['patio:id_patio,nombre,tipo', 'estado:id_estado,nombre'])
                ->whereKey($validated['vehiculo_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $existeActivo = UbicacionMovimiento::query()
                ->where('vehiculo_id', $vehiculo->id_vehiculo)
                ->whereIn('estado', [
                    UbicacionMovimiento::ESTADO_PENDIENTE_APROBACION,
                    UbicacionMovimiento::ESTADO_AUTORIZADO_EN_TRASLADO,
                ])
                ->lockForUpdate()
                ->exists();

            if ($existeActivo) {
                throw ValidationException::withMessages([
                    'vehiculo_id' => "El vehículo {$vehiculo->id_vehiculo} ya tiene una solicitud de movimiento pendiente o en traslado.",
                ]);
            }

            [$origenTipo, $origenId, $origenNombre] = self::resolverUbicacionOrigen($vehiculo);
            [$destinoTipo, $destinoId, $destinoNombre] = $this->resolverUbicacionDestino($validated);

            if (
                $origenTipo === $destinoTipo
                && $origenId !== null
                && $destinoId !== null
                && $origenId === $destinoId
            ) {
                throw ValidationException::withMessages([
                    'ubicacion_destino_id' => 'La ubicación destino no puede ser la misma que la ubicación actual del vehículo.',
                ]);
            }

            $rolAutorizador = self::determinarRolAutorizador($vehiculo);

            return UbicacionMovimiento::query()->create([
                'vehiculo_id' => $vehiculo->id_vehiculo,
                'ubicacion_origen_tipo' => $origenTipo,
                'ubicacion_origen_id' => $origenId,
                'ubicacion_origen_nombre' => $origenNombre,
                'ubicacion_destino_tipo' => $destinoTipo,
                'ubicacion_destino_id' => $destinoId,
                'ubicacion_destino_nombre' => $destinoNombre,
                'solicitado_por' => $usuario->id,
                'rol_autorizador_requerido' => $rolAutorizador,
                'responsable_traslado_id' => $responsable->id,
                'estado' => UbicacionMovimiento::ESTADO_PENDIENTE_APROBACION,
                'motivo' => isset($validated['motivo']) && trim((string) $validated['motivo']) !== ''
                    ? trim((string) $validated['motivo'])
                    : null,
                'observaciones' => isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
                    ? trim((string) $validated['observaciones'])
                    : null,
                'fecha_solicitud' => now(),
            ]);
        });

        self::notificarAutorizadores($movimiento, $usuario);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => "Solicitud de movimiento creada para {$movimiento->vehiculo_id} ({$movimiento->ubicacion_origen_nombre} → {$movimiento->ubicacion_destino_nombre}).",
                'movimiento' => $movimiento->fresh(),
            ], 201);
        }

        return back()->with(
            'success',
            "Solicitud de movimiento creada para {$movimiento->vehiculo_id} ({$movimiento->ubicacion_origen_nombre} → {$movimiento->ubicacion_destino_nombre}).",
        );
    }

    public function autorizar(Request $request, UbicacionMovimiento $movimiento): RedirectResponse|JsonResponse
    {
        $usuario = $request->user();

        $validated = $request->validate([
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ]);

        $movimientoActualizado = DB::transaction(function () use ($usuario, $movimiento, $validated): UbicacionMovimiento {
            $movBloqueado = UbicacionMovimiento::query()
                ->whereKey($movimiento->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($movBloqueado->estado !== UbicacionMovimiento::ESTADO_PENDIENTE_APROBACION) {
                throw ValidationException::withMessages([
                    'estado' => 'Solo se pueden autorizar solicitudes en estado Pendiente de aprobación.',
                ]);
            }

            abort_unless(
                $this->puedeAutorizarMovimiento($usuario, $movBloqueado),
                403,
                'No tienes permisos para autorizar este movimiento según el rol autorizador o el patio origen asignado.',
            );

            $observaciones = isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
                ? trim((string) $validated['observaciones'])
                : $movBloqueado->observaciones;

            $movBloqueado->update([
                'estado' => UbicacionMovimiento::ESTADO_AUTORIZADO_EN_TRASLADO,
                'autorizado_por' => $usuario->id,
                'fecha_autorizacion' => now(),
                'observaciones' => $observaciones,
            ]);

            return $movBloqueado->fresh();
        });

        if ($movimientoActualizado->responsable_traslado_id !== null) {
            NotificacionService::enviarAUsuario(
                $movimientoActualizado->responsable_traslado_id,
                [
                    'categoria' => 'ubicacion_traslado',
                    'prioridad' => 'alta',
                    'titulo' => "Traslado autorizado: {$movimientoActualizado->vehiculo_id}",
                    'mensaje' => "{$usuario->name} autorizó el traslado de {$movimientoActualizado->vehiculo_id} ({$movimientoActualizado->ubicacion_origen_nombre} → {$movimientoActualizado->ubicacion_destino_nombre}). Confirma la entrega al llegar.",
                    'url_accion' => '/ubicaciones',
                    'referencia_placa' => $movimientoActualizado->vehiculo_id,
                    'actor_nombre' => $usuario->name,
                ],
            );
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => "Movimiento #{$movimientoActualizado->id} autorizado y en traslado.",
                'movimiento' => $movimientoActualizado,
            ]);
        }

        return back()->with('success', "Movimiento de {$movimientoActualizado->vehiculo_id} autorizado. Unidad en traslado.");
    }

    public function rechazar(Request $request, UbicacionMovimiento $movimiento): RedirectResponse|JsonResponse
    {
        $usuario = $request->user();

        $validated = $request->validate([
            'observaciones' => ['required', 'string', 'max:1000'],
        ], [
            'observaciones.required' => 'Debes indicar el motivo del rechazo.',
        ]);

        $movimientoActualizado = DB::transaction(function () use ($usuario, $movimiento, $validated): UbicacionMovimiento {
            $movBloqueado = UbicacionMovimiento::query()
                ->whereKey($movimiento->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($movBloqueado->estado !== UbicacionMovimiento::ESTADO_PENDIENTE_APROBACION) {
                throw ValidationException::withMessages([
                    'estado' => 'Solo se pueden rechazar solicitudes en estado Pendiente de aprobación.',
                ]);
            }

            abort_unless(
                $this->puedeAutorizarMovimiento($usuario, $movBloqueado),
                403,
                'No tienes permisos para rechazar este movimiento según el rol autorizador o el patio origen asignado.',
            );

            $movBloqueado->update([
                'estado' => UbicacionMovimiento::ESTADO_RECHAZADO,
                'autorizado_por' => $usuario->id,
                'fecha_autorizacion' => now(),
                'observaciones' => trim((string) $validated['observaciones']),
            ]);

            return $movBloqueado->fresh();
        });

        if ($request->wantsJson()) {
            return response()->json([
                'message' => "Movimiento #{$movimientoActualizado->id} rechazado.",
                'movimiento' => $movimientoActualizado,
            ]);
        }

        return back()->with('success', "Solicitud de movimiento para {$movimientoActualizado->vehiculo_id} rechazada.");
    }

    public function completar(Request $request, UbicacionMovimiento $movimiento): RedirectResponse|JsonResponse
    {
        $usuario = $request->user();

        $validated = $request->validate([
            'ubicacion_confirmada_tipo' => ['nullable', 'string', Rule::in(UbicacionMovimiento::TIPOS_UBICACION)],
            'ubicacion_confirmada_id' => ['nullable', 'integer', 'exists:patios,id_patio'],
            'ubicacion_confirmada_nombre' => ['nullable', 'string', 'max:180'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ]);

        $movimientoActualizado = DB::transaction(function () use ($usuario, $movimiento, $validated): UbicacionMovimiento {
            $movBloqueado = UbicacionMovimiento::query()
                ->with(['autorizador:id,name', 'responsableTraslado:id,name'])
                ->whereKey($movimiento->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($movBloqueado->estado !== UbicacionMovimiento::ESTADO_AUTORIZADO_EN_TRASLADO) {
                throw ValidationException::withMessages([
                    'estado' => 'Solo se puede confirmar entrega en destino de movimientos Autorizados en traslado.',
                ]);
            }

            abort_unless(
                $this->puedeCompletarMovimiento($usuario, $movBloqueado),
                403,
                'Solo el responsable de traslado asignado, el autorizador o el Administrador puede confirmar la entrega en destino.',
            );

            $vehiculo = Vehiculo::query()
                ->whereKey($movBloqueado->vehiculo_id)
                ->lockForUpdate()
                ->firstOrFail();

            $destinoTipoFinal = $movBloqueado->ubicacion_destino_tipo;
            $destinoIdFinal = $movBloqueado->ubicacion_destino_id;
            $destinoNombreFinal = $movBloqueado->ubicacion_destino_nombre;

            if (! empty($validated['ubicacion_confirmada_id'])) {
                $patioConfirmado = Patio::query()->findOrFail((int) $validated['ubicacion_confirmada_id']);
                $destinoTipoFinal = ($patioConfirmado->tipo ?? Patio::TIPO_PATIO) === Patio::TIPO_BODEGA
                    ? UbicacionMovimiento::TIPO_BODEGA
                    : UbicacionMovimiento::TIPO_PATIO;
                $destinoIdFinal = (int) $patioConfirmado->id_patio;
                $destinoNombreFinal = (string) $patioConfirmado->nombre;
            } elseif (($validated['ubicacion_confirmada_tipo'] ?? null) === UbicacionMovimiento::TIPO_PROVEEDOR_SERVICIO && ! empty($validated['ubicacion_confirmada_nombre'])) {
                $destinoTipoFinal = UbicacionMovimiento::TIPO_PROVEEDOR_SERVICIO;
                $destinoIdFinal = null;
                $destinoNombreFinal = trim((string) $validated['ubicacion_confirmada_nombre']);
            }

            $observaciones = isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
                ? trim((string) $validated['observaciones'])
                : $movBloqueado->observaciones;

            $movBloqueado->update([
                'ubicacion_destino_tipo' => $destinoTipoFinal,
                'ubicacion_destino_id' => $destinoIdFinal,
                'ubicacion_destino_nombre' => $destinoNombreFinal,
                'estado' => UbicacionMovimiento::ESTADO_COMPLETADO,
                'fecha_entrega' => now(),
                'observaciones' => $observaciones,
            ]);

            $datosVehiculo = [
                'ubicacion_actual_tipo' => $destinoTipoFinal,
                'ubicacion_actual_nombre' => $destinoNombreFinal,
            ];

            if (
                in_array($destinoTipoFinal, [UbicacionMovimiento::TIPO_PATIO, UbicacionMovimiento::TIPO_BODEGA], true)
                && $destinoIdFinal !== null
            ) {
                $datosVehiculo['id_patio'] = $destinoIdFinal;
            }

            $vehiculo->update($datosVehiculo);

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Movimiento de Ubicación Física']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => sprintf(
                    'Traslado completado: %s → %s. Responsable: %s · Autorizó: %s · Confirmó entrega: %s.%s',
                    $movBloqueado->ubicacion_origen_nombre,
                    $destinoNombreFinal,
                    $movBloqueado->responsableTraslado?->name ?? 'Sin asignar',
                    $movBloqueado->autorizador?->name ?? 'Sistema',
                    $usuario->name,
                    $observaciones ? " Obs.: {$observaciones}" : '',
                ),
                'fecha_movimiento' => now(),
            ]);

            return $movBloqueado->fresh();
        });

        if ($request->wantsJson()) {
            return response()->json([
                'message' => "Entrega confirmada para {$movimientoActualizado->vehiculo_id} en {$movimientoActualizado->ubicacion_destino_nombre}.",
                'movimiento' => $movimientoActualizado,
            ]);
        }

        return back()->with(
            'success',
            "Entrega confirmada para {$movimientoActualizado->vehiculo_id} en {$movimientoActualizado->ubicacion_destino_nombre}.",
        );
    }

    /**
     * Genera automáticamente una solicitud de traslado hacia la ubicación dinámica de un proveedor de servicio
     * cuando desde Alistamiento se envía un vehículo a un taller/servicio externo (ej. "ProveedorX - Pintura").
     */
    public static function registrarSolicitudDesdeServicioProveedor(
        User $solicitante,
        Vehiculo $vehiculo,
        string $proveedorNombre,
        string $tipoServicioEtiqueta,
        ?int $responsableTrasladoId = null,
        ?string $motivo = null,
    ): ?UbicacionMovimiento {
        if (! Schema::hasTable('ubicacion_movimientos')) {
            return null;
        }

        $proveedorLimpio = trim($proveedorNombre);
        $servicioLimpio = trim($tipoServicioEtiqueta);
        if ($proveedorLimpio === '' || $servicioLimpio === '') {
            return null;
        }

        $destinoDinamico = "{$proveedorLimpio} - {$servicioLimpio}";

        $yaExiste = UbicacionMovimiento::query()
            ->where('vehiculo_id', $vehiculo->id_vehiculo)
            ->where('ubicacion_destino_tipo', UbicacionMovimiento::TIPO_PROVEEDOR_SERVICIO)
            ->where('ubicacion_destino_nombre', $destinoDinamico)
            ->whereIn('estado', [
                UbicacionMovimiento::ESTADO_PENDIENTE_APROBACION,
                UbicacionMovimiento::ESTADO_AUTORIZADO_EN_TRASLADO,
            ])
            ->first();

        if ($yaExiste !== null) {
            return $yaExiste;
        }

        $vehiculo->loadMissing(['patio:id_patio,nombre,tipo', 'estado:id_estado,nombre']);
        [$origenTipo, $origenId, $origenNombre] = self::resolverUbicacionOrigen($vehiculo);
        $rolAutorizador = self::determinarRolAutorizador($vehiculo);

        $responsableValidoId = null;
        if ($responsableTrasladoId !== null) {
            $resp = User::query()->find($responsableTrasladoId);
            if ($resp !== null && $resp->hasAnyRole(['Vendedor', 'Conductor'])) {
                $responsableValidoId = $resp->id;
            }
        }

        $movimiento = UbicacionMovimiento::query()->create([
            'vehiculo_id' => $vehiculo->id_vehiculo,
            'ubicacion_origen_tipo' => $origenTipo,
            'ubicacion_origen_id' => $origenId,
            'ubicacion_origen_nombre' => $origenNombre,
            'ubicacion_destino_tipo' => UbicacionMovimiento::TIPO_PROVEEDOR_SERVICIO,
            'ubicacion_destino_id' => null,
            'ubicacion_destino_nombre' => $destinoDinamico,
            'solicitado_por' => $solicitante->id,
            'rol_autorizador_requerido' => $rolAutorizador,
            'responsable_traslado_id' => $responsableValidoId,
            'estado' => UbicacionMovimiento::ESTADO_PENDIENTE_APROBACION,
            'motivo' => $motivo ?: "Envío a servicio de {$servicioLimpio} con {$proveedorLimpio} desde Alistamiento.",
            'fecha_solicitud' => now(),
        ]);

        self::notificarAutorizadores($movimiento, $solicitante);

        return $movimiento;
    }

    /**
     * Genera una solicitud de movimiento físico de retorno desde el proveedor hacia un patio/bodega/Alistamiento.
     */
    public static function registrarSolicitudRetornoDesdeProveedor(
        User $solicitante,
        Vehiculo $vehiculo,
        Patio $patioDestino,
        int $responsableTrasladoId,
        ?string $motivo = null,
    ): ?UbicacionMovimiento {
        if (! Schema::hasTable('ubicacion_movimientos')) {
            return null;
        }

        $responsable = User::query()->find($responsableTrasladoId);
        if ($responsable === null || ! $responsable->hasAnyRole(['Vendedor', 'Conductor'])) {
            throw ValidationException::withMessages([
                'responsable_traslado_id' => 'El responsable del traslado de retorno debe tener rol Vendedor o Conductor.',
            ]);
        }

        $vehiculo->loadMissing(['patio:id_patio,nombre,tipo', 'estado:id_estado,nombre']);
        [$origenTipo, $origenId, $origenNombre] = self::resolverUbicacionOrigen($vehiculo);

        $destinoTipo = ($patioDestino->tipo ?? Patio::TIPO_PATIO) === Patio::TIPO_BODEGA
            ? UbicacionMovimiento::TIPO_BODEGA
            : UbicacionMovimiento::TIPO_PATIO;

        $movimiento = UbicacionMovimiento::query()->create([
            'vehiculo_id' => $vehiculo->id_vehiculo,
            'ubicacion_origen_tipo' => $origenTipo,
            'ubicacion_origen_id' => $origenId,
            'ubicacion_origen_nombre' => $origenNombre,
            'ubicacion_destino_tipo' => $destinoTipo,
            'ubicacion_destino_id' => (int) $patioDestino->id_patio,
            'ubicacion_destino_nombre' => (string) $patioDestino->nombre,
            'solicitado_por' => $solicitante->id,
            'rol_autorizador_requerido' => self::determinarRolAutorizador($vehiculo),
            'responsable_traslado_id' => $responsable->id,
            'estado' => UbicacionMovimiento::ESTADO_PENDIENTE_APROBACION,
            'motivo' => $motivo ?: "Retorno a {$patioDestino->nombre} al finalizar servicio de Alistamiento.",
            'fecha_solicitud' => now(),
        ]);

        self::notificarAutorizadores($movimiento, $solicitante);

        return $movimiento;
    }

    private function asegurarAccesoConsulta(User $usuario): void
    {
        $permitido = $this->esGestorUbicaciones($usuario)
            || $usuario->hasAnyRole(['Conductor', 'Vendedor']);

        abort_unless(
            $permitido,
            403,
            'No tienes acceso al módulo de Gestión de Ubicación Física y Movimientos.',
        );
    }

    private function asegurarAccesoGestion(User $usuario): void
    {
        abort_unless(
            $this->esGestorUbicaciones($usuario),
            403,
            'Solo Administrador, Jefe de Alistamiento o un Vendedor con flag Jefe de Patio puede crear solicitudes de movimiento.',
        );
    }

    private function esGestorUbicaciones(User $usuario): bool
    {
        return $usuario->hasAnyRole(['Administrador', 'Jefe de Alistamiento'])
            || (bool) ($usuario->es_jefe_patio ?? false);
    }

    private function puedeAutorizarMovimiento(User $usuario, UbicacionMovimiento $movimiento): bool
    {
        if ($usuario->hasRole('Administrador')) {
            return true;
        }

        if ($movimiento->rol_autorizador_requerido === UbicacionMovimiento::ROL_JEFE_ALISTAMIENTO) {
            return $usuario->hasRole('Jefe de Alistamiento');
        }

        if ($movimiento->rol_autorizador_requerido === UbicacionMovimiento::ROL_JEFE_PATIO) {
            if (! $usuario->es_jefe_patio) {
                return false;
            }

            if ($movimiento->ubicacion_origen_id !== null) {
                return $usuario->esJefeDePatio((int) $movimiento->ubicacion_origen_id);
            }

            return true;
        }

        return false;
    }

    private function puedeCompletarMovimiento(User $usuario, UbicacionMovimiento $movimiento): bool
    {
        if ($usuario->hasRole('Administrador')) {
            return true;
        }

        if ($movimiento->responsable_traslado_id !== null && (int) $movimiento->responsable_traslado_id === (int) $usuario->id) {
            return true;
        }

        return $this->puedeAutorizarMovimiento($usuario, $movimiento);
    }

    /**
     * @return list<int>
     */
    private function obtenerPatiosACargoIds(User $usuario): array
    {
        if (! Schema::hasTable('user_patios')) {
            return [];
        }

        return $usuario->patiosACargo()
            ->pluck('patios.id_patio')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @return array{0: string, 1: ?int, 2: string}
     */
    private static function resolverUbicacionOrigen(Vehiculo $vehiculo): array
    {
        if (
            is_string($vehiculo->ubicacion_actual_tipo)
            && trim($vehiculo->ubicacion_actual_tipo) !== ''
            && is_string($vehiculo->ubicacion_actual_nombre)
            && trim($vehiculo->ubicacion_actual_nombre) !== ''
        ) {
            $origenId = in_array($vehiculo->ubicacion_actual_tipo, [UbicacionMovimiento::TIPO_PATIO, UbicacionMovimiento::TIPO_BODEGA], true)
                ? ($vehiculo->id_patio !== null ? (int) $vehiculo->id_patio : null)
                : null;

            return [
                (string) $vehiculo->ubicacion_actual_tipo,
                $origenId,
                (string) $vehiculo->ubicacion_actual_nombre,
            ];
        }

        $patio = $vehiculo->patio;
        if ($patio !== null) {
            $tipoOrigen = ($patio->tipo ?? Patio::TIPO_PATIO) === Patio::TIPO_BODEGA
                ? UbicacionMovimiento::TIPO_BODEGA
                : UbicacionMovimiento::TIPO_PATIO;

            return [
                $tipoOrigen,
                (int) $patio->id_patio,
                (string) $patio->nombre,
            ];
        }

        return [
            UbicacionMovimiento::TIPO_PATIO,
            null,
            'Sin ubicación registrada',
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{0: string, 1: ?int, 2: string}
     */
    private function resolverUbicacionDestino(array $validated): array
    {
        $tipo = (string) $validated['ubicacion_destino_tipo'];

        if (in_array($tipo, [UbicacionMovimiento::TIPO_PATIO, UbicacionMovimiento::TIPO_BODEGA], true)) {
            if (empty($validated['ubicacion_destino_id'])) {
                throw ValidationException::withMessages([
                    'ubicacion_destino_id' => 'Debes seleccionar el patio o bodega de destino.',
                ]);
            }

            $patioDestino = Patio::query()->findOrFail((int) $validated['ubicacion_destino_id']);
            $tipoReal = ($patioDestino->tipo ?? Patio::TIPO_PATIO) === Patio::TIPO_BODEGA
                ? UbicacionMovimiento::TIPO_BODEGA
                : UbicacionMovimiento::TIPO_PATIO;

            return [
                $tipoReal,
                (int) $patioDestino->id_patio,
                (string) $patioDestino->nombre,
            ];
        }

        $proveedorNombre = trim((string) ($validated['proveedor_nombre'] ?? ''));
        $tipoServicio = trim((string) ($validated['tipo_servicio'] ?? ''));
        $nombreExplicito = trim((string) ($validated['ubicacion_destino_nombre'] ?? ''));

        $nombreFinal = ($proveedorNombre !== '' && $tipoServicio !== '')
            ? "{$proveedorNombre} - {$tipoServicio}"
            : $nombreExplicito;

        if ($nombreFinal === '') {
            throw ValidationException::withMessages([
                'ubicacion_destino_nombre' => 'Debes indicar el nombre de la ubicación de proveedor (ej. "ProveedorX - Pintura").',
            ]);
        }

        return [
            UbicacionMovimiento::TIPO_PROVEEDOR_SERVICIO,
            null,
            $nombreFinal,
        ];
    }

    private static function determinarRolAutorizador(Vehiculo $vehiculo): string
    {
        $estadoNombre = trim((string) ($vehiculo->estado?->nombre ?? ''));

        if ($estadoNombre === 'Disponible') {
            return UbicacionMovimiento::ROL_JEFE_PATIO;
        }

        return UbicacionMovimiento::ROL_JEFE_ALISTAMIENTO;
    }

    private static function notificarAutorizadores(UbicacionMovimiento $movimiento, User $actor): void
    {
        $payload = [
            'categoria' => 'ubicacion_aprobacion',
            'prioridad' => 'alta',
            'titulo' => "Aprobación de traslado requerida: {$movimiento->vehiculo_id}",
            'mensaje' => "{$actor->name} solicitó mover {$movimiento->vehiculo_id} ({$movimiento->ubicacion_origen_nombre} → {$movimiento->ubicacion_destino_nombre}).",
            'url_accion' => '/ubicaciones',
            'referencia_placa' => $movimiento->vehiculo_id,
            'actor_nombre' => $actor->name,
        ];

        if ($movimiento->rol_autorizador_requerido === UbicacionMovimiento::ROL_JEFE_ALISTAMIENTO) {
            NotificacionService::enviarARol(['Jefe de Alistamiento', 'Administrador'], $payload, $actor->id);

            return;
        }

        if ($movimiento->ubicacion_origen_id !== null && Schema::hasTable('user_patios')) {
            $jefesOrigen = User::query()
                ->where('es_jefe_patio', true)
                ->whereHas('patiosACargo', static fn ($q) => $q->where('patios.id_patio', $movimiento->ubicacion_origen_id))
                ->where('id', '!=', $actor->id)
                ->get();

            foreach ($jefesOrigen as $jefe) {
                NotificacionService::enviarAUsuario($jefe, $payload);
            }
        }

        NotificacionService::enviarARol('Administrador', $payload, $actor->id);
    }
}

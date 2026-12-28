<?php

namespace App\Http\Controllers;

use App\Models\AlistamientoInternoActividad;
use App\Models\AlistamientoInternoOrden;
use App\Models\AlistamientoVehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Tipo_movimiento;
use App\Models\Vehiculo;
use App\Services\NotificacionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AlistamientoExternoController extends Controller
{
    public function index(Request $request): Response
    {
        AlistamientoInternoActividad::asegurarCatalogoPorDefecto();

        $fechaSeleccionada = $this->normalizarFecha($request->query('fecha'));

        $catalogoExterno = AlistamientoInternoActividad::query()
            ->where('modulo', AlistamientoInternoActividad::MODULO_EXTERNO)
            ->where('activo', true)
            ->orderBy('id')
            ->get();

        $estadoCola = $this->construirColaExterna($fechaSeleccionada, $catalogoExterno);

        $ordenesDia = AlistamientoInternoOrden::query()
            ->where('modulo', AlistamientoInternoOrden::MODULO_EXTERNO)
            ->whereDate('fecha_planificada', $fechaSeleccionada)
            ->get();

        $minutosPlanificadosHoy = (int) $ordenesDia->sum('minutos_estimados');
        $minutosEnProcesoHoy = (int) $ordenesDia
            ->where('estado', AlistamientoInternoOrden::ESTADO_EN_PROCESO)
            ->sum('minutos_estimados');
        $minutosCompletadosHoy = (int) $ordenesDia
            ->where('estado', AlistamientoInternoOrden::ESTADO_COMPLETADO)
            ->sum('minutos_estimados');

        $completadosRecientes = AlistamientoInternoOrden::query()
            ->with([
                'vehiculo.marca:id_marca,nombre',
                'vehiculo.color:id_color,nombre',
                'vehiculo.patio:id_patio,nombre',
                'responsable:id,name',
            ])
            ->where('modulo', AlistamientoInternoOrden::MODULO_EXTERNO)
            ->where('estado', AlistamientoInternoOrden::ESTADO_COMPLETADO)
            ->orderByDesc('completado_at')
            ->limit(20)
            ->get()
            ->map(static fn (AlistamientoInternoOrden $ord): array => [
                'id' => $ord->id,
                'id_vehiculo' => $ord->id_vehiculo,
                'marca' => $ord->vehiculo?->marca?->nombre ?? 'Sin marca',
                'modelo' => $ord->vehiculo?->modelo ?? 'Sin modelo',
                'anio' => $ord->vehiculo?->anio,
                'color' => $ord->vehiculo?->color?->nombre ?? 'Sin color',
                'patio' => $ord->vehiculo?->patio?->nombre ?? 'Sin patio',
                'minutos_estimados' => (int) $ord->minutos_estimados,
                'fecha_planificada' => $ord->fecha_planificada?->format('Y-m-d'),
                'completado_at' => $ord->completado_at?->format('d/m/Y H:i'),
                'responsable_nombre' => $ord->responsable?->name,
                'requiere_lijado' => (bool) $ord->requiere_lijado,
                'requiere_pintura' => (bool) $ord->requiere_pintura,
                'piezas_pintura' => is_array($ord->piezas_pintura) ? $ord->piezas_pintura : [],
                'detalle_orden_trabajo' => $ord->detalle_orden_trabajo,
                'observaciones' => $ord->observaciones ?? '',
            ])
            ->values()
            ->all();

        return Inertia::render('AlistamientoExterno/Index', [
            'fechaSeleccionada' => $fechaSeleccionada,
            'capacidadDiaria' => [
                'maximo_minutos' => AlistamientoInternoOrden::CAPACIDAD_DIARIA_MINUTOS,
                'minutos_planificados_hoy' => $minutosPlanificadosHoy,
                'minutos_en_proceso_hoy' => $minutosEnProcesoHoy,
                'minutos_completados_hoy' => $minutosCompletadosHoy,
                'minutos_disponibles_hoy' => max(0, AlistamientoInternoOrden::CAPACIDAD_DIARIA_MINUTOS - $minutosPlanificadosHoy),
                'excede_capacidad' => $minutosPlanificadosHoy > AlistamientoInternoOrden::CAPACIDAD_DIARIA_MINUTOS,
                'ordenes_dia_count' => $ordenesDia->count(),
            ],
            'cola' => $estadoCola['cola'],
            'resumenCola' => $estadoCola['resumen'],
            'completadosRecientes' => $completadosRecientes,
            'catalogoActividades' => $catalogoExterno->map(static fn (AlistamientoInternoActividad $act): array => [
                'id' => $act->id,
                'nombre' => $act->nombre,
                'descripcion' => $act->descripcion ?? '',
                'minutos_estandar' => (int) $act->minutos_estandar,
                'es_opcional' => (bool) $act->es_opcional,
            ])->values()->all(),
        ]);
    }

    public function planificar(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        AlistamientoInternoActividad::asegurarCatalogoPorDefecto();

        $validated = $request->validate([
            'fecha_planificada' => ['required', 'date'],
            'actividades_ids' => ['nullable', 'array'],
            'actividades_ids.*' => ['integer', 'exists:alistamiento_interno_actividades,id'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ], [
            'fecha_planificada.required' => 'Selecciona la fecha planificada para asignar la carga diaria.',
            'fecha_planificada.date' => 'La fecha planificada no tiene un formato válido.',
        ]);

        DB::transaction(function () use ($request, $vehiculo, $validated): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->with(['clase:id_clase,nombre', 'tipoVehiculo:id_tipo_vehiculo,nombre'])
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $ordenExistente = AlistamientoInternoOrden::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->where('modulo', AlistamientoInternoOrden::MODULO_EXTERNO)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($ordenExistente !== null && $ordenExistente->estado === AlistamientoInternoOrden::ESTADO_COMPLETADO) {
                throw ValidationException::withMessages([
                    'vehiculo' => "La orden externa de {$vehiculoBloqueado->id_vehiculo} ya fue completada.",
                ]);
            }

            $catalogoExterno = AlistamientoInternoActividad::query()
                ->where('modulo', AlistamientoInternoActividad::MODULO_EXTERNO)
                ->where('activo', true)
                ->orderBy('id')
                ->get();

            $alistamiento = $this->obtenerUltimoAlistamiento($vehiculoBloqueado->id_vehiculo);
            $requiereLijadoEtapa1 = $this->extraerRequiereLijadoDeAlistamiento($alistamiento);
            $tipoPulidoEtapa4 = $this->extraerTipoPulidoDeAlistamiento($alistamiento);
            $esCamioneta = AlistamientoInternoActividad::esCamioneta(
                $vehiculoBloqueado->clase?->nombre,
                $vehiculoBloqueado->tipoVehiculo?->nombre,
            );
            $detalle = $this->construirDetalleExterno(
                $catalogoExterno,
                array_key_exists('actividades_ids', $validated) && is_array($validated['actividades_ids'])
                    ? array_map('intval', $validated['actividades_ids'])
                    : null,
                $ordenExistente,
                $requiereLijadoEtapa1,
                $tipoPulidoEtapa4,
                $esCamioneta,
            );

            $datos = [
                'fecha_planificada' => Carbon::parse((string) $validated['fecha_planificada'])->toDateString(),
                'minutos_estimados' => (int) $detalle['total_minutos'],
                'detalle_orden_trabajo' => $detalle,
                'requiere_lijado' => (bool) $detalle['incluye_lijado'],
                'tipo_pulido_externo' => $tipoPulidoEtapa4,
                'observaciones' => array_key_exists('observaciones', $validated)
                    ? (trim((string) ($validated['observaciones'] ?? '')) ?: null)
                    : $ordenExistente?->observaciones,
                'user_id' => $ordenExistente?->user_id ?? $request->user()->id,
            ];

            if ($ordenExistente !== null) {
                $ordenExistente->update($datos);
            } else {
                AlistamientoInternoOrden::query()->create([
                    'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                    'modulo' => AlistamientoInternoOrden::MODULO_EXTERNO,
                    'estado' => AlistamientoInternoOrden::ESTADO_PENDIENTE,
                    ...$datos,
                ]);
            }
        });

        return back()->with(
            'success',
            "Planificación diaria actualizada para {$vehiculo->id_vehiculo} en Alistamiento Externo.",
        );
    }

    public function iniciar(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        AlistamientoInternoActividad::asegurarCatalogoPorDefecto();

        $validated = $request->validate([
            'fecha_planificada' => ['nullable', 'date'],
            'actividades_ids' => ['nullable', 'array'],
            'actividades_ids.*' => ['integer', 'exists:alistamiento_interno_actividades,id'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $vehiculo, $validated): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->with(['clase:id_clase,nombre', 'tipoVehiculo:id_tipo_vehiculo,nombre'])
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $ocupadoEnInterno = AlistamientoInternoOrden::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->where('modulo', AlistamientoInternoOrden::MODULO_INTERNO)
                ->where('estado', AlistamientoInternoOrden::ESTADO_EN_PROCESO)
                ->lockForUpdate()
                ->exists();

            if ($ocupadoEnInterno) {
                throw ValidationException::withMessages([
                    'vehiculo' => "Exclusión mutua activa: el vehículo {$vehiculoBloqueado->id_vehiculo} está actualmente en proceso en Alistamiento Interno. Debe liberarse o completarse allá antes de iniciarlo en Alistamiento Externo.",
                ]);
            }

            $catalogoExterno = AlistamientoInternoActividad::query()
                ->where('modulo', AlistamientoInternoActividad::MODULO_EXTERNO)
                ->where('activo', true)
                ->orderBy('id')
                ->get();

            $estadoCola = $this->construirColaExterna(now()->toDateString(), $catalogoExterno);
            /** @var array<string, mixed>|null $itemCola */
            $itemCola = collect($estadoCola['cola'])->firstWhere('id_vehiculo', $vehiculoBloqueado->id_vehiculo);

            if ($itemCola === null) {
                throw ValidationException::withMessages([
                    'vehiculo' => "El vehículo {$vehiculoBloqueado->id_vehiculo} no cumple condiciones activas para ingresar a Alistamiento Externo o ya fue completado.",
                ]);
            }

            if (($itemCola['bloqueado_por_cascada'] ?? false) === true) {
                throw ValidationException::withMessages([
                    'prioridad' => 'Prioridad en cascada estricta: existen vehículos P1 (4 etapas listas) pendientes disponibles que deben iniciarse antes de trabajar una unidad P2 (Retirado por conductor).',
                ]);
            }

            $ordenExistente = AlistamientoInternoOrden::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->where('modulo', AlistamientoInternoOrden::MODULO_EXTERNO)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($ordenExistente !== null && $ordenExistente->estado === AlistamientoInternoOrden::ESTADO_COMPLETADO) {
                throw ValidationException::withMessages([
                    'vehiculo' => "La orden de Alistamiento Externo para {$vehiculoBloqueado->id_vehiculo} ya fue completada.",
                ]);
            }

            $alistamiento = $this->obtenerUltimoAlistamiento($vehiculoBloqueado->id_vehiculo);
            $requiereLijadoEtapa1 = $this->extraerRequiereLijadoDeAlistamiento($alistamiento);
            $tipoPulidoEtapa4 = $this->extraerTipoPulidoDeAlistamiento($alistamiento);
            $esCamioneta = AlistamientoInternoActividad::esCamioneta(
                $vehiculoBloqueado->clase?->nombre,
                $vehiculoBloqueado->tipoVehiculo?->nombre,
            );
            $detalle = $this->construirDetalleExterno(
                $catalogoExterno,
                array_key_exists('actividades_ids', $validated) && is_array($validated['actividades_ids'])
                    ? array_map('intval', $validated['actividades_ids'])
                    : null,
                $ordenExistente,
                $requiereLijadoEtapa1,
                $tipoPulidoEtapa4,
                $esCamioneta,
            );

            if ((int) ($detalle['total_minutos'] ?? 0) <= 0) {
                throw ValidationException::withMessages([
                    'actividades_ids' => 'Selecciona al menos una actividad de Alistamiento Externo antes de iniciar.',
                ]);
            }

            $fechaPlan = ! empty($validated['fecha_planificada'])
                ? Carbon::parse((string) $validated['fecha_planificada'])->toDateString()
                : ($ordenExistente?->fecha_planificada?->format('Y-m-d') ?? now()->toDateString());

            $observaciones = array_key_exists('observaciones', $validated)
                ? (trim((string) ($validated['observaciones'] ?? '')) ?: null)
                : $ordenExistente?->observaciones;

            if ($ordenExistente !== null) {
                $ordenExistente->update([
                    'estado' => AlistamientoInternoOrden::ESTADO_EN_PROCESO,
                    'fecha_planificada' => $fechaPlan,
                    'minutos_estimados' => (int) $detalle['total_minutos'],
                    'detalle_orden_trabajo' => $detalle,
                    'requiere_lijado' => (bool) $detalle['incluye_lijado'],
                    'tipo_pulido_externo' => $tipoPulidoEtapa4,
                    'observaciones' => $observaciones,
                    'user_id' => $request->user()->id,
                ]);
            } else {
                AlistamientoInternoOrden::query()->create([
                    'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                    'modulo' => AlistamientoInternoOrden::MODULO_EXTERNO,
                    'estado' => AlistamientoInternoOrden::ESTADO_EN_PROCESO,
                    'fecha_planificada' => $fechaPlan,
                    'minutos_estimados' => (int) $detalle['total_minutos'],
                    'detalle_orden_trabajo' => $detalle,
                    'requiere_lijado' => (bool) $detalle['incluye_lijado'],
                    'tipo_pulido_externo' => $tipoPulidoEtapa4,
                    'observaciones' => $observaciones,
                    'user_id' => $request->user()->id,
                ]);
            }

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Inicio Alistamiento Externo']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $request->user()->id,
                'descripcion' => sprintf(
                    'Alistamiento Externo iniciado por %s (%d min estimados · Fecha planificada: %s).',
                    $request->user()->name,
                    (int) $detalle['total_minutos'],
                    $fechaPlan,
                ),
                'fecha_movimiento' => now(),
            ]);
        });

        return back()->with(
            'success',
            "Alistamiento Externo iniciado para {$vehiculo->id_vehiculo}. El vehículo quedó bloqueado temporalmente para Alistamiento Interno.",
        );
    }

    public function liberar(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        DB::transaction(function () use ($vehiculo): void {
            $orden = AlistamientoInternoOrden::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->where('modulo', AlistamientoInternoOrden::MODULO_EXTERNO)
                ->where('estado', AlistamientoInternoOrden::ESTADO_EN_PROCESO)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($orden === null) {
                throw ValidationException::withMessages([
                    'vehiculo' => "El vehículo {$vehiculo->id_vehiculo} no tiene una orden externa en proceso para liberar.",
                ]);
            }

            $orden->update([
                'estado' => AlistamientoInternoOrden::ESTADO_PENDIENTE,
            ]);
        });

        return back()->with(
            'success',
            "Vehículo {$vehiculo->id_vehiculo} pausado/liberado en Alistamiento Externo.",
        );
    }

    public function completar(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $validated = $request->validate([
            'actividades_ids' => ['nullable', 'array'],
            'actividades_ids.*' => ['integer', 'exists:alistamiento_interno_actividades,id'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $vehiculo, $validated): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $orden = AlistamientoInternoOrden::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->where('modulo', AlistamientoInternoOrden::MODULO_EXTERNO)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($orden === null || $orden->estado !== AlistamientoInternoOrden::ESTADO_EN_PROCESO) {
                throw ValidationException::withMessages([
                    'vehiculo' => "Debes iniciar primero el Alistamiento Externo de {$vehiculoBloqueado->id_vehiculo} antes de marcarlo como completado.",
                ]);
            }

            $datosUpdate = [
                'estado' => AlistamientoInternoOrden::ESTADO_COMPLETADO,
                'user_id' => $request->user()->id,
                'completado_at' => now(),
            ];

            if (array_key_exists('actividades_ids', $validated) && is_array($validated['actividades_ids']) && $validated['actividades_ids'] !== []) {
                $vehiculoBloqueado->loadMissing(['clase:id_clase,nombre', 'tipoVehiculo:id_tipo_vehiculo,nombre']);
                $alistamiento = $this->obtenerUltimoAlistamiento($vehiculoBloqueado->id_vehiculo);
                $tipoPulidoEtapa4 = $this->extraerTipoPulidoDeAlistamiento($alistamiento);
                $esCamioneta = AlistamientoInternoActividad::esCamioneta(
                    $vehiculoBloqueado->clase?->nombre,
                    $vehiculoBloqueado->tipoVehiculo?->nombre,
                );
                $catalogoExterno = AlistamientoInternoActividad::query()
                    ->where('modulo', AlistamientoInternoActividad::MODULO_EXTERNO)
                    ->where('activo', true)
                    ->orderBy('id')
                    ->get();
                $detalle = $this->construirDetalleExterno(
                    $catalogoExterno,
                    array_map('intval', $validated['actividades_ids']),
                    $orden,
                    (bool) $orden->requiere_lijado,
                    $tipoPulidoEtapa4,
                    $esCamioneta,
                );
                $datosUpdate['detalle_orden_trabajo'] = $detalle;
                $datosUpdate['minutos_estimados'] = (int) $detalle['total_minutos'];
                $datosUpdate['requiere_lijado'] = (bool) $detalle['incluye_lijado'];
                $datosUpdate['tipo_pulido_externo'] = $tipoPulidoEtapa4;
            }

            if (array_key_exists('observaciones', $validated) && trim((string) ($validated['observaciones'] ?? '')) !== '') {
                $datosUpdate['observaciones'] = trim((string) $validated['observaciones']);
            }

            $orden->update($datosUpdate);

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Cierre Alistamiento Externo']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $request->user()->id,
                'descripcion' => sprintf(
                    'Alistamiento Externo completado por %s (%d min ejecutados).',
                    $request->user()->name,
                    (int) $orden->minutos_estimados,
                ),
                'fecha_movimiento' => now(),
            ]);
        });

        return back()->with(
            'success',
            "Alistamiento Externo completado para {$vehiculo->id_vehiculo}. Unidad liberada.",
        );
    }

    public function guardarPintura(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $validated = $request->validate([
            'requiere_pintura' => ['required', 'boolean'],
            'piezas_pintura' => ['nullable', 'array'],
            'piezas_pintura.*' => ['nullable', 'string', 'max:150'],
            'piezas_texto' => ['nullable', 'string', 'max:1000'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ]);

        $requierePintura = (bool) $validated['requiere_pintura'];
        $piezas = [];

        if (is_array($validated['piezas_pintura'] ?? null)) {
            foreach ($validated['piezas_pintura'] as $pieza) {
                $limpia = trim((string) $pieza);
                if ($limpia !== '') {
                    $piezas[] = $limpia;
                }
            }
        }

        if (! empty($validated['piezas_texto'])) {
            $fragmentos = preg_split('/[\r\n,;]+/', (string) $validated['piezas_texto']) ?: [];
            foreach ($fragmentos as $frag) {
                $limpia = trim($frag);
                if ($limpia !== '') {
                    $piezas[] = $limpia;
                }
            }
        }

        $piezas = array_values(array_unique($piezas));

        if ($requierePintura && $piezas === []) {
            throw ValidationException::withMessages([
                'piezas_pintura' => 'Indica al menos una pieza a pintar cuando marcas que el vehículo necesita pintura.',
            ]);
        }

        if (! $requierePintura) {
            $piezas = [];
        }

        DB::transaction(function () use ($request, $vehiculo, $requierePintura, $piezas, $validated): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $ocupadoEnInterno = AlistamientoInternoOrden::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->where('modulo', AlistamientoInternoOrden::MODULO_INTERNO)
                ->where('estado', AlistamientoInternoOrden::ESTADO_EN_PROCESO)
                ->lockForUpdate()
                ->exists();

            if ($ocupadoEnInterno) {
                throw ValidationException::withMessages([
                    'vehiculo' => "Exclusión mutua activa: {$vehiculoBloqueado->id_vehiculo} está actualmente en proceso en Alistamiento Interno.",
                ]);
            }

            $ordenExistente = AlistamientoInternoOrden::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->where('modulo', AlistamientoInternoOrden::MODULO_EXTERNO)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            $catalogoExterno = AlistamientoInternoActividad::query()
                ->where('modulo', AlistamientoInternoActividad::MODULO_EXTERNO)
                ->where('activo', true)
                ->orderBy('id')
                ->get();

            $vehiculoBloqueado->loadMissing(['clase:id_clase,nombre', 'tipoVehiculo:id_tipo_vehiculo,nombre']);
            $alistamiento = $this->obtenerUltimoAlistamiento($vehiculoBloqueado->id_vehiculo);
            $requiereLijadoEtapa1 = $this->extraerRequiereLijadoDeAlistamiento($alistamiento);
            $tipoPulidoEtapa4 = $this->extraerTipoPulidoDeAlistamiento($alistamiento);
            $esCamioneta = AlistamientoInternoActividad::esCamioneta(
                $vehiculoBloqueado->clase?->nombre,
                $vehiculoBloqueado->tipoVehiculo?->nombre,
            );
            $detalle = $this->construirDetalleExterno(
                $catalogoExterno,
                null,
                $ordenExistente,
                $requiereLijadoEtapa1,
                $tipoPulidoEtapa4,
                $esCamioneta,
            );

            $observaciones = array_key_exists('observaciones', $validated) && trim((string) ($validated['observaciones'] ?? '')) !== ''
                ? trim((string) $validated['observaciones'])
                : $ordenExistente?->observaciones;

            if ($ordenExistente !== null) {
                $ordenExistente->update([
                    'requiere_pintura' => $requierePintura,
                    'piezas_pintura' => $piezas,
                    'observaciones' => $observaciones,
                ]);
            } else {
                AlistamientoInternoOrden::query()->create([
                    'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                    'modulo' => AlistamientoInternoOrden::MODULO_EXTERNO,
                    'estado' => AlistamientoInternoOrden::ESTADO_PENDIENTE,
                    'minutos_estimados' => (int) $detalle['total_minutos'],
                    'detalle_orden_trabajo' => $detalle,
                    'requiere_lijado' => (bool) $detalle['incluye_lijado'],
                    'tipo_pulido_externo' => $tipoPulidoEtapa4,
                    'requiere_pintura' => $requierePintura,
                    'piezas_pintura' => $piezas,
                    'observaciones' => $observaciones,
                    'user_id' => $request->user()->id,
                ]);
            }

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Evaluación de Pintura (Alistamiento Externo)']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $request->user()->id,
                'descripcion' => $requierePintura
                    ? sprintf(
                        'Alistamiento Externo (%s) reportó necesidad de Pintura en %d pieza(s): %s.',
                        $request->user()->name,
                        count($piezas),
                        implode(', ', $piezas),
                    )
                    : sprintf('Alistamiento Externo (%s) registró que el vehículo NO requiere pintura.', $request->user()->name),
                'fecha_movimiento' => now(),
            ]);
        });

        if ($requierePintura) {
            $listaPiezasTexto = implode(', ', $piezas);
            NotificacionService::enviarARol(
                ['Alistamiento', 'Jefe de Alistamiento', 'Administrador'],
                [
                    'categoria' => 'alistamiento_pintura',
                    'prioridad' => 'alta',
                    'titulo' => "Hallazgo de Pintura en {$vehiculo->id_vehiculo} (Alistamiento Externo)",
                    'mensaje' => "{$request->user()->name} reportó desde Alistamiento Externo que {$vehiculo->id_vehiculo} requiere pintura en: {$listaPiezasTexto}.",
                    'url_accion' => '/alistamiento',
                    'referencia_placa' => $vehiculo->id_vehiculo,
                    'actor_nombre' => $request->user()->name,
                ],
                $request->user()->id,
            );
        }

        return back()->with(
            'success',
            $requierePintura
                ? "Hallazgo de pintura registrado para {$vehiculo->id_vehiculo} y notificado a Alistamiento."
                : "Evaluación de pintura actualizada para {$vehiculo->id_vehiculo} (No requiere pintura).",
        );
    }

    public function actualizarActividad(Request $request, AlistamientoInternoActividad $actividad): RedirectResponse
    {
        abort_unless(
            $actividad->modulo === AlistamientoInternoActividad::MODULO_EXTERNO,
            403,
            'Esta actividad no pertenece al catálogo de Alistamiento Externo.',
        );

        $validated = $request->validate([
            'minutos_estandar' => ['required', 'integer', 'min:5', 'max:480'],
        ], [
            'minutos_estandar.required' => 'Ingresa los minutos estándar de la actividad.',
            'minutos_estandar.min' => 'El tiempo mínimo por actividad es de 5 minutos.',
            'minutos_estandar.max' => 'El tiempo máximo por actividad no puede superar 480 minutos (8h).',
        ]);

        DB::transaction(function () use ($actividad, $validated): void {
            $actividad->update([
                'minutos_estandar' => (int) $validated['minutos_estandar'],
            ]);

            $catalogoExterno = AlistamientoInternoActividad::query()
                ->where('modulo', AlistamientoInternoActividad::MODULO_EXTERNO)
                ->where('activo', true)
                ->orderBy('id')
                ->get();

            $ordenesPendientes = AlistamientoInternoOrden::query()
                ->with(['vehiculo.clase:id_clase,nombre', 'vehiculo.tipoVehiculo:id_tipo_vehiculo,nombre'])
                ->where('modulo', AlistamientoInternoOrden::MODULO_EXTERNO)
                ->where('estado', AlistamientoInternoOrden::ESTADO_PENDIENTE)
                ->lockForUpdate()
                ->get();

            foreach ($ordenesPendientes as $orden) {
                $esCamioneta = AlistamientoInternoActividad::esCamioneta(
                    $orden->vehiculo?->clase?->nombre,
                    $orden->vehiculo?->tipoVehiculo?->nombre,
                );
                $tipoPulido = in_array($orden->tipo_pulido_externo, ['pulir', 'pasar_maquina'], true)
                    ? (string) $orden->tipo_pulido_externo
                    : 'pulir';
                $detalle = $this->construirDetalleExterno(
                    $catalogoExterno,
                    null,
                    $orden,
                    (bool) $orden->requiere_lijado,
                    $tipoPulido,
                    $esCamioneta,
                );
                $orden->update([
                    'detalle_orden_trabajo' => $detalle,
                    'minutos_estimados' => (int) $detalle['total_minutos'],
                ]);
            }
        });

        return back()->with(
            'success',
            "Tiempo estándar actualizado para «{$actividad->nombre}» ({$validated['minutos_estandar']} min).",
        );
    }

    /**
     * Construye la cola estrictamente ordenada por cascada (P1 -> P2) para Alistamiento Externo.
     *
     * @param  Collection<int, AlistamientoInternoActividad>  $catalogoExterno
     * @return array{
     *     cola: list<array<string, mixed>>,
     *     resumen: array<string, mixed>
     * }
     */
    private function construirColaExterna(string $fechaSeleccionada, Collection $catalogoExterno): array
    {
        $vehiculos = Vehiculo::query()
            ->with([
                'marca:id_marca,nombre',
                'color:id_color,nombre',
                'clase:id_clase,nombre',
                'tipoVehiculo:id_tipo_vehiculo,nombre',
                'patio:id_patio,nombre',
                'estado:id_estado,nombre',
                'imagenPrincipal',
            ])
            ->whereDoesntHave('estado', static fn ($q) => $q->whereIn('nombre', ['Vendido', 'Entregado', 'Inactivo']))
            ->get();

        if ($vehiculos->isEmpty()) {
            return [
                'cola' => [],
                'resumen' => [
                    'total' => 0,
                    'p1_count' => 0,
                    'p2_count' => 0,
                    'en_proceso_count' => 0,
                    'bloqueados_interno_count' => 0,
                    'con_pintura_count' => 0,
                    'nivel_activo_cascada' => 1,
                ],
            ];
        }

        $placas = $vehiculos->pluck('id_vehiculo')->values()->all();

        /** @var Collection<string, AlistamientoVehiculo> $alistamientosPorPlaca */
        $alistamientosPorPlaca = AlistamientoVehiculo::query()
            ->with(['patioDestino:id_patio,nombre', 'conductor:id,name'])
            ->whereIn('id_vehiculo', $placas)
            ->orderByDesc('id_alistamiento')
            ->get()
            ->unique('id_vehiculo')
            ->keyBy('id_vehiculo');

        $ordenes = AlistamientoInternoOrden::query()
            ->with('responsable:id,name')
            ->whereIn('id_vehiculo', $placas)
            ->orderByDesc('id')
            ->get();

        /** @var Collection<string, AlistamientoInternoOrden> $ordenesExternas */
        $ordenesExternas = $ordenes
            ->where('modulo', AlistamientoInternoOrden::MODULO_EXTERNO)
            ->unique('id_vehiculo')
            ->keyBy('id_vehiculo');

        /** @var Collection<string, AlistamientoInternoOrden> $ordenesInternas */
        $ordenesInternas = $ordenes
            ->where('modulo', AlistamientoInternoOrden::MODULO_INTERNO)
            ->unique('id_vehiculo')
            ->keyBy('id_vehiculo');

        $candidatos = [];

        foreach ($vehiculos as $vehiculo) {
            $placa = (string) $vehiculo->id_vehiculo;
            $ordenExterna = $ordenesExternas->get($placa);

            if ($ordenExterna !== null && $ordenExterna->estado === AlistamientoInternoOrden::ESTADO_COMPLETADO) {
                continue;
            }

            $alistamiento = $alistamientosPorPlaca->get($placa);

            $completo4Etapas = $alistamiento !== null
                && ($alistamiento->estado === 'completado' || $alistamiento->fecha_finalizacion !== null);

            $retiradoPorConductorEnInstalaciones = $alistamiento !== null
                && (
                    $alistamiento->entregado_alistamiento_en !== null
                    || $alistamiento->fecha_recepcion_fisica !== null
                    || $alistamiento->retiro_confirmado_en !== null
                    || (bool) $alistamiento->ya_en_concesionario
                );

            $prioridadNivel = null;
            $prioridadBadge = '';
            $prioridadDetalle = '';

            if ($completo4Etapas) {
                $prioridadNivel = 1;
                $prioridadBadge = 'P1: 4 etapas listas';
                $patioFinal = $alistamiento->patioDestino?->nombre ?? $vehiculo->patio?->nombre ?? 'Asignado';
                $prioridadDetalle = "4 etapas de Alistamiento completadas · Patio: {$patioFinal}";
            } elseif ($retiradoPorConductorEnInstalaciones) {
                $prioridadNivel = 2;
                $prioridadBadge = 'P2: Retirado por conductor';
                $conductorNombre = $alistamiento->conductor?->name;
                $fechaRetiro = ($alistamiento->entregado_alistamiento_en ?? $alistamiento->retiro_confirmado_en ?? $alistamiento->fecha_recepcion_fisica)?->format('d/m/Y H:i');
                $prioridadDetalle = $conductorNombre
                    ? "Retirado por {$conductorNombre}".($fechaRetiro ? " ({$fechaRetiro})" : '')
                    : 'En instalaciones'.($fechaRetiro ? " desde {$fechaRetiro}" : '');
            } elseif ($ordenExterna !== null && $ordenExterna->estado === AlistamientoInternoOrden::ESTADO_EN_PROCESO) {
                $prioridadNivel = 2;
                $prioridadBadge = 'P2: Retirado por conductor';
                $prioridadDetalle = 'Orden externa iniciada en curso';
            }

            if ($prioridadNivel === null) {
                continue;
            }

            $ordenInterna = $ordenesInternas->get($placa);
            $ocupadoEnInterno = $ordenInterna !== null
                && $ordenInterna->estado === AlistamientoInternoOrden::ESTADO_EN_PROCESO;

            $requiereLijadoEtapa1 = $this->extraerRequiereLijadoDeAlistamiento($alistamiento);
            $tipoPulidoEtapa4 = $this->extraerTipoPulidoDeAlistamiento($alistamiento);
            $esCamioneta = AlistamientoInternoActividad::esCamioneta(
                $vehiculo->clase?->nombre,
                $vehiculo->tipoVehiculo?->nombre,
            );
            $actPulido = $catalogoExterno->first(static fn (AlistamientoInternoActividad $a): bool => mb_strtolower(trim($a->nombre), 'UTF-8') === 'pulido');
            $minutosPulidoEfectivo = $actPulido !== null
                ? AlistamientoInternoActividad::minutosParaActividadExterna($actPulido, $esCamioneta)
                : ($esCamioneta ? AlistamientoInternoActividad::MINUTOS_PULIDO_CAMIONETA : AlistamientoInternoActividad::MINUTOS_PULIDO_VEHICULO);

            $etiquetaPulidoEtapa4 = $tipoPulidoEtapa4 === 'pasar_maquina'
                ? 'Pasar máquina (30 min)'
                : ($esCamioneta
                    ? "Pulido — Camioneta ({$minutosPulidoEfectivo} min)"
                    : "Pulido ({$minutosPulidoEfectivo} min)");

            $detalle = $this->construirDetalleExterno(
                $catalogoExterno,
                null,
                $ordenExterna,
                $requiereLijadoEtapa1,
                $tipoPulidoEtapa4,
                $esCamioneta,
            );
            $minutosEstimados = $ordenExterna !== null && $ordenExterna->estado === AlistamientoInternoOrden::ESTADO_EN_PROCESO
                ? (int) ($ordenExterna->minutos_estimados ?: $detalle['total_minutos'])
                : (int) $detalle['total_minutos'];

            $rutaImagen = $vehiculo->imagenPrincipal?->ruta_imagen;
            $imagenUrl = is_string($rutaImagen) && trim($rutaImagen) !== ''
                ? (str_starts_with($rutaImagen, 'http://') || str_starts_with($rutaImagen, 'https://')
                    ? $rutaImagen
                    : Storage::disk('public')->url($rutaImagen))
                : null;

            $estadoOrden = $ordenExterna?->estado ?? AlistamientoInternoOrden::ESTADO_PENDIENTE;

            $candidatos[] = [
                'orden_id' => $ordenExterna?->id,
                'id_vehiculo' => $placa,
                'placa' => $placa,
                'marca' => $vehiculo->marca?->nombre ?? 'Sin marca',
                'modelo' => $vehiculo->modelo ?? 'Sin modelo',
                'anio' => $vehiculo->anio,
                'color' => $vehiculo->color?->nombre ?? 'Sin color',
                'clase' => $vehiculo->clase?->nombre ?? 'Sin clase',
                'tipo_vehiculo' => $vehiculo->tipoVehiculo?->nombre ?? $vehiculo->clase?->nombre ?? 'Vehículo',
                'es_camioneta' => $esCamioneta,
                'tipo_pulido_etapa4' => $tipoPulidoEtapa4,
                'etiqueta_pulido_etapa4' => $etiquetaPulidoEtapa4,
                'minutos_pulido_efectivo' => $minutosPulidoEfectivo,
                'patio' => $vehiculo->patio?->nombre ?? $alistamiento?->patioDestino?->nombre ?? 'Alistamiento',
                'estado_vehiculo' => $vehiculo->estado?->nombre ?? 'En Alistamiento',
                'imagen_url' => $imagenUrl,
                'prioridad_nivel' => $prioridadNivel,
                'prioridad_badge' => $prioridadBadge,
                'prioridad_detalle' => $prioridadDetalle,
                'estado_orden' => $estadoOrden,
                'fecha_planificada' => $ordenExterna?->fecha_planificada?->format('Y-m-d'),
                'planificado_para_fecha_vista' => $ordenExterna?->fecha_planificada?->format('Y-m-d') === $fechaSeleccionada,
                'minutos_estimados' => $minutosEstimados,
                'requiere_lijado_etapa1' => $requiereLijadoEtapa1,
                'requiere_lijado' => (bool) $detalle['incluye_lijado'],
                'actividades_seleccionadas_ids' => $detalle['actividades_ids'],
                'detalle_orden_trabajo' => $detalle,
                'requiere_pintura' => (bool) ($ordenExterna?->requiere_pintura ?? false),
                'piezas_pintura' => is_array($ordenExterna?->piezas_pintura) ? $ordenExterna->piezas_pintura : [],
                'observaciones' => $ordenExterna?->observaciones ?? '',
                'responsable_nombre' => $ordenExterna?->responsable?->name,
                'ocupado_otro_modulo' => $ocupadoEnInterno,
                'badge_bloqueo' => $ocupadoEnInterno ? 'En Alistamiento Interno' : null,
            ];
        }

        $p1PendientesDisponibles = collect($candidatos)
            ->where('prioridad_nivel', 1)
            ->where('estado_orden', AlistamientoInternoOrden::ESTADO_PENDIENTE)
            ->where('ocupado_otro_modulo', false)
            ->count();

        $nivelActivoCascada = $p1PendientesDisponibles > 0 ? 1 : 2;

        foreach ($candidatos as &$item) {
            $item['bloqueado_por_cascada'] = $item['estado_orden'] === AlistamientoInternoOrden::ESTADO_PENDIENTE
                && ! $item['ocupado_otro_modulo']
                && $item['prioridad_nivel'] > $nivelActivoCascada;
        }
        unset($item);

        usort($candidatos, static function (array $a, array $b): int {
            if ($a['prioridad_nivel'] !== $b['prioridad_nivel']) {
                return $a['prioridad_nivel'] <=> $b['prioridad_nivel'];
            }
            $pesoEstado = static fn (array $x): int => $x['estado_orden'] === AlistamientoInternoOrden::ESTADO_EN_PROCESO
                ? 0
                : ($x['ocupado_otro_modulo'] ? 2 : 1);
            if ($pesoEstado($a) !== $pesoEstado($b)) {
                return $pesoEstado($a) <=> $pesoEstado($b);
            }

            return strcmp((string) $a['id_vehiculo'], (string) $b['id_vehiculo']);
        });

        return [
            'cola' => array_values($candidatos),
            'resumen' => [
                'total' => count($candidatos),
                'p1_count' => collect($candidatos)->where('prioridad_nivel', 1)->count(),
                'p2_count' => collect($candidatos)->where('prioridad_nivel', 2)->count(),
                'en_proceso_count' => collect($candidatos)->where('estado_orden', AlistamientoInternoOrden::ESTADO_EN_PROCESO)->count(),
                'bloqueados_interno_count' => collect($candidatos)->where('ocupado_otro_modulo', true)->count(),
                'con_pintura_count' => collect($candidatos)->where('requiere_pintura', true)->count(),
                'nivel_activo_cascada' => $nivelActivoCascada,
            ],
        ];
    }

    /**
     * @param  Collection<int, AlistamientoInternoActividad>  $catalogoExterno
     * @param  list<int>|null  $idsSolicitados
     * @return array{
     *     actividades_ids: list<int>,
     *     actividades: list<array<string, mixed>>,
     *     incluye_lijado: bool,
     *     tipo_pulido_externo: string,
     *     es_camioneta: bool,
     *     total_minutos: int
     * }
     */
    private function construirDetalleExterno(
        Collection $catalogoExterno,
        ?array $idsSolicitados,
        ?AlistamientoInternoOrden $ordenExistente,
        bool $requiereLijadoEtapa1,
        string $tipoPulidoEtapa4 = 'pulir',
        bool $esCamioneta = false,
    ): array {
        if ($idsSolicitados !== null) {
            $idsSet = array_flip($idsSolicitados);
        } elseif (
            $ordenExistente !== null
            && is_array($ordenExistente->detalle_orden_trabajo)
            && is_array($ordenExistente->detalle_orden_trabajo['actividades_ids'] ?? null)
        ) {
            $idsGuardados = array_map('intval', $ordenExistente->detalle_orden_trabajo['actividades_ids']);
            $idsSet = array_flip($idsGuardados);
        } else {
            $idsDefault = [];
            foreach ($catalogoExterno as $act) {
                $nombreLower = mb_strtolower(trim($act->nombre), 'UTF-8');
                if ($nombreLower === 'lijado') {
                    if ($requiereLijadoEtapa1) {
                        $idsDefault[] = (int) $act->id;
                    }
                } elseif ($nombreLower === 'pulido') {
                    if ($tipoPulidoEtapa4 !== 'pasar_maquina') {
                        $idsDefault[] = (int) $act->id;
                    }
                } elseif ($nombreLower === 'pasar máquina' || $nombreLower === 'pasar maquina') {
                    if ($tipoPulidoEtapa4 === 'pasar_maquina') {
                        $idsDefault[] = (int) $act->id;
                    }
                } elseif (! $act->es_opcional) {
                    $idsDefault[] = (int) $act->id;
                }
            }
            $idsSet = array_flip($idsDefault);
        }

        $actividadesSeleccionadas = [];
        $idsFinales = [];
        $incluyeLijado = false;
        $totalMinutos = 0;

        foreach ($catalogoExterno as $act) {
            $seleccionada = isset($idsSet[(int) $act->id]);
            if (! $seleccionada) {
                continue;
            }

            $nombreLower = mb_strtolower(trim($act->nombre), 'UTF-8');
            if ($nombreLower === 'lijado') {
                $incluyeLijado = true;
            }

            $idsFinales[] = (int) $act->id;
            $mins = AlistamientoInternoActividad::minutosParaActividadExterna($act, $esCamioneta);
            $totalMinutos += $mins;

            $actividadesSeleccionadas[] = [
                'id' => (int) $act->id,
                'nombre' => $nombreLower === 'pulido' && $esCamioneta
                    ? 'Pulido — Camioneta'
                    : $act->nombre,
                'minutos' => $mins,
                'es_opcional' => (bool) $act->es_opcional,
            ];
        }

        return [
            'actividades_ids' => $idsFinales,
            'actividades' => $actividadesSeleccionadas,
            'incluye_lijado' => $incluyeLijado,
            'tipo_pulido_externo' => $tipoPulidoEtapa4,
            'es_camioneta' => $esCamioneta,
            'total_minutos' => $totalMinutos,
        ];
    }

    private function obtenerUltimoAlistamiento(string $idVehiculo): ?AlistamientoVehiculo
    {
        return AlistamientoVehiculo::query()
            ->where('id_vehiculo', $idVehiculo)
            ->orderByDesc('id_alistamiento')
            ->first();
    }

    private function extraerRequiereLijadoDeAlistamiento(?AlistamientoVehiculo $alistamiento): bool
    {
        if ($alistamiento === null) {
            return false;
        }

        if ($alistamiento->requiere_lijado_externo === true) {
            return true;
        }

        $inspeccion = is_array($alistamiento->inspeccion_etapa1) ? $alistamiento->inspeccion_etapa1 : [];

        return (bool) ($inspeccion['requiere_lijado_externo'] ?? false);
    }

    private function extraerTipoPulidoDeAlistamiento(?AlistamientoVehiculo $alistamiento): string
    {
        if ($alistamiento !== null && in_array($alistamiento->tipo_pulido_externo, ['pulir', 'pasar_maquina'], true)) {
            return (string) $alistamiento->tipo_pulido_externo;
        }

        return 'pulir';
    }

    private function normalizarFecha(mixed $valor): string
    {
        if (is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($valor)) === 1) {
            try {
                return Carbon::createFromFormat('Y-m-d', trim($valor))->toDateString();
            } catch (\Throwable) {
                return now()->toDateString();
            }
        }

        return now()->toDateString();
    }
}

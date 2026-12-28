<?php

namespace App\Http\Controllers;

use App\Models\AlistamientoInternoActividad;
use App\Models\AlistamientoInternoOrden;
use App\Models\AlistamientoPreparacionServicio;
use App\Models\AlistamientoVehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_movimiento;
use App\Models\Vehiculo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AlistamientoInternoController extends Controller
{
    public function index(Request $request): Response
    {
        AlistamientoInternoActividad::asegurarCatalogoPorDefecto();

        $fechaSeleccionada = $this->normalizarFecha($request->query('fecha'));
        $catalogoAgrupado = AlistamientoInternoActividad::obtenerCatalogoInternoAgrupado();

        $estadoCola = $this->construirColaInterna($fechaSeleccionada);

        $ordenesDia = AlistamientoInternoOrden::query()
            ->where('modulo', AlistamientoInternoOrden::MODULO_INTERNO)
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
            ->where('modulo', AlistamientoInternoOrden::MODULO_INTERNO)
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
                'detalle_orden_trabajo' => $ord->detalle_orden_trabajo,
                'observaciones' => $ord->observaciones ?? '',
            ])
            ->values()
            ->all();

        return Inertia::render('AlistamientoInterno/Index', [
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
            'catalogoOrdenTrabajo' => $catalogoAgrupado,
        ]);
    }

    public function planificar(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        AlistamientoInternoActividad::asegurarCatalogoPorDefecto();

        $validated = $request->validate([
            'fecha_planificada' => ['required', 'date'],
            'areas_ejecutar' => ['nullable', 'array'],
            'areas_ejecutar.*' => ['required', 'string', 'max:50'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ], [
            'fecha_planificada.required' => 'Selecciona la fecha planificada para asignar la carga diaria.',
            'fecha_planificada.date' => 'La fecha planificada no tiene un formato válido.',
        ]);

        DB::transaction(function () use ($request, $vehiculo, $validated): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $ordenExistente = AlistamientoInternoOrden::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->where('modulo', AlistamientoInternoOrden::MODULO_INTERNO)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($ordenExistente !== null && $ordenExistente->estado === AlistamientoInternoOrden::ESTADO_COMPLETADO) {
                throw ValidationException::withMessages([
                    'vehiculo' => "La orden interna de {$vehiculoBloqueado->id_vehiculo} ya fue completada.",
                ]);
            }

            $ordenTrabajo = $this->resolverOrdenTrabajoDesdeEtapa1(
                $vehiculoBloqueado->id_vehiculo,
                array_key_exists('areas_ejecutar', $validated) && is_array($validated['areas_ejecutar'])
                    ? $validated['areas_ejecutar']
                    : null,
                $ordenExistente,
            );

            $datos = [
                'fecha_planificada' => Carbon::parse((string) $validated['fecha_planificada'])->toDateString(),
                'minutos_estimados' => (int) $ordenTrabajo['total_minutos'],
                'detalle_orden_trabajo' => $ordenTrabajo,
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
                    'modulo' => AlistamientoInternoOrden::MODULO_INTERNO,
                    'estado' => AlistamientoInternoOrden::ESTADO_PENDIENTE,
                    ...$datos,
                ]);
            }
        });

        return back()->with(
            'success',
            "Planificación diaria actualizada para {$vehiculo->id_vehiculo} en Alistamiento Interno.",
        );
    }

    public function iniciar(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        AlistamientoInternoActividad::asegurarCatalogoPorDefecto();

        $validated = $request->validate([
            'fecha_planificada' => ['nullable', 'date'],
            'areas_ejecutar' => ['nullable', 'array'],
            'areas_ejecutar.*' => ['required', 'string', 'max:50'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $vehiculo, $validated): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $ocupadoEnExterno = AlistamientoInternoOrden::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->where('modulo', AlistamientoInternoOrden::MODULO_EXTERNO)
                ->where('estado', AlistamientoInternoOrden::ESTADO_EN_PROCESO)
                ->lockForUpdate()
                ->exists();

            if ($ocupadoEnExterno) {
                throw ValidationException::withMessages([
                    'vehiculo' => "Exclusión mutua activa: el vehículo {$vehiculoBloqueado->id_vehiculo} está actualmente en proceso en Alistamiento Externo. Debe liberarse o completarse allá antes de iniciarlo en Alistamiento Interno.",
                ]);
            }

            $estadoCola = $this->construirColaInterna(now()->toDateString());
            /** @var array<string, mixed>|null $itemCola */
            $itemCola = collect($estadoCola['cola'])->firstWhere('id_vehiculo', $vehiculoBloqueado->id_vehiculo);

            if ($itemCola === null) {
                throw ValidationException::withMessages([
                    'vehiculo' => "El vehículo {$vehiculoBloqueado->id_vehiculo} no cumple condiciones activas para ingresar a Alistamiento Interno o ya fue completado.",
                ]);
            }

            if (($itemCola['bloqueado_por_cascada'] ?? false) === true) {
                $nivelActivo = (int) ($estadoCola['resumen']['nivel_activo_cascada'] ?? 1);
                throw ValidationException::withMessages([
                    'prioridad' => "Prioridad en cascada estricta: existen vehículos P{$nivelActivo} pendientes disponibles que deben iniciarse o atenderse antes de trabajar una unidad P{$itemCola['prioridad_nivel']}.",
                ]);
            }

            $ordenExistente = AlistamientoInternoOrden::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->where('modulo', AlistamientoInternoOrden::MODULO_INTERNO)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($ordenExistente !== null && $ordenExistente->estado === AlistamientoInternoOrden::ESTADO_COMPLETADO) {
                throw ValidationException::withMessages([
                    'vehiculo' => "La orden de Alistamiento Interno para {$vehiculoBloqueado->id_vehiculo} ya fue completada.",
                ]);
            }

            $ordenTrabajo = $this->resolverOrdenTrabajoDesdeEtapa1(
                $vehiculoBloqueado->id_vehiculo,
                array_key_exists('areas_ejecutar', $validated) && is_array($validated['areas_ejecutar'])
                    ? $validated['areas_ejecutar']
                    : null,
                $ordenExistente,
            );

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
                    'minutos_estimados' => (int) $ordenTrabajo['total_minutos'],
                    'detalle_orden_trabajo' => $ordenTrabajo,
                    'observaciones' => $observaciones,
                    'user_id' => $request->user()->id,
                ]);
            } else {
                AlistamientoInternoOrden::query()->create([
                    'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                    'modulo' => AlistamientoInternoOrden::MODULO_INTERNO,
                    'estado' => AlistamientoInternoOrden::ESTADO_EN_PROCESO,
                    'fecha_planificada' => $fechaPlan,
                    'minutos_estimados' => (int) $ordenTrabajo['total_minutos'],
                    'detalle_orden_trabajo' => $ordenTrabajo,
                    'observaciones' => $observaciones,
                    'user_id' => $request->user()->id,
                ]);
            }

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Inicio Alistamiento Interno']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $request->user()->id,
                'descripcion' => sprintf(
                    'Alistamiento Interno iniciado por %s (%d min estimados · Fecha planificada: %s).',
                    $request->user()->name,
                    (int) $ordenTrabajo['total_minutos'],
                    $fechaPlan,
                ),
                'fecha_movimiento' => now(),
            ]);
        });

        return back()->with(
            'success',
            "Alistamiento Interno iniciado para {$vehiculo->id_vehiculo}. El vehículo quedó bloqueado temporalmente para Alistamiento Externo.",
        );
    }

    public function liberar(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        DB::transaction(function () use ($vehiculo): void {
            $orden = AlistamientoInternoOrden::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->where('modulo', AlistamientoInternoOrden::MODULO_INTERNO)
                ->where('estado', AlistamientoInternoOrden::ESTADO_EN_PROCESO)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($orden === null) {
                throw ValidationException::withMessages([
                    'vehiculo' => "El vehículo {$vehiculo->id_vehiculo} no tiene una orden interna en proceso para liberar.",
                ]);
            }

            $orden->update([
                'estado' => AlistamientoInternoOrden::ESTADO_PENDIENTE,
            ]);
        });

        return back()->with(
            'success',
            "Vehículo {$vehiculo->id_vehiculo} pausado/liberado en Alistamiento Interno.",
        );
    }

    public function completar(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $validated = $request->validate([
            'areas_ejecutar' => ['nullable', 'array'],
            'areas_ejecutar.*' => ['required', 'string', 'max:50'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $vehiculo, $validated): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $orden = AlistamientoInternoOrden::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->where('modulo', AlistamientoInternoOrden::MODULO_INTERNO)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($orden === null || $orden->estado !== AlistamientoInternoOrden::ESTADO_EN_PROCESO) {
                throw ValidationException::withMessages([
                    'vehiculo' => "Debes iniciar primero el Alistamiento Interno de {$vehiculoBloqueado->id_vehiculo} antes de marcarlo como completado.",
                ]);
            }

            $observaciones = array_key_exists('observaciones', $validated) && trim((string) ($validated['observaciones'] ?? '')) !== ''
                ? trim((string) $validated['observaciones'])
                : $orden->observaciones;

            $datosUpdate = [
                'estado' => AlistamientoInternoOrden::ESTADO_COMPLETADO,
                'observaciones' => $observaciones,
                'user_id' => $request->user()->id,
                'completado_at' => now(),
            ];

            if (array_key_exists('areas_ejecutar', $validated) && is_array($validated['areas_ejecutar'])) {
                $ordenTrabajo = $this->resolverOrdenTrabajoDesdeEtapa1(
                    $vehiculoBloqueado->id_vehiculo,
                    $validated['areas_ejecutar'],
                    $orden,
                );
                $datosUpdate['detalle_orden_trabajo'] = $ordenTrabajo;
                $datosUpdate['minutos_estimados'] = (int) $ordenTrabajo['total_minutos'];
            }

            $orden->update($datosUpdate);

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Cierre Alistamiento Interno']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $request->user()->id,
                'descripcion' => sprintf(
                    'Alistamiento Interno completado por %s (%d min ejecutados).',
                    $request->user()->name,
                    (int) $orden->minutos_estimados,
                ),
                'fecha_movimiento' => now(),
            ]);
        });

        return back()->with(
            'success',
            "Alistamiento Interno completado para {$vehiculo->id_vehiculo}. Unidad liberada para Alistamiento Externo / exhibición.",
        );
    }

    public function actualizarActividad(Request $request, AlistamientoInternoActividad $actividad): RedirectResponse
    {
        abort_unless(
            $actividad->modulo === AlistamientoInternoActividad::MODULO_INTERNO,
            403,
            'Esta actividad no pertenece al catálogo de Alistamiento Interno.',
        );

        $validated = $request->validate([
            'minutos_estandar' => ['required', 'integer', 'min:5', 'max:480'],
        ], [
            'minutos_estandar.required' => 'Ingresa los minutos estándar del nivel.',
            'minutos_estandar.min' => 'El tiempo mínimo por nivel es de 5 minutos.',
            'minutos_estandar.max' => 'El tiempo máximo por nivel no puede superar 480 minutos (8h).',
        ]);

        DB::transaction(function () use ($actividad, $validated): void {
            $actividad->update([
                'minutos_estandar' => (int) $validated['minutos_estandar'],
            ]);

            $ordenesPendientes = AlistamientoInternoOrden::query()
                ->where('modulo', AlistamientoInternoOrden::MODULO_INTERNO)
                ->where('estado', AlistamientoInternoOrden::ESTADO_PENDIENTE)
                ->lockForUpdate()
                ->get();

            foreach ($ordenesPendientes as $orden) {
                try {
                    $recalculado = $this->resolverOrdenTrabajoDesdeEtapa1(
                        (string) $orden->id_vehiculo,
                        null,
                        $orden,
                    );
                    $orden->update([
                        'detalle_orden_trabajo' => $recalculado,
                        'minutos_estimados' => (int) $recalculado['total_minutos'],
                    ]);
                } catch (ValidationException) {
                    // Si el vehículo no tiene actividades definidas en Etapa 1, omitir recálculo
                }
            }
        });

        return back()->with(
            'success',
            "Tiempo estándar actualizado para «{$actividad->nombre}» ({$validated['minutos_estandar']} min).",
        );
    }

    /**
     * Construye la cola estrictamente ordenada por cascada (P1 -> P2 -> P3) para Alistamiento Interno.
     *
     * @return array{
     *     cola: list<array<string, mixed>>,
     *     resumen: array<string, mixed>
     * }
     */
    private function construirColaInterna(string $fechaSeleccionada): array
    {
        $vehiculos = Vehiculo::query()
            ->with([
                'marca:id_marca,nombre',
                'color:id_color,nombre',
                'clase:id_clase,nombre',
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
                    'p3_count' => 0,
                    'en_proceso_count' => 0,
                    'bloqueados_externo_count' => 0,
                    'nivel_activo_cascada' => 1,
                ],
            ];
        }

        $placas = $vehiculos->pluck('id_vehiculo')->values()->all();

        /** @var Collection<string, AlistamientoVehiculo> $alistamientosPorPlaca */
        $alistamientosPorPlaca = AlistamientoVehiculo::query()
            ->with('patioDestino:id_patio,nombre')
            ->whereIn('id_vehiculo', $placas)
            ->orderByDesc('id_alistamiento')
            ->get()
            ->unique('id_vehiculo')
            ->keyBy('id_vehiculo');

        $placasEnPintura = $this->obtenerPlacasEnProcesoPintura($placas);

        $ordenes = AlistamientoInternoOrden::query()
            ->with('responsable:id,name')
            ->whereIn('id_vehiculo', $placas)
            ->orderByDesc('id')
            ->get();

        /** @var Collection<string, AlistamientoInternoOrden> $ordenesInternas */
        $ordenesInternas = $ordenes
            ->where('modulo', AlistamientoInternoOrden::MODULO_INTERNO)
            ->unique('id_vehiculo')
            ->keyBy('id_vehiculo');

        /** @var Collection<string, AlistamientoInternoOrden> $ordenesExternas */
        $ordenesExternas = $ordenes
            ->where('modulo', AlistamientoInternoOrden::MODULO_EXTERNO)
            ->unique('id_vehiculo')
            ->keyBy('id_vehiculo');

        $candidatos = [];

        foreach ($vehiculos as $vehiculo) {
            $placa = (string) $vehiculo->id_vehiculo;
            $ordenInterna = $ordenesInternas->get($placa);

            if ($ordenInterna !== null && $ordenInterna->estado === AlistamientoInternoOrden::ESTADO_COMPLETADO) {
                continue;
            }

            $alistamiento = $alistamientosPorPlaca->get($placa);
            $patioActual = trim((string) ($vehiculo->patio?->nombre ?? ''));
            $patioDestinoEtapa4 = trim((string) ($alistamiento?->patioDestino?->nombre ?? ''));

            $tienePatioDefinitivoEtapa4 = $alistamiento !== null
                && ($alistamiento->patio_destino_id !== null || $alistamiento->estado === 'completado')
                && ! in_array($patioDestinoEtapa4, ['Alistamiento', 'Bodega 1', 'Bodega 2'], true)
                && ! ($alistamiento->patio_destino_id === null && in_array($patioActual, ['Alistamiento', 'Bodega 1', 'Bodega 2'], true));

            $estaEnBodega1o2 = in_array($patioActual, ['Bodega 1', 'Bodega 2'], true)
                || in_array($patioDestinoEtapa4, ['Bodega 1', 'Bodega 2'], true);

            $estaEnPintura = isset($placasEnPintura[$placa]);

            $prioridadNivel = null;
            $prioridadEtiqueta = '';
            $prioridadDetalle = '';

            if ($tienePatioDefinitivoEtapa4) {
                $prioridadNivel = 1;
                $prioridadEtiqueta = 'P1: Etapa 4';
                $prioridadDetalle = 'Patio definitivo asignado en Etapa 4: '.($patioDestinoEtapa4 !== '' ? $patioDestinoEtapa4 : ($patioActual ?: 'Asignado'));
            } elseif ($estaEnBodega1o2) {
                $prioridadNivel = 2;
                $prioridadEtiqueta = 'P2: Bodega 1/2';
                $prioridadDetalle = 'Ubicado en '.($patioActual !== '' ? $patioActual : $patioDestinoEtapa4);
            } elseif ($estaEnPintura) {
                $prioridadNivel = 3;
                $prioridadEtiqueta = 'P3: En Pintura';
                $prioridadDetalle = $placasEnPintura[$placa];
            } elseif ($ordenInterna !== null && $ordenInterna->estado === AlistamientoInternoOrden::ESTADO_EN_PROCESO) {
                $prioridadNivel = 3;
                $prioridadEtiqueta = 'P3: En Pintura';
                $prioridadDetalle = 'Orden interna ya iniciada en curso';
            }

            if ($prioridadNivel === null) {
                continue;
            }

            $ordenExterna = $ordenesExternas->get($placa);
            $ocupadoEnExterno = $ordenExterna !== null
                && $ordenExterna->estado === AlistamientoInternoOrden::ESTADO_EN_PROCESO;

            $ordenTrabajoEtapa1Raw = $this->extraerOrdenTrabajoEtapa1($alistamiento);
            $ordenTrabajoEtapa1 = AlistamientoInternoActividad::normalizarOrdenTrabajoInterno($ordenTrabajoEtapa1Raw);
            $heredadaEtapa1 = ($ordenTrabajoEtapa1['definida'] ?? false) === true;

            $areasPermitidas = collect($ordenTrabajoEtapa1['items'] ?? [])
                ->pluck('area')
                ->values()
                ->all();

            $areasGuardadas = is_array($ordenInterna?->detalle_orden_trabajo['areas_ejecutar'] ?? null)
                ? array_values(array_intersect($areasPermitidas, array_map('strval', $ordenInterna->detalle_orden_trabajo['areas_ejecutar'])))
                : [];

            $areasEjecutar = $areasGuardadas !== [] ? $areasGuardadas : $areasPermitidas;
            $minutosAsignadosEtapa1 = (int) ($ordenTrabajoEtapa1['total_minutos'] ?? 0);
            $minutosSeleccionados = (int) collect($ordenTrabajoEtapa1['items'] ?? [])
                ->whereIn('area', $areasEjecutar)
                ->sum('minutos');

            $minutosEstimados = $ordenInterna !== null && $ordenInterna->estado === AlistamientoInternoOrden::ESTADO_EN_PROCESO
                ? (int) ($ordenInterna->minutos_estimados ?: $minutosSeleccionados)
                : $minutosSeleccionados;

            $rutaImagen = $vehiculo->imagenPrincipal?->ruta_imagen;
            $imagenUrl = is_string($rutaImagen) && trim($rutaImagen) !== ''
                ? (str_starts_with($rutaImagen, 'http://') || str_starts_with($rutaImagen, 'https://')
                    ? $rutaImagen
                    : Storage::disk('public')->url($rutaImagen))
                : null;

            $estadoOrden = $ordenInterna?->estado ?? AlistamientoInternoOrden::ESTADO_PENDIENTE;

            $candidatos[] = [
                'orden_id' => $ordenInterna?->id,
                'id_vehiculo' => $placa,
                'placa' => $placa,
                'marca' => $vehiculo->marca?->nombre ?? 'Sin marca',
                'modelo' => $vehiculo->modelo ?? 'Sin modelo',
                'anio' => $vehiculo->anio,
                'color' => $vehiculo->color?->nombre ?? 'Sin color',
                'clase' => $vehiculo->clase?->nombre ?? 'Sin clase',
                'patio' => $patioActual !== '' ? $patioActual : ($patioDestinoEtapa4 ?: 'Sin patio'),
                'estado_vehiculo' => $vehiculo->estado?->nombre ?? 'En Alistamiento',
                'imagen_url' => $imagenUrl,
                'prioridad_nivel' => $prioridadNivel,
                'prioridad_badge' => $prioridadEtiqueta,
                'prioridad_detalle' => $prioridadDetalle,
                'estado_orden' => $estadoOrden,
                'fecha_planificada' => $ordenInterna?->fecha_planificada?->format('Y-m-d'),
                'planificado_para_fecha_vista' => $ordenInterna?->fecha_planificada?->format('Y-m-d') === $fechaSeleccionada,
                'minutos_asignados_etapa1' => $minutosAsignadosEtapa1,
                'minutos_estimados' => $minutosEstimados,
                'orden_trabajo' => $ordenTrabajoEtapa1,
                'areas_ejecutar' => $areasEjecutar,
                'heredada_etapa1' => $heredadaEtapa1,
                'observaciones' => $ordenInterna?->observaciones ?? '',
                'responsable_nombre' => $ordenInterna?->responsable?->name,
                'ocupado_otro_modulo' => $ocupadoEnExterno,
                'badge_bloqueo' => $ocupadoEnExterno ? 'En Alistamiento Externo' : null,
            ];
        }

        // Determinar nivel activo de la cascada estricta:
        // Si hay P1 pendientes (y no bloqueados en Externo) -> nivel 1.
        // Si no hay P1 pendientes disponibles, pero hay P2 pendientes disponibles -> nivel 2.
        // Si no hay P1 ni P2 pendientes disponibles -> nivel 3.
        $p1PendientesDisponibles = collect($candidatos)
            ->where('prioridad_nivel', 1)
            ->where('estado_orden', AlistamientoInternoOrden::ESTADO_PENDIENTE)
            ->where('ocupado_otro_modulo', false)
            ->count();

        $p2PendientesDisponibles = collect($candidatos)
            ->where('prioridad_nivel', 2)
            ->where('estado_orden', AlistamientoInternoOrden::ESTADO_PENDIENTE)
            ->where('ocupado_otro_modulo', false)
            ->count();

        $nivelActivoCascada = $p1PendientesDisponibles > 0
            ? 1
            : ($p2PendientesDisponibles > 0 ? 2 : 3);

        foreach ($candidatos as &$item) {
            $item['bloqueado_por_cascada'] = $item['estado_orden'] === AlistamientoInternoOrden::ESTADO_PENDIENTE
                && ! $item['ocupado_otro_modulo']
                && $item['prioridad_nivel'] > $nivelActivoCascada;
        }
        unset($item);

        // Ordenar estrictamente por cascada: P1 -> P2 -> P3 (dentro de cada nivel: en_proceso primero, luego disponibles, luego bloqueados)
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
                'p3_count' => collect($candidatos)->where('prioridad_nivel', 3)->count(),
                'en_proceso_count' => collect($candidatos)->where('estado_orden', AlistamientoInternoOrden::ESTADO_EN_PROCESO)->count(),
                'bloqueados_externo_count' => collect($candidatos)->where('ocupado_otro_modulo', true)->count(),
                'nivel_activo_cascada' => $nivelActivoCascada,
            ],
        ];
    }

    /**
     * Detecta vehículos actualmente en proceso de Pintura desde Alistamiento sin modificar tablas externas.
     *
     * @param  list<string>  $placas
     * @return array<string, string>
     */
    private function obtenerPlacasEnProcesoPintura(array $placas): array
    {
        if ($placas === []) {
            return [];
        }

        $resultado = [];

        if (Schema::hasTable('alistamiento_preparacion_servicios')) {
            $serviciosPintura = AlistamientoPreparacionServicio::query()
                ->whereIn('id_vehiculo', $placas)
                ->where('tipo_servicio', 'pintura')
                ->whereIn('estado', ['pendiente', 'en_proceso', 'en_gestion'])
                ->get(['id_vehiculo', 'descripcion_trabajo']);

            foreach ($serviciosPintura as $srv) {
                $detalle = trim((string) ($srv->descripcion_trabajo ?? ''));
                $resultado[(string) $srv->id_vehiculo] = $detalle !== ''
                    ? "En Pintura (Etapa 2): {$detalle}"
                    : 'En proceso de Pintura desde Alistamiento (Etapa 2)';
            }
        }

        if (Schema::hasTable('solicitudes_compra_alistamiento')) {
            $solicitudesPintura = SolicitudCompraAlistamiento::query()
                ->whereIn('id_vehiculo', $placas)
                ->whereIn('estado', ['pendiente', 'en_gestion'])
                ->where(static function ($q): void {
                    $q->where('tipo_orden', 'pintura')
                        ->orWhereRaw('LOWER(COALESCE(categoria_item, \'\')) LIKE ?', ['%pintura%']);
                })
                ->get(['id_vehiculo', 'observaciones']);

            foreach ($solicitudesPintura as $sol) {
                $placa = (string) $sol->id_vehiculo;
                if (! isset($resultado[$placa])) {
                    $obs = trim((string) ($sol->observaciones ?? ''));
                    $resultado[$placa] = $obs !== ''
                        ? "Servicio de Pintura activo: {$obs}"
                        : 'Solicitud de Pintura activa en Alistamiento';
                }
            }
        }

        return $resultado;
    }

    /**
     * @return array<string, mixed>
     */
    private function extraerOrdenTrabajoEtapa1(?AlistamientoVehiculo $alistamiento): array
    {
        if ($alistamiento === null) {
            return [];
        }

        if (is_array($alistamiento->orden_trabajo_interno) && $alistamiento->orden_trabajo_interno !== []) {
            return $alistamiento->orden_trabajo_interno;
        }

        $inspeccion = is_array($alistamiento->inspeccion_etapa1) ? $alistamiento->inspeccion_etapa1 : [];

        return is_array($inspeccion['orden_trabajo_interno'] ?? null)
            ? $inspeccion['orden_trabajo_interno']
            : [];
    }

    /**
     * Resuelve y valida estrictamente las actividades a ejecutar contra la Orden de Trabajo definida en Etapa 1.
     *
     * @param  list<string>|null  $areasEjecutarEntrada
     * @return array{
     *     niveles: array<string, int|null>,
     *     items: list<array<string, mixed>>,
     *     areas_ejecutar: list<string>,
     *     items_ejecutados: list<array<string, mixed>>,
     *     total_minutos_asignados: int,
     *     total_minutos: int,
     *     definida: bool
     * }
     */
    private function resolverOrdenTrabajoDesdeEtapa1(
        string $idVehiculo,
        ?array $areasEjecutarEntrada,
        ?AlistamientoInternoOrden $ordenExistente,
    ): array {
        $alistamiento = AlistamientoVehiculo::query()
            ->where('id_vehiculo', $idVehiculo)
            ->orderByDesc('id_alistamiento')
            ->first();

        $ordenEtapa1 = AlistamientoInternoActividad::normalizarOrdenTrabajoInterno(
            $this->extraerOrdenTrabajoEtapa1($alistamiento),
        );

        if (($ordenEtapa1['definida'] ?? false) !== true || ($ordenEtapa1['items'] ?? []) === []) {
            throw ValidationException::withMessages([
                'areas_ejecutar' => "El vehículo {$idVehiculo} no tiene actividades asignadas en la Orden de Trabajo de Etapa 1. Debe configurarse primero en Alistamiento (Etapa 1).",
            ]);
        }

        $itemsPorArea = [];
        foreach ($ordenEtapa1['items'] as $item) {
            $itemsPorArea[(string) $item['area']] = $item;
        }
        $areasPermitidas = array_keys($itemsPorArea);

        if ($areasEjecutarEntrada !== null) {
            $areasLimpias = array_values(array_unique(array_filter(array_map(
                static fn (mixed $v): string => trim((string) $v),
                $areasEjecutarEntrada,
            ))));

            foreach ($areasLimpias as $areaSolicitada) {
                if (! isset($itemsPorArea[$areaSolicitada])) {
                    throw ValidationException::withMessages([
                        'areas_ejecutar' => "La actividad «{$areaSolicitada}» no está asignada en la Orden de Trabajo de Etapa 1 para {$idVehiculo}.",
                    ]);
                }
            }

            if ($areasLimpias === []) {
                throw ValidationException::withMessages([
                    'areas_ejecutar' => 'Debes seleccionar al menos una actividad asignada en Etapa 1 para planificar o ejecutar.',
                ]);
            }

            $areasSeleccionadas = $areasLimpias;
        } elseif (
            $ordenExistente !== null
            && is_array($ordenExistente->detalle_orden_trabajo['areas_ejecutar'] ?? null)
        ) {
            $previas = array_values(array_intersect(
                $areasPermitidas,
                array_map('strval', $ordenExistente->detalle_orden_trabajo['areas_ejecutar']),
            ));
            $areasSeleccionadas = $previas !== [] ? $previas : $areasPermitidas;
        } else {
            $areasSeleccionadas = $areasPermitidas;
        }

        $itemsEjecutados = [];
        $totalMinutosEjecucion = 0;
        foreach ($areasPermitidas as $area) {
            if (in_array($area, $areasSeleccionadas, true)) {
                $itemsEjecutados[] = $itemsPorArea[$area];
                $totalMinutosEjecucion += (int) $itemsPorArea[$area]['minutos'];
            }
        }

        return [
            'niveles' => $ordenEtapa1['niveles'],
            'items' => $ordenEtapa1['items'],
            'areas_ejecutar' => $areasSeleccionadas,
            'items_ejecutados' => $itemsEjecutados,
            'total_minutos_asignados' => (int) $ordenEtapa1['total_minutos'],
            'total_minutos' => $totalMinutosEjecucion,
            'definida' => true,
        ];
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

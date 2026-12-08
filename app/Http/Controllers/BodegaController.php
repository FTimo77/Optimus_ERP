<?php

namespace App\Http\Controllers;

use App\Models\BodegaElemento;
use App\Models\BodegaKardex;
use App\Models\BodegaSolicitudRecepcion;
use App\Models\Vehiculo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BodegaController extends Controller
{
    public function index(Request $request): Response
    {
        $solicitudes = BodegaSolicitudRecepcion::query()
            ->with([
                'vehiculo.marca:id_marca,nombre',
                'vehiculo.color:id_color,nombre',
                'conductor:id,name',
                'bodeguero:id,name',
            ])
            ->orderByRaw("CASE estado WHEN 'pendiente' THEN 1 WHEN 'recibido_parcial' THEN 2 WHEN 'recibido_completo' THEN 3 ELSE 4 END ASC")
            ->orderByDesc('created_at')
            ->limit(100)
            ->get()
            ->map(static fn (BodegaSolicitudRecepcion $sol): array => [
                'id' => $sol->id,
                'id_vehiculo' => $sol->id_vehiculo,
                'orden_alistamiento_id' => $sol->orden_alistamiento_id,
                'marca' => $sol->vehiculo?->marca?->nombre ?? 'Sin marca',
                'modelo' => $sol->vehiculo?->modelo ?? 'Sin modelo',
                'anio' => $sol->vehiculo?->anio,
                'color' => $sol->vehiculo?->color?->nombre ?? '',
                'conductor_nombre' => $sol->conductor?->name ?? 'Conductor',
                'bodeguero_nombre' => $sol->bodeguero?->name,
                'estado' => $sol->estado,
                'items_reportados' => is_array($sol->items_reportados) ? $sol->items_reportados : [],
                'observaciones_conductor' => $sol->observaciones_conductor ?? '',
                'observaciones_bodega' => $sol->observaciones_bodega ?? '',
                'fecha_solicitud' => $sol->created_at?->format('d/m/Y H:i'),
                'fecha_recepcion' => $sol->fecha_recepcion?->format('d/m/Y H:i'),
            ])
            ->values();

        $elementos = BodegaElemento::query()
            ->with([
                'vehiculo.marca:id_marca,nombre',
                'vehiculo.estado:id_estado,nombre',
            ])
            ->orderByDesc('en_custodia')
            ->orderByDesc('created_at')
            ->get()
            ->map(static fn (BodegaElemento $el): array => [
                'id' => $el->id,
                'id_vehiculo' => $el->id_vehiculo,
                'marca' => $el->vehiculo?->marca?->nombre ?? 'Sin marca',
                'modelo' => $el->vehiculo?->modelo ?? 'Sin modelo',
                'anio' => $el->vehiculo?->anio,
                'estado_vehiculo' => $el->vehiculo?->estado?->nombre ?? '',
                'solicitud_recepcion_id' => $el->solicitud_recepcion_id,
                'codigo_interno' => $el->codigo_interno ?? '',
                'nombre' => $el->nombre,
                'categoria' => $el->categoria,
                'cantidad' => $el->cantidad,
                'estado_fisico' => $el->estado_fisico,
                'ubicacion_bodega' => $el->ubicacion_bodega ?? '',
                'en_custodia' => $el->en_custodia,
                'observaciones' => $el->observaciones ?? '',
                'created_at' => $el->created_at?->format('d/m/Y H:i'),
            ])
            ->values();

        $kardex = BodegaKardex::query()
            ->with([
                'elemento:id,nombre,codigo_interno',
                'vehiculo.marca:id_marca,nombre',
                'usuario:id,name',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(150)
            ->get()
            ->map(static fn (BodegaKardex $mov): array => [
                'id' => $mov->id,
                'fecha' => $mov->created_at?->format('d/m/Y H:i'),
                'id_vehiculo' => $mov->id_vehiculo,
                'vehiculo_label' => trim(($mov->vehiculo?->marca?->nombre ?? '').' '.($mov->vehiculo?->modelo ?? '')),
                'elemento_nombre' => $mov->elemento?->nombre ?? 'Elemento',
                'codigo_interno' => $mov->elemento?->codigo_interno ?? '',
                'tipo_movimiento' => $mov->tipo_movimiento,
                'cantidad' => $mov->cantidad,
                'stock_anterior' => $mov->stock_anterior,
                'stock_nuevo' => $mov->stock_nuevo,
                'usuario_nombre' => $mov->usuario?->name ?? 'Sistema',
                'motivo' => $mov->motivo,
            ])
            ->values();

        $vehiculosCatalogo = Vehiculo::query()
            ->with('marca:id_marca,nombre')
            ->orderBy('id_vehiculo')
            ->get(['id_vehiculo', 'id_marca', 'modelo', 'anio'])
            ->map(static fn (Vehiculo $v): array => [
                'id_vehiculo' => $v->id_vehiculo,
                'label' => trim($v->id_vehiculo.' — '.($v->marca?->nombre ?? '').' '.$v->modelo.($v->anio ? " ({$v->anio})" : '')),
            ])
            ->values();

        return Inertia::render('Bodega/Index', [
            'solicitudes' => $solicitudes,
            'elementos' => $elementos,
            'kardex' => $kardex,
            'vehiculosCatalogo' => $vehiculosCatalogo,
            'estadosFisicos' => BodegaElemento::ESTADOS_FISICOS,
            'resumen' => [
                'solicitudes_pendientes' => $solicitudes->where('estado', 'pendiente')->count(),
                'en_custodia' => $elementos->where('en_custodia', true)->count(),
                'despachados' => $elementos->where('en_custodia', false)->count(),
                'movimientos_kardex' => $kardex->count(),
            ],
            'success' => session('success'),
        ]);
    }

    public function recibirSolicitud(Request $request, BodegaSolicitudRecepcion $solicitud): RedirectResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.recibido' => ['required', 'boolean'],
            'items.*.nombre' => ['required', 'string', 'max:120'],
            'items.*.categoria' => ['nullable', 'string', 'max:80'],
            'items.*.cantidad' => ['required', 'integer', 'min:1', 'max:100'],
            'items.*.estado_fisico' => ['required', 'string', Rule::in(BodegaElemento::ESTADOS_FISICOS)],
            'items.*.ubicacion_bodega' => ['nullable', 'string', 'max:100'],
            'items.*.codigo_interno' => ['nullable', 'string', 'max:50'],
            'items.*.observaciones' => ['nullable', 'string', 'max:500'],
            'observaciones_bodega' => ['nullable', 'string', 'max:1000'],
        ]);

        $usuario = $request->user();
        $creadosCount = 0;

        DB::transaction(function () use ($solicitud, $validated, $usuario, &$creadosCount): void {
            $solBloqueada = BodegaSolicitudRecepcion::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($solBloqueada->estado !== 'pendiente') {
                throw ValidationException::withMessages([
                    'solicitud' => 'Esta solicitud ya fue procesada anteriormente.',
                ]);
            }

            $totalItems = count($validated['items']);
            $recibidos = 0;

            foreach ($validated['items'] as $item) {
                if (! (bool) $item['recibido']) {
                    continue;
                }

                $recibidos++;
                $cantidad = (int) $item['cantidad'];

                $elemento = BodegaElemento::query()->create([
                    'id_vehiculo' => $solBloqueada->id_vehiculo,
                    'solicitud_recepcion_id' => $solBloqueada->id,
                    'codigo_interno' => isset($item['codigo_interno']) && trim((string) $item['codigo_interno']) !== ''
                        ? trim((string) $item['codigo_interno'])
                        : null,
                    'nombre' => trim((string) $item['nombre']),
                    'categoria' => isset($item['categoria']) && trim((string) $item['categoria']) !== ''
                        ? trim((string) $item['categoria'])
                        : 'Herramienta Vehicular',
                    'cantidad' => $cantidad,
                    'estado_fisico' => (string) $item['estado_fisico'],
                    'ubicacion_bodega' => isset($item['ubicacion_bodega']) && trim((string) $item['ubicacion_bodega']) !== ''
                        ? trim((string) $item['ubicacion_bodega'])
                        : null,
                    'en_custodia' => true,
                    'observaciones' => isset($item['observaciones']) && trim((string) $item['observaciones']) !== ''
                        ? trim((string) $item['observaciones'])
                        : null,
                ]);

                BodegaKardex::query()->create([
                    'bodega_elemento_id' => $elemento->id,
                    'id_vehiculo' => $solBloqueada->id_vehiculo,
                    'user_id' => $usuario->id,
                    'tipo_movimiento' => 'Ingreso por Recepción',
                    'cantidad' => $cantidad,
                    'stock_anterior' => 0,
                    'stock_nuevo' => $cantidad,
                    'motivo' => sprintf(
                        'Recepción desde Conductor (Solicitud #%d) — Estado físico: %s%s',
                        $solBloqueada->id,
                        $elemento->estado_fisico,
                        $elemento->ubicacion_bodega ? " · Ubicación: {$elemento->ubicacion_bodega}" : '',
                    ),
                ]);
            }

            $creadosCount = $recibidos;

            $estadoFinal = match (true) {
                $recibidos === 0 => 'rechazado',
                $recibidos === $totalItems => 'recibido_completo',
                default => 'recibido_parcial',
            };

            $solBloqueada->update([
                'bodeguero_user_id' => $usuario->id,
                'estado' => $estadoFinal,
                'observaciones_bodega' => isset($validated['observaciones_bodega']) && trim((string) $validated['observaciones_bodega']) !== ''
                    ? trim((string) $validated['observaciones_bodega'])
                    : null,
                'fecha_recepcion' => now(),
            ]);
        });

        $mensaje = $creadosCount > 0
            ? "Recepción confirmada para {$solicitud->id_vehiculo}: {$creadosCount} herramienta(s) ingresada(s) al inventario y Kardex de Bodega."
            : "Solicitud de {$solicitud->id_vehiculo} marcada como rechazada (sin ítems recibidos).";

        return back()->with('success', $mensaje);
    }

    public function storeElemento(Request $request): RedirectResponse
    {
        $placaNormalizada = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) $request->input('id_vehiculo', '')) ?? '');
        if (preg_match('/^[A-Z]{3}\d{3}$/', $placaNormalizada) === 1) {
            $placaNormalizada = substr($placaNormalizada, 0, 3).'0'.substr($placaNormalizada, 3);
        }
        $request->merge(['id_vehiculo' => $placaNormalizada]);

        $validated = $request->validate([
            'id_vehiculo' => ['required', 'string', 'max:20', 'exists:vehiculos,id_vehiculo'],
            'nombre' => ['required', 'string', 'max:120'],
            'categoria' => ['nullable', 'string', 'max:80'],
            'cantidad' => ['required', 'integer', 'min:1', 'max:100'],
            'estado_fisico' => ['required', 'string', Rule::in(BodegaElemento::ESTADOS_FISICOS)],
            'ubicacion_bodega' => ['nullable', 'string', 'max:100'],
            'codigo_interno' => ['nullable', 'string', 'max:50'],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ], [
            'id_vehiculo.exists' => 'La placa ingresada no existe en el inventario de vehículos.',
        ]);

        $usuario = $request->user();

        DB::transaction(function () use ($validated, $usuario): void {
            $cantidad = (int) $validated['cantidad'];

            $elemento = BodegaElemento::query()->create([
                'id_vehiculo' => $validated['id_vehiculo'],
                'codigo_interno' => isset($validated['codigo_interno']) && trim((string) $validated['codigo_interno']) !== ''
                    ? trim((string) $validated['codigo_interno'])
                    : null,
                'nombre' => trim((string) $validated['nombre']),
                'categoria' => isset($validated['categoria']) && trim((string) $validated['categoria']) !== ''
                    ? trim((string) $validated['categoria'])
                    : 'Herramienta Vehicular',
                'cantidad' => $cantidad,
                'estado_fisico' => $validated['estado_fisico'],
                'ubicacion_bodega' => isset($validated['ubicacion_bodega']) && trim((string) $validated['ubicacion_bodega']) !== ''
                    ? trim((string) $validated['ubicacion_bodega'])
                    : null,
                'en_custodia' => true,
                'observaciones' => isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
                    ? trim((string) $validated['observaciones'])
                    : null,
            ]);

            BodegaKardex::query()->create([
                'bodega_elemento_id' => $elemento->id,
                'id_vehiculo' => $elemento->id_vehiculo,
                'user_id' => $usuario->id,
                'tipo_movimiento' => 'Ingreso Manual',
                'cantidad' => $cantidad,
                'stock_anterior' => 0,
                'stock_nuevo' => $cantidad,
                'motivo' => $elemento->observaciones ?: "Ingreso manual en Bodega — Estado: {$elemento->estado_fisico}",
            ]);
        });

        return back()->with('success', "Herramienta «{$validated['nombre']}» registrada en Bodega para {$validated['id_vehiculo']}.");
    }

    public function despacharElemento(Request $request, BodegaElemento $elemento): RedirectResponse
    {
        $validated = $request->validate([
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        $usuario = $request->user();

        DB::transaction(function () use ($elemento, $validated, $usuario): void {
            $elBloqueado = BodegaElemento::query()
                ->whereKey($elemento->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $elBloqueado->en_custodia) {
                throw ValidationException::withMessages([
                    'elemento' => 'Esta herramienta ya fue despachada / devuelta al vehículo.',
                ]);
            }

            $stockAnterior = $elBloqueado->cantidad;

            $elBloqueado->update([
                'en_custodia' => false,
                'ubicacion_actual' => 'En Vehículo / Patio',
            ]);

            $motivo = isset($validated['motivo']) && trim((string) $validated['motivo']) !== ''
                ? trim((string) $validated['motivo'])
                : 'Devolución / despacho de herramienta al vehículo.';

            BodegaKardex::query()->create([
                'bodega_elemento_id' => $elBloqueado->id,
                'id_vehiculo' => $elBloqueado->id_vehiculo,
                'user_id' => $usuario->id,
                'tipo_movimiento' => 'Asignación a Vehículo / Despacho',
                'cantidad' => $stockAnterior,
                'stock_anterior' => $stockAnterior,
                'stock_nuevo' => 0,
                'motivo' => $motivo,
            ]);
        });

        return back()->with('success', "«{$elemento->nombre}» despachado de vuelta al vehículo {$elemento->id_vehiculo} y registrado en Kardex.");
    }
}

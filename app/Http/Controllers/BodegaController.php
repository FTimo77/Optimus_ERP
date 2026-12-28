<?php

namespace App\Http\Controllers;

use App\Models\BodegaElemento;
use App\Models\BodegaKardex;
use App\Models\BodegaSolicitudRecepcion;
use App\Models\Movimientos_vehiculo;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_movimiento;
use App\Models\Vehiculo;
use App\Services\NotificacionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BodegaController extends Controller
{
    public function index(Request $request): Response
    {
        SolicitudCompraAlistamiento::sincronizarRepuestosVehiculosVendidos($request->user());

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

        $recepcionesCompra = (Schema::hasTable('solicitudes_compra_alistamiento')
            && Schema::hasColumn('solicitudes_compra_alistamiento', 'pendiente_recepcion_bodega'))
            ? SolicitudCompraAlistamiento::query()
                ->with([
                    'vehiculo.marca:id_marca,nombre',
                    'vehiculo.color:id_color,nombre',
                    'proveedor:id_proveedor,nombre',
                    'saldadoPor:id,name',
                    'recibidoBodegaPor:id,name',
                ])
                ->where('categoria_solicitud', SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA)
                ->when(
                    Schema::hasColumn('solicitudes_compra_alistamiento', 'desvinculado_logico'),
                    static fn ($q) => $q->where('desvinculado_logico', false),
                )
                ->where(static function ($q): void {
                    $q->where('pendiente_recepcion_bodega', true)
                        ->orWhere('recibido_bodega', true);
                })
                ->orderByDesc('pendiente_recepcion_bodega')
                ->orderByDesc('fecha_saldado')
                ->limit(100)
                ->get()
                ->map(static function (SolicitudCompraAlistamiento $sol): array {
                    $itemsFaltantes = is_array($sol->items_faltantes) ? $sol->items_faltantes : [];
                    $itemNombre = trim((string) ($itemsFaltantes[0]['item'] ?? ''))
                        ?: ($sol->categoria_item ?: "Repuesto #{$sol->id}");
                    $cantidad = max(1, (int) ($itemsFaltantes[0]['cantidad'] ?? 1));
                    $placa = $sol->vehiculo?->id_vehiculo ?? $sol->placa_referencia ?? "SOL-{$sol->id}";

                    return [
                        'id' => $sol->id,
                        'id_vehiculo' => $placa,
                        'marca' => $sol->vehiculo?->marca?->nombre ?? 'Sin marca',
                        'modelo' => $sol->vehiculo?->modelo ?? 'Sin modelo',
                        'anio' => $sol->vehiculo?->anio,
                        'color' => $sol->vehiculo?->color?->nombre ?? '',
                        'item_nombre' => $itemNombre,
                        'categoria_item' => $sol->categoria_item ?: 'Repuesto / Herramienta',
                        'cantidad' => $cantidad,
                        'proveedor_nombre' => $sol->proveedor?->nombre ?? 'Proveedor registrado',
                        'numero_factura' => $sol->numero_factura,
                        'monto_final' => $sol->monto_final !== null ? (float) $sol->monto_final : null,
                        'comprado_por' => $sol->saldadoPor?->name ?? 'Compras',
                        'fecha_compra' => $sol->fecha_saldado?->format('d/m/Y H:i'),
                        'pendiente_recepcion_bodega' => (bool) $sol->pendiente_recepcion_bodega,
                        'recibido_bodega' => (bool) $sol->recibido_bodega,
                        'recibido_bodega_por' => $sol->recibidoBodegaPor?->name,
                        'recibido_bodega_at' => $sol->recibido_bodega_at?->format('d/m/Y H:i'),
                        'observacion_bodega' => $sol->observacion_bodega ?? '',
                    ];
                })
                ->values()
            : collect();

        $stockPermanente = (Schema::hasTable('solicitudes_compra_alistamiento')
            && Schema::hasColumn('solicitudes_compra_alistamiento', 'disponible_bodega_permanente'))
            ? SolicitudCompraAlistamiento::query()
                ->with('vehiculo.marca:id_marca,nombre')
                ->where('disponible_bodega_permanente', true)
                ->orderByDesc('desvinculado_at')
                ->get()
                ->map(static function (SolicitudCompraAlistamiento $sol): array {
                    $itemsFaltantes = is_array($sol->items_faltantes) ? $sol->items_faltantes : [];
                    $descripcion = trim((string) ($itemsFaltantes[0]['item'] ?? ''))
                        ?: ($sol->categoria_item ?: "Repuesto #{$sol->id}");
                    $modeloRef = trim((string) ($sol->modelo_referencia ?: trim(implode(' ', array_filter([
                        $sol->vehiculo?->marca?->nombre,
                        $sol->vehiculo?->modelo,
                    ])))));

                    return [
                        'id' => $sol->id,
                        'descripcion' => $descripcion,
                        'categoria_item' => $sol->categoria_item ?: 'Repuesto / Herramienta',
                        'modelo_referencia' => $modeloRef !== '' ? $modeloRef : 'Sin modelo registrado',
                        'placa_origen' => $sol->id_vehiculo ?? $sol->placa_referencia ?? "SOL-{$sol->id}",
                        'motivo_desvinculacion' => $sol->motivo_desvinculacion ?: 'vehiculo_vendido',
                        'fecha_liberacion' => $sol->desvinculado_at?->format('d/m/Y H:i') ?? $sol->updated_at?->format('d/m/Y H:i'),
                        'estado_etiqueta' => 'Disponible para reasignar',
                    ];
                })
                ->values()
            : collect();

        return Inertia::render('Bodega/Index', [
            'solicitudes' => $solicitudes,
            'recepcionesPendientesCompra' => $recepcionesCompra,
            'stockPermanente' => $stockPermanente,
            'elementos' => $elementos,
            'kardex' => $kardex,
            'vehiculosCatalogo' => $vehiculosCatalogo,
            'estadosFisicos' => BodegaElemento::ESTADOS_FISICOS,
            'resumen' => [
                'solicitudes_pendientes' => $solicitudes->where('estado', 'pendiente')->count(),
                'recepciones_compra_pendientes' => $recepcionesCompra->where('pendiente_recepcion_bodega', true)->count(),
                'stock_permanente_count' => $stockPermanente->count(),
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

            $motivoIngreso = BodegaKardex::query()
                ->where('bodega_elemento_id', $elBloqueado->id)
                ->where('tipo_movimiento', 'Ingreso por Compra')
                ->value('motivo');
            if (is_string($motivoIngreso) && preg_match('/Solicitud #(\d+)/', $motivoIngreso, $m) === 1) {
                SolicitudCompraAlistamiento::query()
                    ->whereKey((int) $m[1])
                    ->where('desvinculado_logico', false)
                    ->update(['estado' => 'despachado']);
            }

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

    public function confirmarRecepcionCompra(Request $request, SolicitudCompraAlistamiento $solicitud): RedirectResponse
    {
        $validated = $request->validate([
            'ubicacion_bodega' => ['nullable', 'string', 'max:100'],
            'observacion_bodega' => ['nullable', 'string', 'max:1000'],
        ]);

        $usuario = $request->user();
        $placa = $solicitud->id_vehiculo ?? $solicitud->placa_referencia ?? "SOL-{$solicitud->id}";
        $nombreItemConfirmado = '';

        DB::transaction(function () use ($solicitud, $validated, $usuario, $placa, &$nombreItemConfirmado): void {
            $solBloqueada = SolicitudCompraAlistamiento::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((bool) $solBloqueada->recibido_bodega) {
                throw ValidationException::withMessages([
                    'solicitud' => 'Esta compra ya fue confirmada como recibida en Bodega.',
                ]);
            }

            if (! (bool) $solBloqueada->pendiente_recepcion_bodega) {
                throw ValidationException::withMessages([
                    'solicitud' => 'Esta solicitud no se encuentra pendiente de recepción en Bodega.',
                ]);
            }

            $itemsFaltantes = is_array($solBloqueada->items_faltantes) ? $solBloqueada->items_faltantes : [];
            $itemNombre = trim((string) ($itemsFaltantes[0]['item'] ?? ''))
                ?: ($solBloqueada->categoria_item ?: "Repuesto #{$solBloqueada->id}");
            $cantidad = max(1, (int) ($itemsFaltantes[0]['cantidad'] ?? 1));
            $nombreItemConfirmado = $itemNombre;

            $observacion = isset($validated['observacion_bodega']) && trim((string) $validated['observacion_bodega']) !== ''
                ? trim((string) $validated['observacion_bodega'])
                : null;
            $ubicacion = isset($validated['ubicacion_bodega']) && trim((string) $validated['ubicacion_bodega']) !== ''
                ? trim((string) $validated['ubicacion_bodega'])
                : null;
            $ahora = now();

            $solBloqueada->update([
                'pendiente_recepcion_bodega' => false,
                'recibido_bodega' => true,
                'recibido_bodega_at' => $ahora,
                'recibido_bodega_user_id' => $usuario->id,
                'observacion_bodega' => $observacion,
            ]);

            if ($solBloqueada->id_vehiculo !== null) {
                $elemento = BodegaElemento::query()->create([
                    'id_vehiculo' => $solBloqueada->id_vehiculo,
                    'codigo_interno' => null,
                    'nombre' => mb_substr($itemNombre, 0, 120),
                    'categoria' => $solBloqueada->categoria_item ?: 'Repuesto / Herramienta Comprada',
                    'cantidad' => $cantidad,
                    'estado_fisico' => 'Bueno',
                    'ubicacion_bodega' => $ubicacion,
                    'ubicacion_actual' => 'En Bodega',
                    'en_custodia' => true,
                    'observaciones' => $observacion ?? "Recibido desde Compras (Solicitud #{$solBloqueada->id}).",
                ]);

                BodegaKardex::query()->create([
                    'bodega_elemento_id' => $elemento->id,
                    'id_vehiculo' => $solBloqueada->id_vehiculo,
                    'user_id' => $usuario->id,
                    'tipo_movimiento' => 'Ingreso por Compra',
                    'cantidad' => $cantidad,
                    'stock_anterior' => 0,
                    'stock_nuevo' => $cantidad,
                    'motivo' => sprintf(
                        'Recepción física de compra (Solicitud #%d · Placa %s)%s',
                        $solBloqueada->id,
                        $placa,
                        $observacion ? " · Obs.: {$observacion}" : '',
                    ),
                ]);

                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Recepción en Bodega (Compra)']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $solBloqueada->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => sprintf(
                        'Recepción física confirmada en Bodega por %s · Ítem comprado: %s (x%d)%s.',
                        $usuario->name,
                        $itemNombre,
                        $cantidad,
                        $observacion ? " · Obs.: {$observacion}" : '',
                    ),
                    'fecha_movimiento' => $ahora,
                ]);
            }
        });

        NotificacionService::enviarARol(
            ['Alistamiento', 'Jefe de Alistamiento'],
            [
                'categoria' => 'bodega_recepcion',
                'prioridad' => 'media',
                'titulo' => "Repuesto recibido en Bodega ({$placa})",
                'mensaje' => "{$usuario->name} confirmó la recepción física en Bodega de «{$nombreItemConfirmado}» para el vehículo {$placa}.",
                'url_accion' => '/alistamiento',
                'referencia_placa' => $placa,
                'actor_nombre' => $usuario->name,
            ],
            $usuario->id,
        );

        return back()->with(
            'success',
            "Recepción física confirmada en Bodega para «{$nombreItemConfirmado}» (vehículo {$placa}).",
        );
    }
}

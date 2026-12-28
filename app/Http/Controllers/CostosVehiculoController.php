<?php

namespace App\Http\Controllers;

use App\Models\CostoVehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Proveedor;
use App\Models\RegistroPago;
use App\Models\Tipo_movimiento;
use App\Models\Vehiculo;
use App\Models\Venta;
use App\Services\ContabilidadService;
use App\Services\Costos\CostoVehiculoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class CostosVehiculoController extends Controller
{
    public function index(): Response
    {
        CostoVehiculoService::sincronizarDesdeModulosExternos();

        $vehiculos = Vehiculo::query()
            ->with([
                'marca:id_marca,nombre',
                'color:id_color,nombre',
                'estado:id_estado,nombre',
                'patio:id_patio,nombre',
            ])
            ->withCount('costos')
            ->orderByDesc('created_at')
            ->get();

        $placas = $vehiculos->pluck('id_vehiculo')->all();

        $ventasCerradasPorPlaca = $placas === []
            ? collect()
            : Venta::query()
                ->whereIn('id_vehiculo', $placas)
                ->whereIn('estado', CostoVehiculoService::ESTADOS_VENTA_CERRADA)
                ->orderByDesc('id_venta')
                ->get()
                ->unique('id_vehiculo')
                ->keyBy('id_vehiculo');

        $inversionAdquisiciones = 0.0;
        $totalGastosAlistamiento = 0.0;
        $costoTotalInvertido = 0.0;
        $utilidadTotal = 0.0;
        $vehiculosConPerdida = 0;

        $listado = $vehiculos->map(function (Vehiculo $v) use (
            $ventasCerradasPorPlaca,
            &$inversionAdquisiciones,
            &$totalGastosAlistamiento,
            &$costoTotalInvertido,
            &$utilidadTotal,
            &$vehiculosConPerdida,
        ): array {
            /** @var Venta|null $ventaCerrada */
            $ventaCerrada = $ventasCerradasPorPlaca->get($v->id_vehiculo);
            $metricas = CostoVehiculoService::calcularMetricas($v, $ventaCerrada);

            $inversionAdquisiciones += $metricas['costo_adquisicion'];
            $totalGastosAlistamiento += $metricas['gastos_acumulados'];
            $costoTotalInvertido += $metricas['costo_total_real'];
            if ($metricas['precio_venta'] > 0) {
                $utilidadTotal += $metricas['utilidad_neta'];
            }
            if ($metricas['utilidad_neta'] < 0 && $metricas['precio_venta'] > 0) {
                $vehiculosConPerdida++;
            }

            return [
                'placa' => $v->id_vehiculo,
                'marca' => $v->marca?->nombre ?? 'Sin marca',
                'modelo' => $v->modelo ?? '',
                'anio' => $v->anio,
                'color' => $v->color?->nombre ?? '',
                'estado' => $v->estado?->nombre ?? 'Sin estado',
                'patio' => $v->patio?->nombre ?? 'Sin patio',
                'cantidad_gastos' => (int) ($v->costos_count ?? 0),
                ...$metricas,
            ];
        })->values();

        return Inertia::render('CostosVehiculos/Index', [
            'vehiculos' => $listado,
            'kpis' => [
                'total_vehiculos' => $listado->count(),
                'inversion_adquisiciones' => round($inversionAdquisiciones, 2),
                'total_gastos_alistamiento' => round($totalGastosAlistamiento, 2),
                'costo_total_invertido' => round($costoTotalInvertido, 2),
                'utilidad_total' => round($utilidadTotal, 2),
                'vehiculos_con_perdida' => $vehiculosConPerdida,
            ],
            'success' => session('success'),
        ]);
    }

    public function show(Vehiculo $vehiculo): Response
    {
        CostoVehiculoService::sincronizarDesdeModulosExternos($vehiculo->id_vehiculo);

        $vehiculo->refresh();
        $vehiculo->load([
            'marca:id_marca,nombre',
            'color:id_color,nombre',
            'estado:id_estado,nombre',
            'patio:id_patio,nombre',
            'proveedor:id_proveedor,nombre',
        ]);

        $ventaCerrada = Venta::query()
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->whereIn('estado', CostoVehiculoService::ESTADOS_VENTA_CERRADA)
            ->orderByDesc('id_venta')
            ->first();

        $metricas = CostoVehiculoService::calcularMetricas($vehiculo, $ventaCerrada);

        $costos = CostoVehiculo::query()
            ->with([
                'usuario:id,name',
                'proveedor:id_proveedor,nombre',
            ])
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->orderByDesc('fecha_pago')
            ->orderByDesc('id')
            ->get();

        $gastosPayload = $costos->map(static fn (CostoVehiculo $g): array => [
            'id' => $g->id,
            'categoria' => $g->categoria,
            'origen_modulo' => $g->origen_modulo,
            'es_manual' => $g->origen_modulo === 'Manual',
            'concepto' => $g->concepto,
            'monto' => round((float) $g->monto, 2),
            'fecha_pago' => $g->fecha_pago?->format('Y-m-d'),
            'fecha_pago_texto' => $g->fecha_pago?->format('d/m/Y'),
            'proveedor_id' => $g->proveedor_id,
            'proveedor_nombre' => $g->proveedor?->nombre,
            'usuario_nombre' => $g->usuario?->name ?? 'Sistema',
            'nombre_pagador' => $g->nombre_pagador,
            'numero_comprobante' => $g->numero_comprobante,
            'numero_factura' => $g->numero_factura,
            'banco_comprobante' => $g->banco_comprobante,
            'lectura_manual_forzada' => (bool) $g->lectura_manual_forzada,
            'observaciones' => $g->observaciones ?? '',
            'comprobante_url' => $g->ruta_comprobante
                ? route('costos-vehiculos.archivo.ver', [$vehiculo->id_vehiculo, $g->id, 'comprobante'])
                : null,
            'factura_url' => $g->ruta_factura
                ? route('costos-vehiculos.archivo.ver', [$vehiculo->id_vehiculo, $g->id, 'factura'])
                : null,
        ])->values();

        $porCategoria = $costos
            ->groupBy('categoria')
            ->map(static fn ($grupo, string $categoria): array => [
                'categoria' => $categoria,
                'cantidad' => $grupo->count(),
                'total' => round((float) $grupo->sum('monto'), 2),
            ])
            ->sortByDesc('total')
            ->values();

        return Inertia::render('CostosVehiculos/Show', [
            'vehiculo' => [
                'placa' => $vehiculo->id_vehiculo,
                'marca' => $vehiculo->marca?->nombre ?? 'Sin marca',
                'modelo' => $vehiculo->modelo ?? '',
                'anio' => $vehiculo->anio,
                'color' => $vehiculo->color?->nombre ?? '',
                'estado' => $vehiculo->estado?->nombre ?? 'Sin estado',
                'patio' => $vehiculo->patio?->nombre ?? 'Sin patio',
                'proveedor_inicial' => $vehiculo->proveedor?->nombre,
                'kilometraje' => $vehiculo->kilometraje,
                ...$metricas,
            ],
            'gastos' => $gastosPayload,
            'porCategoria' => $porCategoria,
            'categorias' => CostoVehiculo::CATEGORIAS,
            'proveedores' => Proveedor::query()
                ->orderBy('nombre')
                ->get(['id_proveedor', 'nombre', 'tipo']),
            'success' => session('success'),
        ]);
    }

    public function store(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $validated = $request->validate([
            'categoria' => ['required', 'string', Rule::in(CostoVehiculo::CATEGORIAS)],
            'concepto' => ['required', 'string', 'max:255'],
            'monto' => ['required', 'numeric', 'min:0.01', 'max:999999.99'],
            'fecha_comprobante' => ['nullable', 'date'],
            'fecha_pago' => ['nullable', 'date'],
            'proveedor_id' => ['nullable', 'integer', 'exists:proveedores,id_proveedor'],
            'nombre_pagador' => ['nullable', 'string', 'max:180'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'numero_factura' => ['nullable', 'string', 'max:80'],
            'banco_comprobante' => ['nullable', 'string', 'max:120'],
            'archivo_comprobante' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'archivo_factura' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'lectura_manual_forzada' => ['nullable', 'boolean'],
            'datos_ocr_comprobante' => ['nullable', 'string', 'max:8000'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ], [
            'categoria.required' => 'Selecciona la categoría del gasto.',
            'concepto.required' => 'Ingresa el concepto o descripción del gasto.',
            'monto.required' => 'Ingresa el monto real pagado.',
            'monto.min' => 'El monto debe ser mayor a $0.00.',
        ]);

        $usuario = $request->user();
        $carpeta = "costos-vehiculos/{$vehiculo->id_vehiculo}";
        $rutaComprobante = null;
        $rutaFactura = null;
        $archivosCreados = [];

        if ($request->hasFile('archivo_comprobante')) {
            $rutaComprobante = $request->file('archivo_comprobante')->store($carpeta, 'local');
            if (! is_string($rutaComprobante)) {
                throw new RuntimeException('No se pudo almacenar el comprobante privado.');
            }
            $archivosCreados[] = $rutaComprobante;
        }

        if ($request->hasFile('archivo_factura')) {
            $rutaFactura = $request->file('archivo_factura')->store($carpeta, 'local');
            if (! is_string($rutaFactura)) {
                if ($archivosCreados !== []) {
                    Storage::disk('local')->delete($archivosCreados);
                }
                throw new RuntimeException('No se pudo almacenar la factura privada.');
            }
            $archivosCreados[] = $rutaFactura;
        }

        $monto = round((float) $validated['monto'], 2);
        $fechaPago = trim((string) ($validated['fecha_comprobante'] ?? $validated['fecha_pago'] ?? ''))
            ?: now()->format('Y-m-d');

        $datosOcr = null;
        if (is_string($validated['datos_ocr_comprobante'] ?? null) && trim($validated['datos_ocr_comprobante']) !== '') {
            $dec = json_decode($validated['datos_ocr_comprobante'], true);
            if (is_array($dec)) {
                $datosOcr = $dec;
            }
        }

        try {
            DB::transaction(function () use (
                $request,
                $vehiculo,
                $validated,
                $usuario,
                $monto,
                $fechaPago,
                $rutaComprobante,
                $rutaFactura,
                $datosOcr,
            ): void {
                $vehiculoBloqueado = Vehiculo::query()
                    ->whereKey($vehiculo->id_vehiculo)
                    ->lockForUpdate()
                    ->firstOrFail();

                $costo = CostoVehiculo::query()->create([
                    'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                    'user_id' => $usuario->id,
                    'proveedor_id' => isset($validated['proveedor_id']) ? (int) $validated['proveedor_id'] : null,
                    'categoria' => (string) $validated['categoria'],
                    'origen_modulo' => 'Manual',
                    'referencia_origen_id' => null,
                    'concepto' => trim((string) $validated['concepto']),
                    'monto' => $monto,
                    'fecha_pago' => $fechaPago,
                    'nombre_pagador' => $this->textoLimpio($validated['nombre_pagador'] ?? null),
                    'numero_comprobante' => $this->textoLimpio($validated['numero_comprobante'] ?? null),
                    'numero_factura' => $this->textoLimpio($validated['numero_factura'] ?? null),
                    'banco_comprobante' => $this->textoLimpio($validated['banco_comprobante'] ?? null),
                    'ruta_comprobante' => $rutaComprobante,
                    'ruta_factura' => $rutaFactura,
                    'lectura_manual_forzada' => (bool) ($validated['lectura_manual_forzada'] ?? false),
                    'datos_ocr_json' => $datosOcr,
                    'observaciones' => $this->textoLimpio($validated['observaciones'] ?? null),
                ]);

                if (Schema::hasTable('registro_pagos')) {
                    RegistroPago::query()->create([
                        'modulo_origen' => 'costos_vehiculos',
                        'referencia_id' => $costo->id,
                        'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                        'proveedor_id' => $costo->proveedor_id,
                        'user_id' => $usuario->id,
                        'fecha_comprobante' => $fechaPago,
                        'nombre_pagador' => $costo->nombre_pagador,
                        'numero_comprobante' => $costo->numero_comprobante,
                        'monto_comprobante' => $monto,
                        'banco_comprobante' => $costo->banco_comprobante,
                        'ruta_comprobante' => $rutaComprobante,
                        'lectura_manual_forzada' => $costo->lectura_manual_forzada,
                        'datos_ocr_comprobante' => $datosOcr,
                        'observaciones' => $costo->observaciones,
                    ]);
                }

                $totales = CostoVehiculoService::recalcularGastosAcumulados($vehiculoBloqueado);

                // Registrar en Módulo Contable centralizado (solo costos Manuales para evitar duplicados con Compras/Documentos)
                app(ContabilidadService::class)->registrarDesdeModulo([
                    'tipo_movimiento' => 'egreso',
                    'origen_modulo' => 'Costos',
                    'referencia_tabla' => 'costos_vehiculos',
                    'referencia_id' => $costo->id,
                    'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                    'id_proveedor' => $costo->proveedor_id,
                    'user_id' => $usuario->id,
                    'numero_factura' => $costo->numero_factura,
                    'clave_acceso_sri' => $request->input('clave_acceso_sri') ?: null,
                    'fecha_emision_factura' => $request->input('fecha_emision_factura') ?: $fechaPago,
                    'ruc_emisor' => $request->input('ruc_emisor') ?: null,
                    'razon_social_emisor' => $request->input('razon_social_emisor') ?: null,
                    'subtotal_0' => $request->filled('subtotal_0') ? (float) $request->input('subtotal_0') : null,
                    'subtotal_iva' => $request->filled('subtotal_iva') ? (float) $request->input('subtotal_iva') : null,
                    'porcentaje_iva' => $request->filled('porcentaje_iva') ? (float) $request->input('porcentaje_iva') : null,
                    'valor_iva' => $request->filled('valor_iva') ? (float) $request->input('valor_iva') : null,
                    'total_factura' => $monto,
                    'retencion_ir_id' => $request->filled('retencion_ir_id') ? (int) $request->input('retencion_ir_id') : null,
                    'retencion_iva_id' => $request->filled('retencion_iva_id') ? (int) $request->input('retencion_iva_id') : null,
                    'numero_comprobante' => $costo->numero_comprobante,
                    'fecha_hora_comprobante' => $fechaPago,
                    'nombre_pagador' => $costo->nombre_pagador,
                    'ruta_factura' => $rutaFactura,
                    'ruta_comprobante' => $rutaComprobante,
                    'estado' => 'pagado',
                    'datos_ocr_json' => $datosOcr,
                ]);

                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Registro de Costo Vehicular']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => sprintf(
                        'Gasto registrado por %s · [%s] %s · Monto: $%s · Gastos acumulados: $%s -> $%s.',
                        $usuario->name,
                        $costo->categoria,
                        $costo->concepto,
                        number_format($monto, 2, '.', ','),
                        number_format($totales['anterior'], 2, '.', ','),
                        number_format($totales['nuevo'], 2, '.', ','),
                    ),
                    'fecha_movimiento' => now(),
                ]);
            });
        } catch (Throwable $exception) {
            if ($archivosCreados !== []) {
                Storage::disk('local')->delete($archivosCreados);
            }
            throw $exception;
        }

        return back()->with(
            'success',
            'Gasto registrado ($'.number_format($monto, 2).") y sumado a los costos acumulados de {$vehiculo->id_vehiculo}.",
        );
    }

    public function update(Request $request, Vehiculo $vehiculo, CostoVehiculo $costo): RedirectResponse
    {
        abort_unless($costo->id_vehiculo === $vehiculo->id_vehiculo, 404);
        abort_unless(
            $costo->origen_modulo === 'Manual',
            409,
            'Solo se pueden editar gastos registrados manualmente; los gastos sincronizados se gestionan en su módulo de origen.',
        );

        $validated = $request->validate([
            'categoria' => ['required', 'string', Rule::in(CostoVehiculo::CATEGORIAS)],
            'concepto' => ['required', 'string', 'max:255'],
            'monto' => ['required', 'numeric', 'min:0.01', 'max:999999.99'],
            'fecha_pago' => ['required', 'date'],
            'proveedor_id' => ['nullable', 'integer', 'exists:proveedores,id_proveedor'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'numero_factura' => ['nullable', 'string', 'max:80'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ]);

        $usuario = $request->user();
        $montoNuevo = round((float) $validated['monto'], 2);

        DB::transaction(function () use ($vehiculo, $costo, $validated, $usuario, $montoNuevo): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $costoBloqueado = CostoVehiculo::query()
                ->whereKey($costo->id)
                ->lockForUpdate()
                ->firstOrFail();

            $montoAnterior = round((float) $costoBloqueado->monto, 2);

            $costoBloqueado->update([
                'categoria' => (string) $validated['categoria'],
                'concepto' => trim((string) $validated['concepto']),
                'monto' => $montoNuevo,
                'fecha_pago' => (string) $validated['fecha_pago'],
                'proveedor_id' => isset($validated['proveedor_id']) ? (int) $validated['proveedor_id'] : null,
                'numero_comprobante' => $this->textoLimpio($validated['numero_comprobante'] ?? null),
                'numero_factura' => $this->textoLimpio($validated['numero_factura'] ?? null),
                'observaciones' => $this->textoLimpio($validated['observaciones'] ?? null),
            ]);

            $totales = CostoVehiculoService::recalcularGastosAcumulados($vehiculoBloqueado);

            // Actualizar asiento contable de forma idempotente (costo Manual)
            app(ContabilidadService::class)->registrarDesdeModulo([
                'tipo_movimiento' => 'egreso',
                'origen_modulo' => 'Costos',
                'referencia_tabla' => 'costos_vehiculos',
                'referencia_id' => $costoBloqueado->id,
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_proveedor' => $costoBloqueado->proveedor_id,
                'user_id' => $usuario->id,
                'numero_factura' => $costoBloqueado->numero_factura,
                'fecha_emision_factura' => $costoBloqueado->fecha_pago?->format('Y-m-d') ?? (string) $validated['fecha_pago'],
                'total_factura' => $montoNuevo,
                'numero_comprobante' => $costoBloqueado->numero_comprobante,
                'fecha_hora_comprobante' => (string) $validated['fecha_pago'],
                'nombre_pagador' => $costoBloqueado->nombre_pagador,
                'ruta_factura' => $costoBloqueado->ruta_factura,
                'ruta_comprobante' => $costoBloqueado->ruta_comprobante,
                'estado' => 'pagado',
            ]);

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Actualización de Costo Vehicular']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => sprintf(
                    'Gasto #%d editado por %s · %s · Monto: $%s -> $%s · Gastos acumulados: $%s -> $%s.',
                    $costoBloqueado->id,
                    $usuario->name,
                    $costoBloqueado->concepto,
                    number_format($montoAnterior, 2, '.', ','),
                    number_format($montoNuevo, 2, '.', ','),
                    number_format($totales['anterior'], 2, '.', ','),
                    number_format($totales['nuevo'], 2, '.', ','),
                ),
                'fecha_movimiento' => now(),
            ]);
        });

        return back()->with('success', 'Gasto actualizado y costos acumulados recalculados.');
    }

    public function destroy(Request $request, Vehiculo $vehiculo, CostoVehiculo $costo): RedirectResponse
    {
        abort_unless($costo->id_vehiculo === $vehiculo->id_vehiculo, 404);
        abort_unless(
            $costo->origen_modulo === 'Manual',
            409,
            'Solo se pueden eliminar gastos registrados manualmente.',
        );

        $usuario = $request->user();
        $rutasEliminar = array_values(array_filter([
            $costo->ruta_comprobante,
            $costo->ruta_factura,
        ]));

        DB::transaction(function () use ($vehiculo, $costo, $usuario): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $costoBloqueado = CostoVehiculo::query()
                ->whereKey($costo->id)
                ->lockForUpdate()
                ->firstOrFail();

            $concepto = $costoBloqueado->concepto;
            $monto = round((float) $costoBloqueado->monto, 2);
            $costoId = $costoBloqueado->id;

            $costoBloqueado->delete();

            if (Schema::hasTable('registro_pagos')) {
                RegistroPago::query()
                    ->where('modulo_origen', 'costos_vehiculos')
                    ->where('referencia_id', $costoId)
                    ->delete();
            }

            $totales = CostoVehiculoService::recalcularGastosAcumulados($vehiculoBloqueado);

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Eliminación de Costo Vehicular']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => sprintf(
                    'Gasto #%d eliminado por %s · %s ($%s) · Gastos acumulados: $%s -> $%s.',
                    $costoId,
                    $usuario->name,
                    $concepto,
                    number_format($monto, 2, '.', ','),
                    number_format($totales['anterior'], 2, '.', ','),
                    number_format($totales['nuevo'], 2, '.', ','),
                ),
                'fecha_movimiento' => now(),
            ]);
        });

        if ($rutasEliminar !== []) {
            Storage::disk('local')->delete($rutasEliminar);
        }

        return back()->with('success', 'Gasto eliminado y costos acumulados actualizados.');
    }

    public function verArchivo(
        Request $request,
        Vehiculo $vehiculo,
        CostoVehiculo $costo,
        string $tipo,
    ): StreamedResponse {
        abort_unless($costo->id_vehiculo === $vehiculo->id_vehiculo, 404);
        abort_unless(in_array($tipo, ['comprobante', 'factura'], true), 404);

        $ruta = $tipo === 'factura' ? $costo->ruta_factura : $costo->ruta_comprobante;
        abort_unless(is_string($ruta) && $ruta !== '', 404);

        $diskName = 'local';
        if (! Storage::disk('local')->exists($ruta)) {
            $defaultDisk = (string) config('filesystems.default', 'local');
            if ($defaultDisk !== 'public' && Storage::disk($defaultDisk)->exists($ruta)) {
                $diskName = $defaultDisk;
            } else {
                abort(404);
            }
        }

        $headers = ['X-Content-Type-Options' => 'nosniff'];

        if ($request->boolean('download')) {
            $ext = pathinfo($ruta, PATHINFO_EXTENSION) ?: 'pdf';

            return Storage::disk($diskName)->download(
                $ruta,
                "{$tipo}-costo-{$vehiculo->id_vehiculo}-{$costo->id}.{$ext}",
                $headers,
            );
        }

        return Storage::disk($diskName)->response($ruta, null, $headers);
    }

    private function textoLimpio(mixed $valor): ?string
    {
        if (! is_string($valor)) {
            return null;
        }
        $limpio = trim($valor);

        return $limpio === '' ? null : $limpio;
    }
}

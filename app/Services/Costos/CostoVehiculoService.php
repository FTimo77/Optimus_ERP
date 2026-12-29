<?php

namespace App\Services\Costos;

use App\Models\AlistamientoPreparacionServicio;
use App\Models\CostoVehiculo;
use App\Models\MultaVehiculo;
use App\Models\OrdenPagoProveedor;
use App\Models\PagoVehiculo;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use App\Models\Venta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class CostoVehiculoService
{
    /**
     * Estados de venta cerrados para usar precio final de venta en la comparativa.
     *
     * @var list<string>
     */
    public const ESTADOS_VENTA_CERRADA = [
        'aprobada',
        'pagada',
        'completada',
        'vendido',
        'cerrada',
    ];

    public const CATEGORIA_ADQUISICION = 'Adquisición de Vehículo';

    /**
     * Recalcula vehiculos.gastos_acumulados a partir de la suma exacta en costos_vehiculos
     * (excluyendo los pagos de adquisición que ya se contabilizan en vehiculos.costo_adquisicion).
     *
     * @return array{anterior: float, nuevo: float}
     */
    public static function recalcularGastosAcumulados(Vehiculo $vehiculo): array
    {
        if (! Schema::hasTable('costos_vehiculos') || ! Schema::hasColumn('vehiculos', 'gastos_acumulados')) {
            return [
                'anterior' => 0.0,
                'nuevo' => 0.0,
            ];
        }

        $anterior = round((float) ($vehiculo->gastos_acumulados ?? 0), 2);
        $nuevo = round((float) CostoVehiculo::query()
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->where('categoria', '!=', self::CATEGORIA_ADQUISICION)
            ->sum('monto'), 2);

        if (abs($nuevo - $anterior) >= 0.005 || $vehiculo->gastos_acumulados === null) {
            $vehiculo->forceFill(['gastos_acumulados' => $nuevo])->save();
        }

        return [
            'anterior' => $anterior,
            'nuevo' => $nuevo,
        ];
    }

    /**
     * Registra o actualiza idempotentemente un costo originado en otro módulo del ERP
     * (Compras, Validación Documental, Inventario) y recalcula gastos_acumulados.
     *
     * @param  array<string, mixed>  $datos
     */
    public static function registrarDesdeOrigenExterno(
        Vehiculo $vehiculo,
        string $origenModulo,
        int $referenciaOrigenId,
        array $datos,
    ): ?CostoVehiculo {
        if (! Schema::hasTable('costos_vehiculos')) {
            return null;
        }

        $monto = round((float) ($datos['monto'] ?? 0), 2);
        if ($monto <= 0) {
            return null;
        }

        $fechaPago = $datos['fecha_pago'] ?? now()->format('Y-m-d');
        if ($fechaPago instanceof \DateTimeInterface) {
            $fechaPago = $fechaPago->format('Y-m-d');
        }

        $costo = CostoVehiculo::query()->updateOrCreate(
            [
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'origen_modulo' => $origenModulo,
                'referencia_origen_id' => $referenciaOrigenId,
            ],
            [
                'user_id' => $datos['user_id'] ?? null,
                'proveedor_id' => $datos['proveedor_id'] ?? null,
                'categoria' => (string) ($datos['categoria'] ?? 'Gastos Menores / Varios'),
                'concepto' => mb_substr((string) ($datos['concepto'] ?? 'Gasto operativo'), 0, 255),
                'monto' => $monto,
                'fecha_pago' => (string) $fechaPago,
                'nombre_pagador' => $datos['nombre_pagador'] ?? null,
                'numero_comprobante' => $datos['numero_comprobante'] ?? null,
                'numero_factura' => $datos['numero_factura'] ?? null,
                'banco_comprobante' => $datos['banco_comprobante'] ?? null,
                'ruta_comprobante' => $datos['ruta_comprobante'] ?? null,
                'ruta_factura' => $datos['ruta_factura'] ?? null,
                'lectura_manual_forzada' => (bool) ($datos['lectura_manual_forzada'] ?? false),
                'datos_ocr_json' => is_array($datos['datos_ocr_json'] ?? null) ? $datos['datos_ocr_json'] : null,
                'observaciones' => $datos['observaciones'] ?? null,
            ],
        );

        self::recalcularGastosAcumulados($vehiculo);

        return $costo;
    }

    /**
     * Sincroniza idempotentemente gastos ya saldados en Compras, Validación Documental
     * y Multas pagadas hacia costos_vehiculos sin duplicar registros.
     */
    public static function sincronizarDesdeModulosExternos(?string $placa = null): void
    {
        if (! Schema::hasTable('costos_vehiculos')) {
            return;
        }

        $vehiculosQuery = Vehiculo::query()
            ->with('clase:id_clase,nombre')
            ->select(['id_vehiculo', 'id_clase', 'gastos_acumulados']);
        if ($placa !== null) {
            $vehiculosQuery->whereKey($placa);
        }
        $vehiculosPorPlaca = $vehiculosQuery->get()->keyBy('id_vehiculo');
        if ($vehiculosPorPlaca->isEmpty()) {
            return;
        }

        $placas = $vehiculosPorPlaca->keys()->all();
        $placasAfectadas = [];

        // 1. Compras saldadas de repuestos/herramientas (solicitudes_compra_alistamiento — excluye servicios y desvinculados)
        if (Schema::hasTable('solicitudes_compra_alistamiento')) {
            $comprasQuery = SolicitudCompraAlistamiento::query()
                ->whereIn('id_vehiculo', $placas)
                ->where('estado', 'comprado')
                ->whereNotNull('monto_final')
                ->where('monto_final', '>', 0);

            if (Schema::hasColumn('solicitudes_compra_alistamiento', 'categoria_solicitud')) {
                $comprasQuery->where(static function ($q): void {
                    $q->whereNull('categoria_solicitud')
                        ->orWhere('categoria_solicitud', '!=', SolicitudCompraAlistamiento::CATEGORIA_SERVICIO);
                });
            }

            if (Schema::hasColumn('solicitudes_compra_alistamiento', 'desvinculado_logico')) {
                $comprasQuery->where(static function ($q): void {
                    $q->whereNull('desvinculado_logico')
                        ->orWhere('desvinculado_logico', false);
                });
            }

            $compras = $comprasQuery->get();

            foreach ($compras as $sol) {
                $vehiculo = $vehiculosPorPlaca->get($sol->id_vehiculo);
                if ($vehiculo === null) {
                    continue;
                }

                $concepto = self::conceptoDesdeSolicitudCompra($sol, $vehiculo);

                $fechaPago = $sol->fecha_comprobante?->format('Y-m-d')
                    ?? $sol->fecha_saldado?->format('Y-m-d')
                    ?? $sol->updated_at?->format('Y-m-d')
                    ?? now()->format('Y-m-d');

                CostoVehiculo::query()->updateOrCreate(
                    [
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'origen_modulo' => 'Compras',
                        'referencia_origen_id' => $sol->id,
                    ],
                    [
                        'user_id' => $sol->saldado_por_user_id ?? $sol->solicitante_user_id,
                        'proveedor_id' => $sol->proveedor_id,
                        'categoria' => self::categoriaDesdeSolicitudCompra($sol),
                        'concepto' => mb_substr($concepto, 0, 255),
                        'monto' => round((float) $sol->monto_final, 2),
                        'fecha_pago' => $fechaPago,
                        'nombre_pagador' => $sol->nombre_pagador,
                        'numero_comprobante' => $sol->numero_comprobante,
                        'numero_factura' => $sol->numero_factura,
                        'banco_comprobante' => $sol->banco_comprobante,
                        'ruta_comprobante' => $sol->ruta_comprobante,
                        'ruta_factura' => $sol->ruta_factura,
                        'lectura_manual_forzada' => (bool) $sol->lectura_manual_forzada,
                        'datos_ocr_json' => is_array($sol->datos_ocr_comprobante) ? $sol->datos_ocr_comprobante : null,
                        'observaciones' => $sol->observaciones,
                    ],
                );
                $placasAfectadas[$vehiculo->id_vehiculo] = true;
            }
        }

        // 2. Trámites opcionales saldados en Validación Documental (transferencia de dominio y generar matrícula)
        if (Schema::hasTable('validacion_documentos')) {
            $validaciones = ValidacionDocumento::query()
                ->whereIn('placa', $placas)
                ->where(static function ($q): void {
                    $q->where('transferencia_dominio_saldada', true)
                        ->orWhere('generar_matricula_saldada', true);
                })
                ->get();

            foreach ($validaciones as $val) {
                $vehiculo = $vehiculosPorPlaca->get($val->placa);
                if ($vehiculo === null) {
                    continue;
                }

                if ((bool) $val->transferencia_dominio_saldada && (float) ($val->monto_transferencia_dominio ?? 0) > 0) {
                    CostoVehiculo::query()->updateOrCreate(
                        [
                            'id_vehiculo' => $vehiculo->id_vehiculo,
                            'origen_modulo' => 'Validación Documental',
                            'referencia_origen_id' => self::referenciaTramiteValidacion($val->id, 'transferencia_dominio'),
                        ],
                        [
                            'user_id' => $val->revisado_por ?? $val->subido_por,
                            'proveedor_id' => null,
                            'categoria' => 'Trámites / Matrícula / Multas',
                            'concepto' => 'Transferencia de dominio (Validación Documental)',
                            'monto' => round((float) $val->monto_transferencia_dominio, 2),
                            'fecha_pago' => $val->transferencia_dominio_saldada_en?->format('Y-m-d') ?? now()->format('Y-m-d'),
                            'ruta_comprobante' => $val->ruta_comprobante_transferencia_dominio,
                        ],
                    );
                    $placasAfectadas[$vehiculo->id_vehiculo] = true;
                }

                if ((bool) $val->generar_matricula_saldada && (float) ($val->monto_generar_matricula ?? 0) > 0) {
                    CostoVehiculo::query()->updateOrCreate(
                        [
                            'id_vehiculo' => $vehiculo->id_vehiculo,
                            'origen_modulo' => 'Validación Documental',
                            'referencia_origen_id' => self::referenciaTramiteValidacion($val->id, 'generar_matricula'),
                        ],
                        [
                            'user_id' => $val->revisado_por ?? $val->subido_por,
                            'proveedor_id' => null,
                            'categoria' => 'Trámites / Matrícula / Multas',
                            'concepto' => 'Generación de matrícula (Validación Documental)',
                            'monto' => round((float) $val->monto_generar_matricula, 2),
                            'fecha_pago' => $val->generar_matricula_saldada_en?->format('Y-m-d') ?? now()->format('Y-m-d'),
                            'ruta_comprobante' => $val->ruta_comprobante_generar_matricula,
                        ],
                    );
                    $placasAfectadas[$vehiculo->id_vehiculo] = true;
                }
            }
        }

        // 2.5 Pagos de adquisición / cuotas registrados desde Validación Documental (pagos_vehiculos)
        if (Schema::hasTable('pagos_vehiculos')) {
            $pagosAdq = PagoVehiculo::query()
                ->whereIn('id_vehiculo', $placas)
                ->where('monto', '>', 0)
                ->get();

            foreach ($pagosAdq as $pago) {
                $vehiculo = $vehiculosPorPlaca->get($pago->id_vehiculo);
                if ($vehiculo === null) {
                    continue;
                }

                self::registrarDesdePagoAdquisicion($vehiculo, $pago);
                $placasAfectadas[$vehiculo->id_vehiculo] = true;
            }
        }

        // 3. Multas pagadas en Inventario
        if (Schema::hasTable('multas_vehiculos')) {
            $multas = MultaVehiculo::query()
                ->whereIn('id_vehiculo', $placas)
                ->where('estado', 'pagada')
                ->where('valor', '>', 0)
                ->get();

            foreach ($multas as $multa) {
                $vehiculo = $vehiculosPorPlaca->get($multa->id_vehiculo);
                if ($vehiculo === null) {
                    continue;
                }

                CostoVehiculo::query()->updateOrCreate(
                    [
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'origen_modulo' => 'Inventario',
                        'referencia_origen_id' => 1000000 + (int) $multa->id_multa,
                    ],
                    [
                        'user_id' => $multa->pagado_por,
                        'proveedor_id' => null,
                        'categoria' => 'Trámites / Matrícula / Multas',
                        'concepto' => mb_substr('Multa pagada: '.($multa->concepto ?: 'Infracción de tránsito'), 0, 255),
                        'monto' => round((float) $multa->valor, 2),
                        'fecha_pago' => $multa->pagado_en
                            ? Carbon::parse($multa->pagado_en)->format('Y-m-d')
                            : now()->format('Y-m-d'),
                        'ruta_comprobante' => $multa->ruta_comprobante_pago,
                    ],
                );
                $placasAfectadas[$vehiculo->id_vehiculo] = true;
            }
        }

        // 4. Servicios saldados en Alistamiento — Etapa 2 (Lavandería, Pintura, Electrónica, Mecánica)
        if (Schema::hasTable('alistamiento_preparacion_servicios')) {
            $serviciosEtapa2 = AlistamientoPreparacionServicio::query()
                ->whereIn('id_vehiculo', $placas)
                ->where('estado', 'saldado')
                ->whereNotNull('monto_final')
                ->where('monto_final', '>', 0)
                ->get();

            foreach ($serviciosEtapa2 as $srv) {
                $vehiculo = $vehiculosPorPlaca->get($srv->id_vehiculo);
                if ($vehiculo === null) {
                    continue;
                }

                $esEtapa3 = array_key_exists($srv->tipo_servicio, AlistamientoPreparacionServicio::TIPOS_ETAPA3);
                $etiqueta = AlistamientoPreparacionServicio::TODOS_TIPOS[$srv->tipo_servicio] ?? $srv->tipo_servicio;
                $origenEtapa = $esEtapa3 ? 'Alistamiento - Etapa 3' : 'Alistamiento - Etapa 2';
                $prefijoEtapa = $esEtapa3 ? 'Alistamiento Etapa 3' : 'Alistamiento Etapa 2';
                $concepto = "{$prefijoEtapa} — {$etiqueta}"
                    .($srv->proveedor_nombre ? " ({$srv->proveedor_nombre})" : '')
                    .($srv->descripcion_trabajo ? ": {$srv->descripcion_trabajo}" : '');

                CostoVehiculo::query()->updateOrCreate(
                    [
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'origen_modulo' => $origenEtapa,
                        'referencia_origen_id' => $srv->id,
                    ],
                    [
                        'user_id' => $srv->saldado_por_user_id,
                        'proveedor_id' => null,
                        'categoria' => $srv->categoriaCostoVehiculo(),
                        'concepto' => mb_substr($concepto, 0, 255),
                        'monto' => round((float) $srv->monto_final, 2),
                        'fecha_pago' => $srv->fecha_comprobante?->format('Y-m-d')
                            ?? $srv->fecha_saldado?->format('Y-m-d')
                            ?? now()->format('Y-m-d'),
                        'nombre_pagador' => $srv->nombre_pagador,
                        'numero_comprobante' => $srv->numero_comprobante,
                        'numero_factura' => $srv->numero_factura,
                        'banco_comprobante' => $srv->banco_comprobante,
                        'ruta_comprobante' => $srv->ruta_comprobante,
                        'ruta_factura' => $srv->ruta_factura,
                        'lectura_manual_forzada' => (bool) $srv->lectura_manual_forzada,
                        'datos_ocr_json' => is_array($srv->datos_ocr_json) ? $srv->datos_ocr_json : null,
                        'observaciones' => $srv->descripcion_trabajo,
                    ],
                );
                $placasAfectadas[$vehiculo->id_vehiculo] = true;
            }
        }

        // 5. Órdenes de pago del vehículo en Pago a Proveedores (notaría, matrícula y proveedor, excluyendo SRI mensual)
        if (Schema::hasTable('ordenes_pago_proveedores')) {
            $ordenesPago = OrdenPagoProveedor::query()
                ->whereIn('vehiculo_id', $placas)
                ->where('estado', '!=', OrdenPagoProveedor::ESTADO_ANULADO)
                ->where('categoria_pago', '!=', OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI)
                ->whereNotNull('monto')
                ->where('monto', '>', 0)
                ->get();

            $idsOrdenesVigentes = $ordenesPago->pluck('id')->all();

            // Limpiar registros de órdenes que hayan sido anuladas o reducidas a $0
            $costosObsoletos = CostoVehiculo::query()
                ->whereIn('id_vehiculo', $placas)
                ->where('origen_modulo', 'Pago a Proveedores')
                ->when($idsOrdenesVigentes !== [], static fn ($q) => $q->whereNotIn('referencia_origen_id', $idsOrdenesVigentes))
                ->get(['id', 'id_vehiculo']);

            foreach ($costosObsoletos as $obsoleto) {
                $placasAfectadas[$obsoleto->id_vehiculo] = true;
                $obsoleto->delete();
            }

            foreach ($ordenesPago as $orden) {
                $vehiculo = $vehiculosPorPlaca->get($orden->vehiculo_id);
                if ($vehiculo === null) {
                    continue;
                }

                // Las órdenes de categoría 'proveedor' corresponden a la adquisición del vehículo
                // y se marcan con CATEGORIA_ADQUISICION para evitar duplicar vehiculos.costo_adquisicion.
                $categoriaCosto = $orden->categoria_pago === OrdenPagoProveedor::CATEGORIA_PROVEEDOR
                    ? self::CATEGORIA_ADQUISICION
                    : 'Trámites / Matrícula / Multas';

                $fechaPago = $orden->fecha_pago?->format('Y-m-d')
                    ?? $orden->fecha_emision?->format('Y-m-d')
                    ?? now()->format('Y-m-d');

                $etiquetaEstado = $orden->estado === OrdenPagoProveedor::ESTADO_PAGADO ? 'Pagada' : 'Pendiente';
                $conceptoBase = trim((string) ($orden->concepto ?: "Orden de pago {$orden->numero_orden}"));
                $concepto = "{$conceptoBase} ({$orden->numero_orden} · {$etiquetaEstado})";

                CostoVehiculo::query()->updateOrCreate(
                    [
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'origen_modulo' => 'Pago a Proveedores',
                        'referencia_origen_id' => (int) $orden->id,
                    ],
                    [
                        'user_id' => $orden->pagado_por ?? $orden->creado_por,
                        'proveedor_id' => $orden->proveedor_id,
                        'categoria' => $categoriaCosto,
                        'concepto' => mb_substr($concepto, 0, 255),
                        'monto' => round((float) $orden->monto, 2),
                        'fecha_pago' => $fechaPago,
                        'ruta_comprobante' => $orden->ruta_comprobante_pago,
                        'observaciones' => $orden->observaciones,
                    ],
                );
                $placasAfectadas[$vehiculo->id_vehiculo] = true;
            }
        }

        foreach (array_keys($placasAfectadas) as $placaAfectada) {
            $vehiculo = $vehiculosPorPlaca->get($placaAfectada);
            if ($vehiculo !== null) {
                self::recalcularGastosAcumulados($vehiculo);
            }
        }
    }

    /**
     * Genera una clave determinista única por pago de adquisición/cuota en Validación Documental.
     */
    public static function referenciaPagoAdquisicion(int $pagoId): int
    {
        return 300000000 + $pagoId;
    }

    /**
     * Registra o actualiza idempotentemente en costos_vehiculos un pago de adquisición o cuota
     * originado en Validación Documental (con metadatos OCR y comprobante privado).
     */
    public static function registrarDesdePagoAdquisicion(Vehiculo $vehiculo, PagoVehiculo $pago): ?CostoVehiculo
    {
        $etiquetaTipo = strtolower((string) $pago->tipo_pago) === 'contado'
            ? 'Pago de adquisición (Contado)'
            : 'Pago de adquisición (Cuota / Abono)';

        $fechaEfectiva = $pago->fecha_comprobante?->format('Y-m-d')
            ?? $pago->fecha_pago?->format('Y-m-d')
            ?? now()->format('Y-m-d');

        return self::registrarDesdeOrigenExterno(
            $vehiculo,
            'Validación Documental',
            self::referenciaPagoAdquisicion((int) $pago->id_pago),
            [
                'user_id' => $pago->registrado_por,
                'proveedor_id' => $vehiculo->id_proveedor,
                'categoria' => self::CATEGORIA_ADQUISICION,
                'concepto' => $etiquetaTipo,
                'monto' => round((float) $pago->monto, 2),
                'fecha_pago' => $fechaEfectiva,
                'nombre_pagador' => $pago->nombre_pagador,
                'numero_comprobante' => $pago->numero_comprobante,
                'banco_comprobante' => $pago->banco_comprobante,
                'ruta_comprobante' => $pago->ruta_comprobante,
                'lectura_manual_forzada' => (bool) $pago->lectura_manual_forzada,
                'datos_ocr_json' => is_array($pago->datos_ocr_comprobante) ? $pago->datos_ocr_comprobante : null,
            ],
        );
    }

    /**
     * Genera una clave determinista única por trámite opcional en Validación Documental.
     */
    public static function referenciaTramiteValidacion(int $validacionId, string $tipo): int
    {
        return ($validacionId * 10) + ($tipo === 'transferencia_dominio' ? 1 : 2);
    }

    public static function conceptoDesdeSolicitudCompra(
        SolicitudCompraAlistamiento $sol,
        ?Vehiculo $vehiculo = null,
    ): string {
        $itemsTexto = collect($sol->items_faltantes)
            ->pluck('item')
            ->filter()
            ->implode(', ');

        if ($itemsTexto !== '') {
            return mb_substr($itemsTexto, 0, 255);
        }

        $categoria = $sol->categoria_item ?: "Compra solicitud #{$sol->id}";
        $claseNombre = $vehiculo?->clase?->nombre;

        if ($sol->modalidad_cobro !== null) {
            $modTexto = $sol->modalidad_cobro === 'por_pieza'
                ? (($sol->cantidad_piezas ?? 1) === 1 ? '1 pieza' : ($sol->cantidad_piezas ?? 1).' piezas')
                : 'Por orden';
            $sufijo = $claseNombre ? "{$modTexto} — {$claseNombre}" : $modTexto;

            return mb_substr("{$categoria} ({$sufijo})", 0, 255);
        }

        return mb_substr($categoria, 0, 255);
    }

    public static function categoriaDesdeSolicitudCompra(SolicitudCompraAlistamiento $sol): string
    {
        $cat = mb_strtolower(trim((string) ($sol->categoria_item ?? '')));

        return match (true) {
            str_contains($cat, 'fluido'), str_contains($cat, 'mecán'), str_contains($cat, 'mecan'), str_contains($cat, 'aceite') => 'Mecánica / Taller',
            str_contains($cat, 'tapic'), str_contains($cat, 'volante'), str_contains($cat, 'plástic'), str_contains($cat, 'plastic'), str_contains($cat, 'lavado'), str_contains($cat, 'estét') => 'Estética / Tapicería / Lavado',
            str_contains($cat, 'placa'), str_contains($cat, 'matríc'), str_contains($cat, 'matric'), str_contains($cat, 'multa'), str_contains($cat, 'trámite') => 'Trámites / Matrícula / Multas',
            default => 'Repuestos',
        };
    }

    /**
     * Calcula todas las métricas financieras de un vehículo contra su precio de venta.
     *
     * @return array{
     *     costo_adquisicion: float,
     *     gastos_acumulados: float,
     *     costo_total_real: float,
     *     precio_venta: float,
     *     tipo_precio_venta: string,
     *     utilidad_neta: float,
     *     margen_porcentaje: float,
     *     estado_margen: string
     * }
     */
    public static function calcularMetricas(Vehiculo $vehiculo, ?Venta $ventaCerrada = null): array
    {
        $costoAdquisicion = round((float) ($vehiculo->costo_adquisicion ?? 0), 2);
        $gastosAcumulados = round((float) ($vehiculo->gastos_acumulados ?? 0), 2);
        $costoTotalReal = round($costoAdquisicion + $gastosAcumulados, 2);

        $esVendido = $ventaCerrada !== null;
        if ($esVendido) {
            $precioVenta = self::resolverPrecioVentaFinal($ventaCerrada);
        } else {
            $precioVenta = round((float) ($vehiculo->precio_venta ?? 0), 2);
        }

        $utilidadNeta = round($precioVenta - $costoTotalReal, 2);
        $margenPorcentaje = $precioVenta > 0
            ? round(($utilidadNeta / $precioVenta) * 100, 2)
            : 0.0;

        $estadoMargen = match (true) {
            $utilidadNeta < 0 => 'perdida',
            $margenPorcentaje < 10.0 => 'bajo',
            default => 'saludable',
        };

        return [
            'costo_adquisicion' => $costoAdquisicion,
            'gastos_acumulados' => $gastosAcumulados,
            'costo_total_real' => $costoTotalReal,
            'precio_venta' => $precioVenta,
            'tipo_precio_venta' => $esVendido ? 'vendido' : 'sugerido',
            'utilidad_neta' => $utilidadNeta,
            'margen_porcentaje' => $margenPorcentaje,
            'estado_margen' => $estadoMargen,
        ];
    }

    public static function resolverPrecioVentaFinal(Venta $venta): float
    {
        if ($venta->precio_acordado !== null && (float) $venta->precio_acordado > 0) {
            return round((float) $venta->precio_acordado, 2);
        }

        if ($venta->precio_venta !== null && (float) $venta->precio_venta > 0) {
            return round((float) $venta->precio_venta, 2);
        }

        return round((float) ($venta->precio_base ?? 0), 2);
    }
}

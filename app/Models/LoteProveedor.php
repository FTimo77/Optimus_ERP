<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LoteProveedor extends Model
{
    public const ESTADO_PENDIENTE = 'pendiente';

    public const ESTADO_PARCIAL = 'parcialmente_pagado';

    public const ESTADO_PAGADO = 'pagado';

    protected $table = 'lotes_proveedores';

    protected $fillable = [
        'numero_lote',
        'id_proveedor',
        'fecha_lote',
        'monto_total',
        'monto_pagado',
        'saldo_pendiente',
        'estado',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_lote' => 'date:Y-m-d',
            'monto_total' => 'decimal:2',
            'monto_pagado' => 'decimal:2',
            'saldo_pendiente' => 'decimal:2',
        ];
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'id_proveedor', 'id_proveedor');
    }

    public function vehiculos(): HasMany
    {
        return $this->hasMany(Vehiculo::class, 'id_lote_proveedor', 'id');
    }

    public function expedientes(): HasMany
    {
        return $this->hasMany(ValidacionDocumento::class, 'id_lote_proveedor', 'id');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(LotePagoProveedor::class, 'id_lote_proveedor', 'id');
    }

    public static function obtenerOCrear(int $idProveedor, Carbon $fecha): self
    {
        $fechaLote = $fecha->toDateString();
        $numeroLote = sprintf('LOT-%s-P%d', $fecha->format('Ymd'), $idProveedor);

        return self::query()->firstOrCreate(
            [
                'id_proveedor' => $idProveedor,
                'fecha_lote' => $fechaLote,
            ],
            [
                'numero_lote' => $numeroLote,
                'monto_total' => 0,
                'monto_pagado' => 0,
                'saldo_pendiente' => 0,
                'estado' => self::ESTADO_PENDIENTE,
            ],
        );
    }

    /**
     * Carga en una sola consulta los asientos contables de facturas de Validación de Documentos
     * para un conjunto de placas y/o IDs de expedientes.
     *
     * @param  list<string>  $placas
     * @param  list<int>  $expedienteIds
     * @return array{0: array<int, AsientoContable>, 1: array<string, AsientoContable>}
     */
    public static function cargarAsientosFacturasPorPlacasYExpedientes(array $placas, array $expedienteIds): array
    {
        if (! Schema::hasTable('asientos_contables') || ($placas === [] && $expedienteIds === [])) {
            return [[], []];
        }

        $asientos = AsientoContable::query()
            ->where(static function ($q) use ($placas, $expedienteIds): void {
                if ($expedienteIds !== []) {
                    $q->orWhere(static function ($sub) use ($expedienteIds): void {
                        $sub->where('referencia_tabla', 'validacion_documentos')
                            ->whereIn('referencia_id', $expedienteIds);
                    });
                }
                if ($placas !== []) {
                    $q->orWhere(static function ($sub) use ($placas): void {
                        $sub->whereIn('id_vehiculo', $placas)
                            ->where('origen_modulo', 'Validacion Documentos')
                            ->where('tipo_movimiento', AsientoContable::TIPO_CXP);
                    });
                }
            })
            ->where('estado', '!=', AsientoContable::ESTADO_ANULADO)
            ->orderByDesc('id')
            ->get([
                'id',
                'referencia_tabla',
                'referencia_id',
                'id_vehiculo',
                'numero_factura',
                'subtotal_0',
                'subtotal_iva',
                'valor_iva',
                'valor_retencion_ir',
                'valor_retencion_iva',
                'total_factura',
                'total_neto_a_pagar',
                'ruta_factura',
            ]);

        $porExpediente = [];
        $porPlaca = [];

        foreach ($asientos as $asiento) {
            if (
                $asiento->referencia_tabla === 'validacion_documentos'
                && $asiento->referencia_id !== null
                && ! isset($porExpediente[(int) $asiento->referencia_id])
            ) {
                $porExpediente[(int) $asiento->referencia_id] = $asiento;
            }
            if (
                is_string($asiento->id_vehiculo)
                && $asiento->id_vehiculo !== ''
                && ! isset($porPlaca[$asiento->id_vehiculo])
            ) {
                $porPlaca[$asiento->id_vehiculo] = $asiento;
            }
        }

        return [$porExpediente, $porPlaca];
    }

    /**
     * Calcula el desglose fiscal real desde `asientos_contables` (`total_neto = round(subtotal + iva - retencion, 2)`),
     * usando `costo_adquisicion` únicamente como respaldo cuando aún no existe factura/asiento contable.
     *
     * @return array{subtotal: float, iva: float, retencion: float, total_factura: float, total_neto: float, numero_factura: string|null, tiene_factura_asiento: bool, tiene_factura_subida: bool}
     */
    public static function calcularDesgloseFiscalVehiculo(?AsientoContable $asiento, float $costoAdquisicion): array
    {
        if ($asiento === null) {
            $base = round($costoAdquisicion, 2);

            return [
                'subtotal' => $base,
                'iva' => 0.0,
                'retencion' => 0.0,
                'total_factura' => $base,
                'total_neto' => $base,
                'numero_factura' => null,
                'tiene_factura_asiento' => false,
                'tiene_factura_subida' => false,
            ];
        }

        $iva = round((float) ($asiento->valor_iva ?? 0), 2);
        $retencion = round(
            (float) ($asiento->valor_retencion_ir ?? 0) + (float) ($asiento->valor_retencion_iva ?? 0),
            2,
        );
        $subtotal = round((float) ($asiento->subtotal_0 ?? 0) + (float) ($asiento->subtotal_iva ?? 0), 2);
        $totalFactura = round(
            (float) ($asiento->total_factura > 0 ? $asiento->total_factura : $costoAdquisicion),
            2,
        );
        if ($subtotal <= 0 && $totalFactura > 0) {
            $subtotal = max(0.0, round($totalFactura - $iva, 2));
        }

        $totalNeto = max(0.0, round($subtotal + $iva - $retencion, 2));

        $numeroFactura = is_string($asiento->numero_factura) && trim($asiento->numero_factura) !== ''
            ? trim($asiento->numero_factura)
            : null;
        $rutaFactura = is_string($asiento->ruta_factura) && trim($asiento->ruta_factura) !== ''
            ? trim($asiento->ruta_factura)
            : null;

        return [
            'subtotal' => $subtotal,
            'iva' => $iva,
            'retencion' => $retencion,
            'total_factura' => $totalFactura,
            'total_neto' => $totalNeto,
            'numero_factura' => $numeroFactura,
            'tiene_factura_asiento' => true,
            'tiene_factura_subida' => $rutaFactura !== null || $numeroFactura !== null,
        ];
    }

    /**
     * Recalcula `monto_total`, `monto_pagado`, `saldo_pendiente` y `estado` del lote.
     * Usa el total neto fiscal real (`Subtotal + IVA - Retención` desde `asientos_contables`,
     * con respaldo en `costo_adquisicion` solo si aún no existe factura/asiento).
     * Incluye vehículos creados y expedientes pendientes cuya placa aún no existe en `vehiculos`
     * (sin duplicar). Si se agrega un vehículo a un lote ya pagado, vuelve a `parcialmente_pagado`.
     */
    public function recalcularTotales(): self
    {
        $vehiculosLote = $this->vehiculos()->get(['id_vehiculo', 'costo_adquisicion']);
        $placasConVehiculo = $vehiculosLote->pluck('id_vehiculo')->all();

        $expedientesLote = Schema::hasColumn('validacion_documentos', 'id_lote_proveedor')
            ? $this->expedientes()
                ->where('estado_revision', '!=', 'rechazada')
                ->get(['id', 'placa', 'datos_ingreso'])
            : collect();

        $expedientesPorPlaca = $expedientesLote->keyBy(static fn ($e): string => (string) $e->placa);
        $todasLasPlacas = $vehiculosLote->pluck('id_vehiculo')
            ->merge($expedientesLote->pluck('placa'))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $todosLosExpIds = $expedientesLote->pluck('id')->filter()->values()->all();

        [$asientosPorExp, $asientosPorPlaca] = self::cargarAsientosFacturasPorPlacasYExpedientes(
            $todasLasPlacas,
            $todosLosExpIds,
        );

        $montoTotal = 0.0;

        foreach ($vehiculosLote as $veh) {
            $costo = round((float) ($veh->costo_adquisicion ?? 0), 2);
            $expAsociado = $expedientesPorPlaca->get($veh->id_vehiculo);
            $asiento = ($expAsociado !== null ? ($asientosPorExp[$expAsociado->id] ?? null) : null)
                ?? ($asientosPorPlaca[$veh->id_vehiculo] ?? null);
            $desglose = self::calcularDesgloseFiscalVehiculo($asiento, $costo);
            $montoTotal += $desglose['total_neto'];
        }

        foreach ($expedientesLote as $exp) {
            if (in_array($exp->placa, $placasConVehiculo, true)) {
                continue;
            }
            $datos = is_array($exp->datos_ingreso) ? $exp->datos_ingreso : [];
            $costo = round((float) ($datos['costo_adquisicion'] ?? 0), 2);
            $asiento = ($asientosPorExp[$exp->id] ?? null)
                ?? ($asientosPorPlaca[$exp->placa] ?? null);
            $desglose = self::calcularDesgloseFiscalVehiculo($asiento, $costo);
            $montoTotal += $desglose['total_neto'];
        }

        $montoTotal = round($montoTotal, 2);

        $tienePagosRegistrados = $this->pagos()->exists();
        $montoPagado = $tienePagosRegistrados
            ? round((float) $this->pagos()->where('estado', LotePagoProveedor::ESTADO_PAGADO)->sum('monto'), 2)
            : round((float) $this->monto_pagado, 2);

        $saldoPendiente = max(0.0, round($montoTotal - $montoPagado, 2));
        if ($montoTotal > 0 && $saldoPendiente <= 0.01) {
            $saldoPendiente = 0.0;
        }

        $estado = match (true) {
            $montoTotal > 0 && $saldoPendiente <= 0.01 => self::ESTADO_PAGADO,
            $montoPagado > 0.009 => self::ESTADO_PARCIAL,
            default => self::ESTADO_PENDIENTE,
        };

        $this->update([
            'monto_total' => $montoTotal,
            'monto_pagado' => $montoPagado,
            'saldo_pendiente' => $saldoPendiente,
            'estado' => $estado,
        ]);

        $this->sincronizarEstadosYSaldosVehiculos(
            $vehiculosLote,
            $expedientesPorPlaca,
            $asientosPorExp,
            $asientosPorPlaca,
        );

        return $this;
    }

    /**
     * Sincroniza `monto_pagado_proveedor`, `saldo_pendiente_proveedor` y `estado_pago_proveedor`
     * de cada vehículo del lote usando EXCLUSIVAMENTE sus asignaciones explícitas en `lote_pago_asignaciones`
     * (más pagos individuales directos heredados sin filas en `lote_pago_asignaciones`).
     * Nunca aplica cascada ni auto-asignación hacia vehículos no marcados manualmente.
     *
     * @param  \Illuminate\Support\Collection<int, Vehiculo>|null  $vehiculosLote
     * @param  \Illuminate\Support\Collection<string, ValidacionDocumento>|null  $expedientesPorPlaca
     * @param  array<int, AsientoContable>|null  $asientosPorExp
     * @param  array<string, AsientoContable>|null  $asientosPorPlaca
     * @return array<string, array{total_neto: float, monto_pagado: float, saldo_pendiente: float, estado_pago_proveedor: string}>
     */
    public function sincronizarEstadosYSaldosVehiculos(
        ?\Illuminate\Support\Collection $vehiculosLote = null,
        ?\Illuminate\Support\Collection $expedientesPorPlaca = null,
        ?array $asientosPorExp = null,
        ?array $asientosPorPlaca = null,
    ): array {
        if ($vehiculosLote === null) {
            $vehiculosLote = $this->vehiculos()->get([
                'id_vehiculo',
                'costo_adquisicion',
                'estado_pago_proveedor',
            ]);
        }

        if ($vehiculosLote->isEmpty()) {
            return [];
        }

        if ($expedientesPorPlaca === null) {
            $expedientesLote = Schema::hasColumn('validacion_documentos', 'id_lote_proveedor')
                ? $this->expedientes()
                    ->where('estado_revision', '!=', 'rechazada')
                    ->get(['id', 'placa', 'datos_ingreso'])
                : collect();
            $expedientesPorPlaca = $expedientesLote->keyBy(static fn ($e): string => (string) $e->placa);
        } else {
            $expedientesLote = $expedientesPorPlaca->values();
        }

        if ($asientosPorExp === null || $asientosPorPlaca === null) {
            $placas = $vehiculosLote->pluck('id_vehiculo')
                ->merge($expedientesLote->pluck('placa'))
                ->filter()
                ->unique()
                ->values()
                ->all();
            $expIds = $expedientesLote->pluck('id')->filter()->values()->all();
            [$asientosPorExp, $asientosPorPlaca] = self::cargarAsientosFacturasPorPlacasYExpedientes($placas, $expIds);
        }

        $pagosLote = $this->pagos()->get(['id', 'id_vehiculo', 'modalidad', 'monto', 'estado']);
        $pagosIds = $pagosLote->pluck('id')->all();

        $asignacionesPorPago = collect();
        $pagadoPorVehiculo = [];
        $tieneCreditoPendientePorVehiculo = [];

        if (Schema::hasTable('lote_pago_asignaciones') && $pagosIds !== []) {
            $asignaciones = DB::table('lote_pago_asignaciones')
                ->whereIn('lote_pago_id', $pagosIds)
                ->get(['lote_pago_id', 'vehiculo_id', 'monto']);

            $asignacionesPorPago = $asignaciones->groupBy('lote_pago_id');
            $pagosPorId = $pagosLote->keyBy('id');

            foreach ($asignaciones as $asig) {
                $pago = $pagosPorId->get($asig->lote_pago_id);
                if ($pago === null) {
                    continue;
                }
                $placa = (string) $asig->vehiculo_id;
                if ($pago->estado === LotePagoProveedor::ESTADO_PAGADO) {
                    $pagadoPorVehiculo[$placa] = round(($pagadoPorVehiculo[$placa] ?? 0.0) + (float) $asig->monto, 2);
                } elseif (in_array($pago->modalidad, ['credito_total', LotePagoProveedor::MODALIDAD_UNIFICADO], true)) {
                    $tieneCreditoPendientePorVehiculo[$placa] = true;
                }
            }
        }

        // Compatibilidad con pagos individuales previos registrados directamente con id_vehiculo sin filas en lote_pago_asignaciones
        $tienePagoLoteCompletoHeredadoSinAsignaciones = false;
        foreach ($pagosLote as $pago) {
            $tieneFilasAsignacion = $asignacionesPorPago->has($pago->id);
            if ($tieneFilasAsignacion) {
                continue;
            }
            if ($pago->id_vehiculo !== null && $pago->id_vehiculo !== '') {
                $placa = (string) $pago->id_vehiculo;
                if ($pago->estado === LotePagoProveedor::ESTADO_PAGADO) {
                    $pagadoPorVehiculo[$placa] = round(($pagadoPorVehiculo[$placa] ?? 0.0) + (float) $pago->monto, 2);
                } elseif (in_array($pago->modalidad, ['credito_total', LotePagoProveedor::MODALIDAD_UNIFICADO], true)) {
                    $tieneCreditoPendientePorVehiculo[$placa] = true;
                }
            } elseif (
                $pago->estado === LotePagoProveedor::ESTADO_PAGADO
                && $this->estado === self::ESTADO_PAGADO
            ) {
                $tienePagoLoteCompletoHeredadoSinAsignaciones = true;
            }
        }

        $tieneColsSaldos = Schema::hasColumn('vehiculos', 'monto_pagado_proveedor')
            && Schema::hasColumn('vehiculos', 'saldo_pendiente_proveedor');
        $tieneColEstado = Schema::hasColumn('vehiculos', 'estado_pago_proveedor');

        $resumen = [];

        foreach ($vehiculosLote as $veh) {
            $placa = (string) $veh->id_vehiculo;
            $costo = round((float) ($veh->costo_adquisicion ?? 0), 2);
            $expAsoc = $expedientesPorPlaca->get($placa);
            $asiento = ($expAsoc !== null ? ($asientosPorExp[$expAsoc->id] ?? null) : null)
                ?? ($asientosPorPlaca[$placa] ?? null);
            $desglose = self::calcularDesgloseFiscalVehiculo($asiento, $costo);
            $totalNeto = round((float) $desglose['total_neto'], 2);

            $pagado = round((float) ($pagadoPorVehiculo[$placa] ?? 0.0), 2);
            if ($pagado <= 0.0 && $tienePagoLoteCompletoHeredadoSinAsignaciones && $this->estado === self::ESTADO_PAGADO) {
                $pagado = $totalNeto;
            }
            if ($totalNeto > 0 && $pagado > $totalNeto) {
                $pagado = $totalNeto;
            }

            $saldo = max(0.0, round($totalNeto - $pagado, 2));
            if ($totalNeto > 0 && $saldo <= 0.01) {
                $saldo = 0.0;
            }

            if ($totalNeto > 0 && $saldo <= 0.01) {
                $estadoPago = self::ESTADO_PAGADO;
            } elseif ($pagado > 0.009) {
                $estadoPago = self::ESTADO_PARCIAL;
            } elseif (! empty($tieneCreditoPendientePorVehiculo[$placa])) {
                $estadoPago = 'credito';
            } else {
                $estadoPago = self::ESTADO_PENDIENTE;
            }

            $cambios = [];
            if ($tieneColsSaldos) {
                $cambios['monto_pagado_proveedor'] = $pagado;
                $cambios['saldo_pendiente_proveedor'] = $saldo;
            }
            if ($tieneColEstado) {
                $cambios['estado_pago_proveedor'] = $estadoPago;
            }

            if ($cambios !== []) {
                Vehiculo::query()->whereKey($placa)->update($cambios);
            }

            $resumen[$placa] = [
                'total_neto' => $totalNeto,
                'monto_pagado' => $pagado,
                'saldo_pendiente' => $saldo,
                'estado_pago_proveedor' => $estadoPago,
            ];
        }

        return $resumen;
    }

    public static function registrarVehiculoEnLote(
        int $idProveedor,
        Carbon $fecha,
        ?Vehiculo $vehiculo = null,
        ?ValidacionDocumento $expediente = null,
        ?User $usuario = null,
    ): ?self {
        if (! Schema::hasTable('lotes_proveedores')) {
            return null;
        }

        $lote = self::obtenerOCrear($idProveedor, $fecha);

        if ($expediente !== null && Schema::hasColumn('validacion_documentos', 'id_lote_proveedor')) {
            if ((int) $expediente->id_lote_proveedor !== $lote->id) {
                $expediente->update(['id_lote_proveedor' => $lote->id]);
            }
        }

        if ($vehiculo !== null && Schema::hasColumn('vehiculos', 'id_lote_proveedor')) {
            $cambios = [];
            if ((int) $vehiculo->id_lote_proveedor !== $lote->id) {
                $cambios['id_lote_proveedor'] = $lote->id;
            }
            if (Schema::hasColumn('vehiculos', 'estado_pago_proveedor') && empty($vehiculo->estado_pago_proveedor)) {
                $cambios['estado_pago_proveedor'] = self::ESTADO_PENDIENTE;
            }
            if ($cambios !== []) {
                $vehiculo->update($cambios);
            }

            $yaRegistradoKardex = Movimientos_vehiculo::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->where('descripcion', 'like', "%{$lote->numero_lote}%")
                ->exists();

            if (! $yaRegistradoKardex) {
                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Asignación a Lote de Proveedor']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario?->id,
                    'descripcion' => "Vehículo asignado automáticamente al lote de proveedor {$lote->numero_lote} (fecha {$lote->fecha_lote->format('Y-m-d')}).",
                    'fecha_movimiento' => now(),
                ]);
            }
        }

        return $lote->recalcularTotales();
    }
}

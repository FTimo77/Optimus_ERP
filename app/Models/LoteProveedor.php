<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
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
     * Recalcula `monto_total`, `monto_pagado`, `saldo_pendiente` y `estado` del lote.
     * Incluye vehículos creados y expedientes pendientes cuya placa aún no existe en `vehiculos`
     * (sin duplicar). Si se agrega un vehículo a un lote ya pagado, vuelve a `parcialmente_pagado`.
     */
    public function recalcularTotales(): self
    {
        $vehiculosLote = $this->vehiculos()->get(['id_vehiculo', 'costo_adquisicion']);
        $placasConVehiculo = $vehiculosLote->pluck('id_vehiculo')->all();

        $montoTotal = (float) $vehiculosLote->sum('costo_adquisicion');

        if (Schema::hasColumn('validacion_documentos', 'id_lote_proveedor')) {
            $expedientesSinVehiculo = $this->expedientes()
                ->where('estado_revision', '!=', 'rechazada')
                ->when($placasConVehiculo !== [], static fn ($q) => $q->whereNotIn('placa', $placasConVehiculo))
                ->get(['id', 'placa', 'datos_ingreso']);

            foreach ($expedientesSinVehiculo as $exp) {
                $datos = is_array($exp->datos_ingreso) ? $exp->datos_ingreso : [];
                $montoTotal += (float) ($datos['costo_adquisicion'] ?? 0);
            }
        }

        $montoTotal = round($montoTotal, 2);

        $tienePagosRegistrados = $this->pagos()->exists();
        $montoPagado = $tienePagosRegistrados
            ? round((float) $this->pagos()->where('estado', LotePagoProveedor::ESTADO_PAGADO)->sum('monto'), 2)
            : round((float) $this->monto_pagado, 2);

        $saldoPendiente = max(0.0, round($montoTotal - $montoPagado, 2));

        $estado = match (true) {
            $montoTotal > 0 && $saldoPendiente <= 0 => self::ESTADO_PAGADO,
            $montoPagado > 0 => self::ESTADO_PARCIAL,
            default => self::ESTADO_PENDIENTE,
        };

        $this->update([
            'monto_total' => $montoTotal,
            'monto_pagado' => $montoPagado,
            'saldo_pendiente' => $saldoPendiente,
            'estado' => $estado,
        ]);

        return $this;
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

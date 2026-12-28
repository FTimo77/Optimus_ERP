<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class OrdenPagoProveedor extends Model
{
    public const ESTADO_PENDIENTE = 'pendiente';

    public const ESTADO_PAGADO = 'pagado';

    public const ESTADO_ANULADO = 'anulado';

    /**
     * @var list<string>
     */
    public const ESTADOS = [
        self::ESTADO_PENDIENTE,
        self::ESTADO_PAGADO,
        self::ESTADO_ANULADO,
    ];

    protected $table = 'ordenes_pago_proveedores';

    protected $fillable = [
        'numero_orden',
        'vehiculo_id',
        'expediente_id',
        'proveedor_id',
        'notaria_id',
        'proveedor_origen_id',
        'tipo_contrato',
        'concepto',
        'monto',
        'estado',
        'fecha_emision',
        'fecha_pago',
        'ruta_comprobante_pago',
        'observaciones',
        'creado_por',
        'pagado_por',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'monto' => 'decimal:2',
            'fecha_emision' => 'datetime',
            'fecha_pago' => 'datetime',
        ];
    }

    public static function generarNumeroOrden(): string
    {
        $prefijo = 'OP-'.now()->format('Ymd').'-';
        $ultimoNumero = self::query()
            ->where('numero_orden', 'like', $prefijo.'%')
            ->orderByDesc('id')
            ->value('numero_orden');

        $secuencia = 1;
        if (is_string($ultimoNumero) && str_starts_with($ultimoNumero, $prefijo)) {
            $parte = (int) substr($ultimoNumero, strlen($prefijo));
            $secuencia = $parte + 1;
        }

        $candidato = $prefijo.str_pad((string) $secuencia, 4, '0', STR_PAD_LEFT);
        while (self::query()->where('numero_orden', $candidato)->exists()) {
            $candidato = $prefijo.strtoupper(Str::random(6));
        }

        return $candidato;
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id', 'id_proveedor');
    }

    public function notaria(): BelongsTo
    {
        return $this->belongsTo(Notaria::class, 'notaria_id', 'id');
    }

    public function proveedorOrigen(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_origen_id', 'id_proveedor');
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'vehiculo_id', 'id_vehiculo');
    }

    public function expediente(): BelongsTo
    {
        return $this->belongsTo(ValidacionDocumento::class, 'expediente_id');
    }

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function pagadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pagado_por');
    }
}

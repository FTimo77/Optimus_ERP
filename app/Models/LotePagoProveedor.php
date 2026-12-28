<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LotePagoProveedor extends Model
{
    public const ESTADO_PENDIENTE = 'pendiente';

    public const ESTADO_PAGADO = 'pagado';

    public const ESTADO_VENCIDO = 'vencido';

    /**
     * @var list<string>
     */
    public const MODALIDADES = [
        'contado_lote',
        'contado_vehiculo',
        '50_50',
        'credito_total',
    ];

    protected $table = 'lote_pagos_proveedores';

    protected $fillable = [
        'id_lote_proveedor',
        'id_vehiculo',
        'modalidad',
        'numero_cuota',
        'monto',
        'fecha_vencimiento',
        'fecha_pago',
        'hora_pago',
        'nombre_pagador',
        'numero_comprobante',
        'ruta_comprobante',
        'estado',
        'user_id',
        'datos_ocr_json',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'numero_cuota' => 'integer',
            'monto' => 'decimal:2',
            'fecha_vencimiento' => 'date:Y-m-d',
            'fecha_pago' => 'date:Y-m-d',
            'datos_ocr_json' => 'array',
        ];
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(LoteProveedor::class, 'id_lote_proveedor', 'id');
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegistroPago extends Model
{
    protected $table = 'registro_pagos';

    protected $fillable = [
        'modulo_origen',
        'referencia_id',
        'id_vehiculo',
        'proveedor_id',
        'user_id',
        'fecha_comprobante',
        'nombre_pagador',
        'numero_comprobante',
        'monto_comprobante',
        'banco_comprobante',
        'ruta_comprobante',
        'lectura_manual_forzada',
        'datos_ocr_comprobante',
        'observaciones',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_comprobante' => 'date:Y-m-d',
            'monto_comprobante' => 'decimal:2',
            'lectura_manual_forzada' => 'boolean',
            'datos_ocr_comprobante' => 'array',
        ];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id', 'id_proveedor');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

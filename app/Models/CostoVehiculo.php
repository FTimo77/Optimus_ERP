<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CostoVehiculo extends Model
{
    /**
     * Categorías oficiales de costos y gastos operativos por vehículo.
     *
     * @var list<string>
     */
    public const CATEGORIAS = [
        'Repuestos',
        'Mecánica / Taller',
        'Estética / Tapicería / Lavado',
        'Trámites / Matrícula / Multas',
        'Gastos Menores / Varios',
        'Adquisición',
    ];

    /**
     * Orígenes posibles del registro de gasto.
     *
     * @var list<string>
     */
    public const ORIGENES = [
        'Manual',
        'Compras',
        'Validación Documental',
        'Alistamiento',
        'Inventario',
    ];

    protected $table = 'costos_vehiculos';

    protected $fillable = [
        'id_vehiculo',
        'user_id',
        'proveedor_id',
        'categoria',
        'origen_modulo',
        'referencia_origen_id',
        'concepto',
        'monto',
        'fecha_pago',
        'nombre_pagador',
        'numero_comprobante',
        'numero_factura',
        'banco_comprobante',
        'ruta_comprobante',
        'ruta_factura',
        'lectura_manual_forzada',
        'datos_ocr_json',
        'observaciones',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'monto' => 'decimal:2',
            'fecha_pago' => 'date:Y-m-d',
            'lectura_manual_forzada' => 'boolean',
            'datos_ocr_json' => 'array',
        ];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id', 'id_proveedor');
    }
}

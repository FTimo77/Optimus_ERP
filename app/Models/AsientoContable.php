<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AsientoContable extends Model
{
    public const TIPO_EGRESO = 'egreso';

    public const TIPO_INGRESO = 'ingreso';

    public const TIPO_CXP = 'cxp';

    public const ESTADO_PENDIENTE = 'pendiente';

    public const ESTADO_PARCIAL = 'parcial';

    public const ESTADO_PAGADO = 'pagado';

    public const ESTADO_ANULADO = 'anulado';

    protected $table = 'asientos_contables';

    protected $fillable = [
        'tipo_movimiento',
        'origen_modulo',
        'referencia_tabla',
        'referencia_id',
        'id_vehiculo',
        'id_proveedor',
        'user_id',
        'numero_factura',
        'clave_acceso_sri',
        'fecha_emision_factura',
        'ruc_emisor',
        'razon_social_emisor',
        'subtotal_0',
        'subtotal_iva',
        'porcentaje_iva',
        'valor_iva',
        'total_factura',
        'retencion_ir_id',
        'valor_retencion_ir',
        'retencion_iva_id',
        'valor_retencion_iva',
        'numero_comprobante_retencion',
        'total_neto_a_pagar',
        'numero_comprobante',
        'fecha_hora_comprobante',
        'nombre_pagador',
        'beneficiario',
        'ruta_factura',
        'ruta_comprobante',
        'estado',
        'datos_ocr_json',
    ];

    protected function casts(): array
    {
        return [
            'fecha_emision_factura' => 'date',
            'fecha_hora_comprobante' => 'datetime',
            'subtotal_0' => 'decimal:2',
            'subtotal_iva' => 'decimal:2',
            'porcentaje_iva' => 'decimal:2',
            'valor_iva' => 'decimal:2',
            'total_factura' => 'decimal:2',
            'valor_retencion_ir' => 'decimal:2',
            'valor_retencion_iva' => 'decimal:2',
            'total_neto_a_pagar' => 'decimal:2',
            'datos_ocr_json' => 'array',
        ];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'id_proveedor', 'id_proveedor');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function retencionIr(): BelongsTo
    {
        return $this->belongsTo(ConfiguracionRetencion::class, 'retencion_ir_id');
    }

    public function retencionIva(): BelongsTo
    {
        return $this->belongsTo(ConfiguracionRetencion::class, 'retencion_iva_id');
    }
}

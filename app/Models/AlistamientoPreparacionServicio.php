<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlistamientoPreparacionServicio extends Model
{
    public const TIPOS = [
        'lavanderia' => 'Lavandería',
        'pintura' => 'Pintura',
        'electronica' => 'Electrónica',
        'mecanica' => 'Mecánica',
    ];

    public const TIPOS_ETAPA3 = [
        'pulido' => 'Pulido',
        'limpieza_interiores' => 'Limpieza de Interiores',
    ];

    public const TODOS_TIPOS = [
        'lavanderia' => 'Lavandería',
        'pintura' => 'Pintura',
        'electronica' => 'Electrónica',
        'mecanica' => 'Mecánica',
        'pulido' => 'Pulido',
        'limpieza_interiores' => 'Limpieza de Interiores',
    ];

    public const ESTADOS = [
        'pendiente',
        'en_proceso',
        'saldado',
        'no_aplica',
    ];

    protected $table = 'alistamiento_preparacion_servicios';

    protected $fillable = [
        'id_vehiculo',
        'orden_alistamiento_id',
        'tipo_servicio',
        'es_opcional',
        'proveedor_nombre',
        'proveedor_id',
        'proveedor_lavanderia_id',
        'proveedor_pintura_id',
        'proveedor_pulido_id',
        'proveedor_limpieza_interiores_id',
        'cantidad_piezas',
        'items_arrastrados_conductor',
        'descripcion_trabajo',
        'estado',
        'ubicacion_movimiento_id',
        'fecha_inicio_proceso',
        'fecha_finalizacion',
        'monto_final',
        'numero_factura',
        'ruta_factura',
        'ruta_comprobante',
        'fecha_comprobante',
        'nombre_pagador',
        'numero_comprobante',
        'banco_comprobante',
        'lectura_manual_forzada',
        'datos_ocr_json',
        'saldado_por_user_id',
        'fecha_saldado',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'es_opcional' => 'boolean',
            'cantidad_piezas' => 'integer',
            'items_arrastrados_conductor' => 'array',
            'monto_final' => 'decimal:2',
            'fecha_comprobante' => 'date:Y-m-d',
            'lectura_manual_forzada' => 'boolean',
            'datos_ocr_json' => 'array',
            'fecha_saldado' => 'datetime',
            'fecha_inicio_proceso' => 'datetime',
            'fecha_finalizacion' => 'datetime',
            'proveedor_id' => 'integer',
            'ubicacion_movimiento_id' => 'integer',
        ];
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id', 'id_proveedor');
    }

    public function ubicacionMovimiento(): BelongsTo
    {
        return $this->belongsTo(UbicacionMovimiento::class, 'ubicacion_movimiento_id');
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function ordenAlistamiento(): BelongsTo
    {
        return $this->belongsTo(AlistamientoVehiculo::class, 'orden_alistamiento_id', 'id_alistamiento');
    }

    public function proveedorLavanderia(): BelongsTo
    {
        return $this->belongsTo(ProveedorLavanderia::class, 'proveedor_lavanderia_id');
    }

    public function proveedorPintura(): BelongsTo
    {
        return $this->belongsTo(ProveedorPintura::class, 'proveedor_pintura_id');
    }

    public function proveedorPulido(): BelongsTo
    {
        return $this->belongsTo(ProveedorPulido::class, 'proveedor_pulido_id');
    }

    public function proveedorLimpiezaInteriores(): BelongsTo
    {
        return $this->belongsTo(ProveedorLimpiezaInteriores::class, 'proveedor_limpieza_interiores_id');
    }

    public function saldadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saldado_por_user_id');
    }

    public function categoriaCostoVehiculo(): string
    {
        return in_array($this->tipo_servicio, ['lavanderia', 'pintura', 'pulido', 'limpieza_interiores'], true)
            ? 'Estética / Tapicería / Lavado'
            : 'Mecánica / Taller';
    }
}

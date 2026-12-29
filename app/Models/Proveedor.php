<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Proveedor extends Model
{
    public const TIPOS = [
        'Vehiculo' => 'Vehículo / Concesionario',
        'Notaria' => 'Notaría',
        'Repuestos' => 'Repuestos',
        'Taller_Externo' => 'Taller Externo',
        'Servicios' => 'Servicios',
        'Otro' => 'Otro',
    ];

    protected $table = 'proveedores';

    protected $primaryKey = 'id_proveedor';

    protected $fillable = [
        'tipo',
        'es_tipo_banco',
        'notaria_id',
        'retencion_ir_id',
        'retencion_iva_id',
        'ruc_cedula',
        'nombre',
        'representante_legal',
        'telefono',
        'email',
        'direccion',
        'ciudad',
        'lugares_retiro',
        'ruta_cedula_ruc',
        'ruta_nombramiento_contrato',
        'ruta_certificado_bancario',
        // Compatibilidad con columnas previas
        'cedula',
        'correo',
        'ruta_cedula',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'es_tipo_banco' => 'boolean',
            'lugares_retiro' => 'array',
        ];
    }

    public function vehiculos(): HasMany
    {
        return $this->hasMany(Vehiculo::class, 'id_proveedor', 'id_proveedor');
    }

    public function notaria(): BelongsTo
    {
        return $this->belongsTo(Notaria::class, 'notaria_id', 'id');
    }

    public function retencionIr(): BelongsTo
    {
        return $this->belongsTo(ConfiguracionRetencion::class, 'retencion_ir_id', 'id');
    }

    public function retencionIva(): BelongsTo
    {
        return $this->belongsTo(ConfiguracionRetencion::class, 'retencion_iva_id', 'id');
    }

    public function tarifas(): HasMany
    {
        return $this->hasMany(ProveedorTarifa::class, 'proveedor_id', 'id_proveedor');
    }

    public function ordenesPago(): HasMany
    {
        return $this->hasMany(OrdenPagoProveedor::class, 'proveedor_id', 'id_proveedor');
    }

    public function lotes(): HasMany
    {
        return $this->hasMany(LoteProveedor::class, 'id_proveedor', 'id_proveedor');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Proveedor extends Model
{
    public const TIPOS = [
        'Vehiculo' => 'Vehículo / Concesionario',
        'Repuestos' => 'Repuestos',
        'Taller_Externo' => 'Taller Externo',
        'Servicios' => 'Servicios',
        'Otro' => 'Otro',
    ];

    protected $table = 'proveedores';

    protected $primaryKey = 'id_proveedor';

    protected $fillable = [
        'tipo',
        'ruc_cedula',
        'nombre',
        'representante_legal',
        'telefono',
        'email',
        'direccion',
        'ciudad',
        'ruta_cedula_ruc',
        'ruta_nombramiento_contrato',
        'ruta_certificado_bancario',
        // Compatibilidad con columnas previas
        'cedula',
        'correo',
        'ruta_cedula',
    ];

    public function vehiculos(): HasMany
    {
        return $this->hasMany(Vehiculo::class, 'id_proveedor', 'id_proveedor');
    }
}

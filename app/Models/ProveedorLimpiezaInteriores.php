<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProveedorLimpiezaInteriores extends Model
{
    protected $table = 'proveedores_limpieza_interiores';

    protected $fillable = [
        'nombre',
        'ruc_ci',
        'telefono',
        'direccion',
        'tarifa_referencial',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tarifa_referencial' => 'decimal:2',
            'activo' => 'boolean',
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProveedorPintura extends Model
{
    protected $table = 'proveedores_pintura';

    protected $fillable = [
        'nombre',
        'ruc_ci',
        'telefono',
        'direccion',
        'tarifa_por_pieza',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tarifa_por_pieza' => 'decimal:2',
            'activo' => 'boolean',
        ];
    }
}

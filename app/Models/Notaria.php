<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Notaria extends Model
{
    protected $table = 'notarias';

    protected $fillable = [
        'nombre',
        'numero_notaria',
        'ciudad',
        'ruc',
        'direccion',
        'telefono',
        'correo',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
        ];
    }

    public function proveedores(): HasMany
    {
        return $this->hasMany(Proveedor::class, 'notaria_id', 'id');
    }

    public function tarifas(): HasMany
    {
        return $this->hasMany(NotariaTarifa::class, 'notaria_id', 'id');
    }

    public function ordenesPago(): HasMany
    {
        return $this->hasMany(OrdenPagoProveedor::class, 'notaria_id', 'id');
    }
}

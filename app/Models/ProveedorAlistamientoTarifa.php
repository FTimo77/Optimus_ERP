<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProveedorAlistamientoTarifa extends Model
{
    protected $table = 'proveedor_alistamiento_tarifas';

    protected $fillable = [
        'proveedor_tipo',
        'proveedor_id',
        'id_clase',
        'modalidad_cobro',
        'precio_unitario',
        'precio_esponja',
        'descripcion_item',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'proveedor_id' => 'integer',
            'id_clase' => 'integer',
            'precio_unitario' => 'decimal:2',
            'precio_esponja' => 'decimal:2',
        ];
    }

    public function claseVehiculo(): BelongsTo
    {
        return $this->belongsTo(Clase_Vehiculo::class, 'id_clase', 'id_clase');
    }
}

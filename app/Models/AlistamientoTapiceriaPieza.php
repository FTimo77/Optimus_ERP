<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlistamientoTapiceriaPieza extends Model
{
    protected $table = 'alistamiento_tapiceria_piezas';

    protected $fillable = [
        'clave',
        'nombre',
        'proveedor_id',
        'tarifa_unitaria_proveedor',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tarifa_unitaria_proveedor' => 'decimal:2',
            'activo' => 'boolean',
        ];
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id', 'id_proveedor');
    }
}

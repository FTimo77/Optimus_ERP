<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlistamientoServicioFijo extends Model
{
    protected $table = 'alistamiento_servicios_fijos';

    protected $fillable = [
        'clave',
        'nombre',
        'proveedor_id',
        'valor_fijo',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'valor_fijo' => 'decimal:2',
            'activo' => 'boolean',
        ];
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id', 'id_proveedor');
    }
}

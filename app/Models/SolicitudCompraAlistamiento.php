<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SolicitudCompraAlistamiento extends Model
{
    protected $table = 'solicitudes_compra_alistamiento';

    protected $fillable = [
        'id_vehiculo',
        'placa_referencia',
        'id_alistamiento',
        'solicitante_user_id',
        'items_faltantes',
        'observaciones',
        'estado',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'items_faltantes' => 'array',
        ];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function alistamiento(): BelongsTo
    {
        return $this->belongsTo(AlistamientoVehiculo::class, 'id_alistamiento', 'id_alistamiento');
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitante_user_id');
    }
}

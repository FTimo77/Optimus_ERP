<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BodegaSolicitudRecepcion extends Model
{
    protected $table = 'bodega_solicitudes_recepcion';

    protected $fillable = [
        'id_vehiculo',
        'orden_alistamiento_id',
        'conductor_user_id',
        'bodeguero_user_id',
        'estado',
        'items_reportados',
        'observaciones_conductor',
        'observaciones_bodega',
        'fecha_recepcion',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'items_reportados' => 'array',
            'fecha_recepcion' => 'datetime',
        ];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function ordenAlistamiento(): BelongsTo
    {
        return $this->belongsTo(AlistamientoVehiculo::class, 'orden_alistamiento_id', 'id_alistamiento');
    }

    public function conductor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'conductor_user_id');
    }

    public function bodeguero(): BelongsTo
    {
        return $this->belongsTo(User::class, 'bodeguero_user_id');
    }

    public function elementos(): HasMany
    {
        return $this->hasMany(BodegaElemento::class, 'solicitud_recepcion_id');
    }
}

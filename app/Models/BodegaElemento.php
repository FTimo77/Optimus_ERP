<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BodegaElemento extends Model
{
    public const ESTADOS_FISICOS = ['Bueno', 'Regular', 'Dañado', 'Incompleto'];

    protected $table = 'bodega_elementos';

    protected $fillable = [
        'id_vehiculo',
        'solicitud_recepcion_id',
        'codigo_interno',
        'nombre',
        'categoria',
        'cantidad',
        'estado_fisico',
        'ubicacion_bodega',
        'ubicacion_actual',
        'en_custodia',
        'observaciones',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cantidad' => 'integer',
            'en_custodia' => 'boolean',
        ];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function solicitudRecepcion(): BelongsTo
    {
        return $this->belongsTo(BodegaSolicitudRecepcion::class, 'solicitud_recepcion_id');
    }

    public function movimientosKardex(): HasMany
    {
        return $this->hasMany(BodegaKardex::class, 'bodega_elemento_id');
    }
}

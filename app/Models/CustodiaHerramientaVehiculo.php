<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustodiaHerramientaVehiculo extends Model
{
    protected $table = 'custodia_herramientas_vehiculos';

    protected $fillable = [
        'id_vehiculo',
        'estado',
        'usuario_entrega_id',
        'usuario_recepcion_id',
        'patio_destino_id',
        'elementos_ids',
        'elementos_recibidos_ids',
        'observacion',
        'observacion_recepcion',
        'solicitado_en',
        'recibido_en',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'elementos_ids' => 'array',
            'elementos_recibidos_ids' => 'array',
            'solicitado_en' => 'datetime',
            'recibido_en' => 'datetime',
        ];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function usuarioEntrega(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_entrega_id');
    }

    public function usuarioRecepcion(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_recepcion_id');
    }

    public function patioDestino(): BelongsTo
    {
        return $this->belongsTo(Patio::class, 'patio_destino_id', 'id_patio');
    }
}

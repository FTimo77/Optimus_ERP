<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlistamientoInternoOrden extends Model
{
    public const MODULO_INTERNO = 'interno';

    public const MODULO_EXTERNO = 'externo';

    public const ESTADO_PENDIENTE = 'pendiente';

    public const ESTADO_EN_PROCESO = 'en_proceso';

    public const ESTADO_COMPLETADO = 'completado';

    public const CAPACIDAD_DIARIA_MINUTOS = 480;

    protected $table = 'alistamiento_interno_ordenes';

    protected $fillable = [
        'id_vehiculo',
        'modulo',
        'estado',
        'fecha_planificada',
        'minutos_estimados',
        'detalle_orden_trabajo',
        'requiere_lijado',
        'tipo_pulido_externo',
        'requiere_pintura',
        'piezas_pintura',
        'observaciones',
        'user_id',
        'completado_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_planificada' => 'date',
            'minutos_estimados' => 'integer',
            'detalle_orden_trabajo' => 'array',
            'requiere_lijado' => 'boolean',
            'requiere_pintura' => 'boolean',
            'piezas_pintura' => 'array',
            'completado_at' => 'datetime',
        ];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

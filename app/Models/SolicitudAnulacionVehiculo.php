<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SolicitudAnulacionVehiculo extends Model
{
    public const ESTADO_PENDIENTE_CONTABILIDAD = 'pendiente_contabilidad';

    public const ESTADO_PENDIENTE_ADMIN = 'pendiente_admin';

    public const ESTADO_APROBADA = 'aprobada';

    public const ESTADO_RECHAZADA = 'rechazada';

    /**
     * @var list<string>
     */
    public const ESTADOS_ACTIVOS = [
        self::ESTADO_PENDIENTE_CONTABILIDAD,
        self::ESTADO_PENDIENTE_ADMIN,
    ];

    protected $table = 'solicitudes_anulacion_vehiculo';

    protected $fillable = [
        'id_vehiculo',
        'solicitado_por_user_id',
        'motivo',
        'estado',
        'aprobado_contabilidad_user_id',
        'aprobado_contabilidad_at',
        'aprobado_admin_user_id',
        'aprobado_admin_at',
        'rechazado_por_user_id',
        'observacion_rechazo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'aprobado_contabilidad_at' => 'datetime',
            'aprobado_admin_at' => 'datetime',
        ];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitado_por_user_id');
    }

    public function aprobadoContabilidadPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobado_contabilidad_user_id');
    }

    public function aprobadoAdminPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobado_admin_user_id');
    }

    public function rechazadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rechazado_por_user_id');
    }
}

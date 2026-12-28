<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UbicacionMovimiento extends Model
{
    public const TIPO_PATIO = 'patio';

    public const TIPO_BODEGA = 'bodega';

    public const TIPO_PROVEEDOR_SERVICIO = 'proveedor_servicio';

    public const TIPOS_UBICACION = [
        self::TIPO_PATIO,
        self::TIPO_BODEGA,
        self::TIPO_PROVEEDOR_SERVICIO,
    ];

    public const ROL_JEFE_ALISTAMIENTO = 'jefe_alistamiento';

    public const ROL_JEFE_PATIO = 'jefe_patio';

    public const ESTADO_PENDIENTE_APROBACION = 'pendiente_aprobacion';

    public const ESTADO_AUTORIZADO_EN_TRASLADO = 'autorizado_en_traslado';

    public const ESTADO_COMPLETADO = 'completado';

    public const ESTADO_RECHAZADO = 'rechazado';

    public const ESTADOS = [
        self::ESTADO_PENDIENTE_APROBACION,
        self::ESTADO_AUTORIZADO_EN_TRASLADO,
        self::ESTADO_COMPLETADO,
        self::ESTADO_RECHAZADO,
    ];

    protected $table = 'ubicacion_movimientos';

    protected $fillable = [
        'vehiculo_id',
        'ubicacion_origen_tipo',
        'ubicacion_origen_id',
        'ubicacion_origen_nombre',
        'ubicacion_destino_tipo',
        'ubicacion_destino_id',
        'ubicacion_destino_nombre',
        'solicitado_por',
        'autorizado_por',
        'rol_autorizador_requerido',
        'responsable_traslado_id',
        'estado',
        'motivo',
        'observaciones',
        'fecha_solicitud',
        'fecha_autorizacion',
        'fecha_entrega',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ubicacion_origen_id' => 'integer',
            'ubicacion_destino_id' => 'integer',
            'solicitado_por' => 'integer',
            'autorizado_por' => 'integer',
            'responsable_traslado_id' => 'integer',
            'fecha_solicitud' => 'datetime',
            'fecha_autorizacion' => 'datetime',
            'fecha_entrega' => 'datetime',
        ];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'vehiculo_id', 'id_vehiculo');
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitado_por');
    }

    public function autorizador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'autorizado_por');
    }

    public function responsableTraslado(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_traslado_id');
    }
}

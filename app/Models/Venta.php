<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Venta extends Model
{
    /**
     * Documentos físicos base requeridos en toda venta (Contado y Crédito).
     *
     * @var array<string, string>
     */
    public const DOCUMENTOS_ENTREGA_BASE = [
        'constancia_venta' => 'Constancia de venta',
        'uafe' => 'UAFE',
        'acta_entrega' => 'Acta de entrega',
        'contrato_compra_venta' => 'Contrato de compra y venta',
    ];

    /**
     * Documentos físicos adicionales exclusivos para ventas a Crédito.
     *
     * @var array<string, string>
     */
    public const DOCUMENTOS_ENTREGA_CREDITO = [
        'pagare' => 'Pagaré',
        'letra_cambio' => 'Letra de cambio',
    ];

    protected $table = 'ventas';

    protected $primaryKey = 'id_venta';

    protected $fillable = [
        'id_cliente',
        'id_vehiculo',
        'id_user',
        'id_metodo_pago',
        'id_fuente_venta',
        'tipo_operacion',
        'precio_base',
        'precio_acordado',
        'requiere_aprobacion_descuento',
        'estado_aprobacion_descuento',
        'motivo_descuento',
        'comentario_aprobacion_descuento',
        'aprobado_descuento_por',
        'aprobado_descuento_en',
        'fecha_venta',
        'precio_venta',
        'estado',
        'forma_pago',
        'modalidad_credito',
        'cuota_mensual_credito',
        'meses_credito',
        'fecha_siguiente_pago_credito',
        'plan_cuotas_credito',
        'requiere_aprobacion_credito',
        'estado_aprobacion_credito',
        'comentario_aprobacion_credito',
        'aprobado_credito_por',
        'aprobado_credito_en',
        'fecha_vencimiento_credito',
        'observaciones_credito',
        'ruta_cedula_comprador',
        'datos_cedula_comprador',
        'ruta_constancia_generada',
        'detalles_negociacion',
        'ruta_acta_entrega',
        'entrega_documentacion_fisica',
        'utilidad_neta',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_venta' => 'date:Y-m-d',
            'fecha_vencimiento_credito' => 'date:Y-m-d',
            'fecha_siguiente_pago_credito' => 'date:Y-m-d',
            'aprobado_descuento_en' => 'datetime',
            'aprobado_credito_en' => 'datetime',
            'requiere_aprobacion_descuento' => 'boolean',
            'requiere_aprobacion_credito' => 'boolean',
            'precio_base' => 'decimal:2',
            'precio_acordado' => 'decimal:2',
            'precio_venta' => 'decimal:2',
            'cuota_mensual_credito' => 'decimal:2',
            'meses_credito' => 'integer',
            'plan_cuotas_credito' => 'array',
            'entrega_documentacion_fisica' => 'array',
            'datos_cedula_comprador' => 'encrypted:array',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'id_cliente', 'id_cliente');
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_user', 'id');
    }

    public function aprobadorDescuento(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobado_descuento_por', 'id');
    }

    public function aprobadorCredito(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobado_credito_por', 'id');
    }

    public function metodo_pago(): BelongsTo
    {
        return $this->belongsTo(Metodo_pago::class, 'id_metodo_pago', 'id_metodo_pago');
    }

    public function fuenteVenta(): BelongsTo
    {
        return $this->belongsTo(FuenteVenta::class, 'id_fuente_venta', 'id_fuente_venta');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(PagoVenta::class, 'id_venta', 'id_venta');
    }

    public function credito(): HasOne
    {
        return $this->hasOne(Credito::class, 'id_venta', 'id_venta')
            ->latestOfMany('id_credito');
    }

    public function cuotasCredito(): HasMany
    {
        return $this->hasMany(CuotaCredito::class, 'id_venta', 'id_venta')
            ->orderBy('numero_cuota');
    }

    public function esVentaCredito(): bool
    {
        if (strtolower(trim((string) ($this->forma_pago ?? ''))) === 'credito') {
            return true;
        }

        if ($this->relationLoaded('credito')) {
            return $this->credito !== null;
        }

        return $this->credito()->exists();
    }

    /**
     * @return array<string, string>
     */
    public function documentosRequeridosEntrega(?bool $esCredito = null): array
    {
        $credito = $esCredito ?? $this->esVentaCredito();

        return $credito
            ? [...self::DOCUMENTOS_ENTREGA_BASE, ...self::DOCUMENTOS_ENTREGA_CREDITO]
            : self::DOCUMENTOS_ENTREGA_BASE;
    }
}

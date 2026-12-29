<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Vehiculo extends Model
{
    protected $primaryKey = 'id_vehiculo';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id_vehiculo',
        'id_marca',
        'id_clase',
        'id_pais',
        'id_color',
        'id_tipo_combustible',
        'id_transmision',
        'id_tipo_vehiculo',
        'id_servicio',
        'id_tipo_contrato',
        'metodo_ingreso',
        'es_ingreso_lote',
        'id_patio',
        'ubicacion_actual_tipo',
        'ubicacion_actual_nombre',
        'id_estado',
        'id_proveedor',
        'id_lote_proveedor',
        'monto_pagado_proveedor',
        'saldo_pendiente_proveedor',
        'estado_pago_proveedor',
        'id_cliente_vendedor',
        'modelo',
        'anio',
        'motor',
        'chasis',
        'cilindraje',
        'kilometraje',
        'costo_adquisicion',
        'tiene_descuento_multas',
        'descuento_multas',
        'gastos_acumulados',
        'precio_venta',
        'precio_final',
        'ruta_matricula',
        'ultimo_anio_matricula_pagada',
        'matricula_pagada_en',
        'matricula_caducada_notificada_anio',
        'fecha_revision',
        'fecha_caducidad_revision',
        'lugar_revision',
        'lugar_matricula',
        'lugar_matricula_cuv',
        'lugar_emision_cuv',
        'lugar_retiro',
        'usuario_conductor_id',
        'usuario_alistamiento_id',
        'cantidad_llaves_confirmadas',
        'llaves_en_posesion',
        'cantidad_llaves_fisicas',
        'recibio_duplicado',
        'tiene_segunda_llave',
        'estado_duplicado_llave',
        'fecha_recepcion_llaves',
        'observacion_llaves',
        'traspaso_propietario_verificado',
        'traspaso_verificado_at',
        'traspaso_verificado_por_user_id',
        'ultimo_propietario_consultado',
        'solicitar_matricula',
        'matricula_tramite_saldada',
        'monto_tramite_matricula',
        'ruta_comprobante_tramite_matricula',
        'matricula_actualizada_at',
        'ruta_matricula_actualizada',
        'solicitar_transferencia',
        'transferencia_tramite_saldada',
        'monto_tramite_transferencia',
        'ruta_comprobante_tramite_transferencia',
        'transferencia_empresa_verificada',
        'transferencia_empresa_verificada_at',
        'propietario_empresa_confirmado',
        'contrato_en_posesion',
        'contrato_posesion_at',
        'contrato_posesion_user_id',
        'ya_en_concesionario',
        'llaves_recibidas_asesor',
        'documentos_recibidos_asesor',
        'checklist_recepcion_asesor_user_id',
        'checklist_recepcion_asesor_at',
        'orden_entrega_docs_generada',
        'orden_entrega_docs_at',
        'orden_entrega_docs_recibido_por',
        'facturado',
        'factura_pendiente',
        'fecha_facturacion',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'costo_adquisicion' => 'decimal:2',
            'monto_pagado_proveedor' => 'decimal:2',
            'saldo_pendiente_proveedor' => 'decimal:2',
            'tiene_descuento_multas' => 'boolean',
            'descuento_multas' => 'decimal:2',
            'gastos_acumulados' => 'decimal:2',
            'precio_venta' => 'decimal:2',
            'precio_final' => 'decimal:2',
            'ultimo_anio_matricula_pagada' => 'integer',
            'matricula_pagada_en' => 'datetime',
            'matricula_caducada_notificada_anio' => 'integer',
            'fecha_revision' => 'datetime',
            'fecha_caducidad_revision' => 'date:Y-m-d',
            'cantidad_llaves_confirmadas' => 'integer',
            'llaves_en_posesion' => 'boolean',
            'cantidad_llaves_fisicas' => 'integer',
            'recibio_duplicado' => 'boolean',
            'tiene_segunda_llave' => 'boolean',
            'fecha_recepcion_llaves' => 'datetime',
            'traspaso_propietario_verificado' => 'boolean',
            'traspaso_verificado_at' => 'datetime',
            'solicitar_matricula' => 'boolean',
            'matricula_tramite_saldada' => 'boolean',
            'monto_tramite_matricula' => 'decimal:2',
            'matricula_actualizada_at' => 'datetime',
            'solicitar_transferencia' => 'boolean',
            'transferencia_tramite_saldada' => 'boolean',
            'monto_tramite_transferencia' => 'decimal:2',
            'transferencia_empresa_verificada' => 'boolean',
            'transferencia_empresa_verificada_at' => 'datetime',
            'contrato_en_posesion' => 'boolean',
            'contrato_posesion_at' => 'datetime',
            'ya_en_concesionario' => 'boolean',
            'llaves_recibidas_asesor' => 'integer',
            'documentos_recibidos_asesor' => 'array',
            'checklist_recepcion_asesor_at' => 'datetime',
            'orden_entrega_docs_generada' => 'boolean',
            'orden_entrega_docs_at' => 'datetime',
            'es_ingreso_lote' => 'boolean',
            'facturado' => 'boolean',
            'factura_pendiente' => 'boolean',
            'fecha_facturacion' => 'datetime',
        ];
    }

    /**
     * @param  Builder<Vehiculo>  $query
     * @return Builder<Vehiculo>
     */
    public function scopeFacturados(Builder $query): Builder
    {
        return $query->where('facturado', true);
    }

    public function marca()
    {
        return $this->belongsTo(Marca_vehiculo::class, 'id_marca', 'id_marca');
    }

    public function clase()
    {
        return $this->belongsTo(Clase_Vehiculo::class, 'id_clase', 'id_clase');
    }

    public function pais()
    {
        return $this->belongsTo(Pais::class, 'id_pais', 'id_pais');
    }

    public function color()
    {
        return $this->belongsTo(Color_vehiculo::class, 'id_color', 'id_color');
    }

    public function tipo_combustible()
    {
        return $this->belongsTo(Tipo_combustible::class, 'id_tipo_combustible', 'id_tipo_combustible');
    }

    public function transmision()
    {
        return $this->belongsTo(Transmision::class, 'id_transmision', 'id_transmision');
    }

    public function patio()
    {
        return $this->belongsTo(Patio::class, 'id_patio', 'id_patio');
    }

    public function loteProveedor()
    {
        return $this->belongsTo(LoteProveedor::class, 'id_lote_proveedor', 'id');
    }

    public function estado()
    {
        return $this->belongsTo(Estado_vehiculo::class, 'id_estado', 'id_estado');
    }

    public function proveedor()
    {
        return $this->belongsTo(Proveedor::class, 'id_proveedor', 'id_proveedor');
    }

    public function clienteVendedor(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'id_cliente_vendedor', 'id_cliente');
    }

    public function tipoVehiculo(): BelongsTo
    {
        return $this->belongsTo(TipoVehiculo::class, 'id_tipo_vehiculo', 'id_tipo_vehiculo');
    }

    public function servicio(): BelongsTo
    {
        return $this->belongsTo(Servicio::class, 'id_servicio', 'id_servicio');
    }

    public function imagenPrincipal(): HasOne
    {
        return $this->hasOne(Imagen_vehiculo::class, 'id_vehiculo', 'id_vehiculo')
            ->where('es_principal', true);
    }

    public function multas(): HasMany
    {
        return $this->hasMany(MultaVehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function custodias(): HasMany
    {
        return $this->hasMany(CustodiaDocumentoVehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function credito(): HasOne
    {
        return $this->hasOne(Credito::class, 'id_vehiculo', 'id_vehiculo')
            ->whereNull('id_venta');
    }

    public function creditoVenta(): HasOne
    {
        return $this->hasOne(Credito::class, 'id_vehiculo', 'id_vehiculo')
            ->whereNotNull('id_venta')
            ->latestOfMany('id_credito');
    }

    public function creditos(): HasMany
    {
        return $this->hasMany(Credito::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(PagoVehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function tipoContrato(): BelongsTo
    {
        return $this->belongsTo(TipoContrato::class, 'id_tipo_contrato', 'id_tipo_contrato');
    }

    public function documentos(): HasOne
    {
        return $this->hasOne(Documentos_vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function alistamiento(): HasOne
    {
        return $this->hasOne(AlistamientoVehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function usuarioConductor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_conductor_id');
    }

    public function usuarioPosesionContrato(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contrato_posesion_user_id');
    }

    public function asesorChecklistRecepcion(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checklist_recepcion_asesor_user_id');
    }

    public function receptorOrdenEntregaDocs(): BelongsTo
    {
        return $this->belongsTo(User::class, 'orden_entrega_docs_recibido_por');
    }

    public function costos(): HasMany
    {
        return $this->hasMany(CostoVehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function ventas(): HasMany
    {
        return $this->hasMany(Venta::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function ubicacionMovimientos(): HasMany
    {
        return $this->hasMany(UbicacionMovimiento::class, 'vehiculo_id', 'id_vehiculo');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Documentos_vehiculo extends Model
{
    protected $primaryKey = 'id_documento_vehiculo';

    protected $fillable = [
        'id_vehiculo',
        'id_tipo_contrato',
        'ruta_contrato',
        'ruta_contrato_2',
        'ruta_matricula',
        'ruta_matricula_actualizada_pdf',
        'ruta_revision',
        'ruta_cuv',
        'ruta_comprobante_pago',
        'ruta_impronta',
        'ruta_constancia',
        'ruta_acta_entrega',
        'ruta_factura',
        'generacion_actas',
        'firma_nosotros',
        'firma_proveedor',
        'contrato_en_oficina',
        'contrato_posesion_at',
        'contrato_posesion_user_id',
        'observacion_firmas',
        'firmas_actualizado_por',
        'firmas_actualizado_en',
        'requiere_transferencia_dominio',
        'transferencia_dominio_saldada',
        'monto_transferencia_dominio',
        'ruta_comprobante_transferencia_dominio',
        'transferencia_dominio_saldada_en',
        'requiere_generar_matricula',
        'generar_matricula_saldada',
        'monto_generar_matricula',
        'ruta_comprobante_generar_matricula',
        'generar_matricula_saldada_en',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'generacion_actas' => 'boolean',
            'firma_nosotros' => 'boolean',
            'firma_proveedor' => 'boolean',
            'contrato_en_oficina' => 'boolean',
            'contrato_posesion_at' => 'datetime',
            'firmas_actualizado_en' => 'datetime',
            'requiere_transferencia_dominio' => 'boolean',
            'transferencia_dominio_saldada' => 'boolean',
            'monto_transferencia_dominio' => 'decimal:2',
            'transferencia_dominio_saldada_en' => 'datetime',
            'requiere_generar_matricula' => 'boolean',
            'generar_matricula_saldada' => 'boolean',
            'monto_generar_matricula' => 'decimal:2',
            'generar_matricula_saldada_en' => 'datetime',
        ];
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function tipoContrato(): BelongsTo
    {
        return $this->belongsTo(TipoContrato::class, 'id_tipo_contrato', 'id_tipo_contrato');
    }

    public function firmasActualizador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'firmas_actualizado_por');
    }

    public function usuarioPosesionContrato(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contrato_posesion_user_id');
    }
}

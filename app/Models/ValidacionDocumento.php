<?php

namespace App\Models;

use App\Services\NotificacionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ValidacionDocumento extends Model
{
    protected static function booted(): void
    {
        static::created(static function (self $validacion): void {
            if ($validacion->estado_revision === 'pendiente') {
                self::notificarExpedientePendiente($validacion);
            }
        });

        static::updated(static function (self $validacion): void {
            if (
                $validacion->wasChanged('estado_revision')
                && $validacion->estado_revision === 'pendiente'
            ) {
                self::notificarExpedientePendiente($validacion);
            }
        });
    }

    private static function notificarExpedientePendiente(self $validacion): void
    {
        $actorNombre = $validacion->subidor?->name ?? 'Sistema';
        $placa = $validacion->placa ?: "#{$validacion->id}";

        NotificacionService::enviarARol(
            ['Administracion', 'Administrador'],
            [
                'categoria' => 'validacion_documental',
                'prioridad' => ((int) $validacion->alertas_criticas) > 0 ? 'alta' : 'media',
                'titulo' => "Nuevo expediente por validar: {$placa}",
                'mensaje' => "Se ingresó el expediente #{$validacion->id} ({$placa}) a la cola de Validación Documental.",
                'url_accion' => "/validacion-documentos/{$validacion->id}",
                'referencia_placa' => $validacion->placa,
                'actor_nombre' => $actorNombre,
            ],
            $validacion->subido_por ? (int) $validacion->subido_por : null,
        );
    }

    protected $fillable = [
        'placa',
        'lugar_matricula',
        'lugar_matricula_cuv',
        'lugar_emision_cuv',
        'categoria_ingreso',
        'es_ingreso_lote',
        'factura_pendiente',
        'id_lote_proveedor',
        'ruta_documento',
        'ruta_cuv',
        'ruta_revision',
        'fecha_ultima_revision_manual',
        'cantidad_llaves_confirmadas',
        'recibio_duplicado',
        'tiene_segunda_llave',
        'estado_duplicado_llave',
        'lugar_retiro',
        'usuario_conductor_id',
        'usuario_alistamiento_id',
        'ruta_comprobante_pago',
        'ruta_factura',
        'ruta_cedula_cliente',
        'ruta_contrato_generado',
        'generacion_actas',
        'firma_nosotros',
        'firma_proveedor',
        'contrato_en_oficina',
        'contrato_posesion_at',
        'contrato_posesion_user_id',
        'observacion_firmas',
        'firmas_actualizado_por',
        'firmas_actualizado_en',
        'listo_retiro_confirmado_por',
        'listo_retiro_confirmado_en',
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
        'mime_type',
        'datos_documento',
        'datos_oficiales',
        'comparacion',
        'resumen_auditoria',
        'datos_ingreso',
        'datos_cedula_cliente',
        'alertas_criticas',
        'estado_revision',
        'checklist_recepcion_completado',
        'checklist_recepcion_at',
        'checklist_recepcion_user_id',
        'checklist_recepcion_datos',
        'checklist_docs_fisicos_enviado',
        'checklist_docs_fisicos_enviado_at',
        'checklist_docs_fisicos_enviado_user_id',
        'checklist_docs_fisicos_datos',
        'forma_pago',
        'id_tipo_contrato',
        'subido_por',
        'revisado_por',
        'comentario_solicitud',
        'comentario_reenvio',
        'comentario_revision',
        'revisado_en',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'es_ingreso_lote' => 'boolean',
            'factura_pendiente' => 'boolean',
            'datos_documento' => 'encrypted:array',
            'datos_oficiales' => 'encrypted:array',
            'comparacion' => 'encrypted:array',
            'checklist_docs_fisicos_enviado' => 'boolean',
            'checklist_docs_fisicos_enviado_at' => 'datetime',
            'checklist_docs_fisicos_datos' => 'array',
            'resumen_auditoria' => 'encrypted:array',
            'datos_ingreso' => 'encrypted:array',
            'datos_cedula_cliente' => 'encrypted:array',
            'alertas_criticas' => 'integer',
            'cantidad_llaves_confirmadas' => 'integer',
            'fecha_ultima_revision_manual' => 'date:Y-m-d',
            'revisado_en' => 'datetime',
            'checklist_recepcion_completado' => 'boolean',
            'checklist_recepcion_at' => 'datetime',
            'checklist_recepcion_datos' => 'array',
            'generacion_actas' => 'boolean',
            'firma_nosotros' => 'boolean',
            'firma_proveedor' => 'boolean',
            'contrato_en_oficina' => 'boolean',
            'contrato_posesion_at' => 'datetime',
            'firmas_actualizado_en' => 'datetime',
            'listo_retiro_confirmado_en' => 'datetime',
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

    public function subidor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subido_por');
    }

    public function loteProveedor(): BelongsTo
    {
        return $this->belongsTo(LoteProveedor::class, 'id_lote_proveedor', 'id');
    }

    public function revisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revisado_por');
    }

    public function usuarioConductor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_conductor_id');
    }

    public function usuarioAlistamiento(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_alistamiento_id');
    }

    public function usuarioPosesionContrato(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contrato_posesion_user_id');
    }

    public function usuarioChecklistRecepcion(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checklist_recepcion_user_id');
    }

    public function alistamiento(): HasOne
    {
        return $this->hasOne(AlistamientoVehiculo::class, 'validacion_documento_id');
    }

    public function credito(): HasOne
    {
        return $this->hasOne(Credito::class, 'validacion_documento_id');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(PagoVehiculo::class, 'validacion_documento_id');
    }

    public function tipoContrato(): BelongsTo
    {
        return $this->belongsTo(TipoContrato::class, 'id_tipo_contrato', 'id_tipo_contrato');
    }

    public function firmasActualizador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'firmas_actualizado_por');
    }

    public function listoRetiroConfirmador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'listo_retiro_confirmado_por');
    }

    /**
     * Evalúa todos los puntos aplicables al expediente y devuelve los que aún están pendientes.
     *
     * @return list<string>
     */
    public function getPuntosPendientesAttribute(): array
    {
        if ($this->estado_revision === 'registrada') {
            return [];
        }

        $categoria = $this->categoria_ingreso ?: 'particular';
        $pendientes = [];

        // 1. Aprobación del expediente
        if ($this->estado_revision === 'pendiente') {
            $pendientes[] = 'Aprobación del expediente';
        } elseif ($this->estado_revision === 'rechazada') {
            $pendientes[] = 'Subsanar y reenviar expediente';
        }

        // 2. Pagos / Comprobantes
        $pagos = $this->relationLoaded('pagos') ? $this->pagos : $this->pagos()->get(['id_pago', 'monto']);
        $credito = $this->relationLoaded('credito') ? $this->credito : $this->credito()->first(['id_credito']);
        $tienePagoRegistrado = $this->ruta_comprobante_pago !== null
            || $pagos->isNotEmpty()
            || $credito !== null;

        if (! $tienePagoRegistrado) {
            $pendientes[] = 'Comprobante / registro de pago';
        } elseif ($this->forma_pago === 'cuotas') {
            $datosIngreso = is_array($this->datos_ingreso) ? $this->datos_ingreso : [];
            $costoAdquisicion = round((float) ($datosIngreso['costo_adquisicion'] ?? 0), 2);
            $totalPagado = round((float) $pagos->sum('monto'), 2);
            if ($costoAdquisicion > 0 && ($totalPagado + 0.01) < $costoAdquisicion) {
                $pendientes[] = 'Completar cuotas de pago';
            }
        }

        // 3. Documentación obligatoria por categoría
        $tipoContrato = $this->relationLoaded('tipoContrato')
            ? $this->tipoContrato
            : $this->tipoContrato()->first(['id_tipo_contrato', 'nombre', 'requiere_documento']);
        $nombreContratoLower = mb_strtolower(trim((string) ($tipoContrato?->nombre ?? '')), 'UTF-8');
        $omiteContratoYFirmas = $tipoContrato !== null && (
            $tipoContrato->requiere_documento === false
            || str_contains($nombreContratoLower, 'firma directa')
        );

        if ($categoria === 'particular') {
            if ($this->ruta_documento === null) {
                $pendientes[] = 'Matrícula vehicular';
            }
            if (! $omiteContratoYFirmas && $this->ruta_contrato_generado === null) {
                $pendientes[] = 'Generar constancia / contrato';
            }
        } elseif ($categoria === 'empresa') {
            if ($this->ruta_documento === null) {
                $pendientes[] = 'Matrícula vehicular';
            }
        }

        // 4. Control de firmas y posesión física del contrato
        if (! $omiteContratoYFirmas) {
            if (! (bool) $this->generacion_actas) {
                $pendientes[] = 'Generación de actas';
            }
            if (! (bool) $this->firma_proveedor) {
                $pendientes[] = 'Enviado al proveedor / En posesión de notaría';
            }
            if (! (bool) $this->firma_nosotros) {
                $pendientes[] = 'Firma concesionario';
            }
            if (! (bool) $this->contrato_en_oficina) {
                $pendientes[] = 'Contrato en posesión de nosotros';
            }
        }

        // 5. Confirmación manual de "Listo para retirar" (Empresa y Nuevos)
        if (in_array($categoria, ['empresa', 'nuevos'], true)) {
            $ordenAlistamiento = $this->relationLoaded('alistamiento')
                ? $this->alistamiento
                : $this->alistamiento()->first(['id_alistamiento', 'estado']);
            $listoConfirmado = $this->listo_retiro_confirmado_en !== null
                || ($ordenAlistamiento !== null && $ordenAlistamiento->estado !== 'pendiente_validacion_documental');

            if (! $listoConfirmado) {
                $pendientes[] = 'Confirmar listo para retirar';
            }
        }

        // 6. Trámites opcionales activados (Transferencia de dominio y Generar matrícula)
        if ((bool) $this->requiere_transferencia_dominio && ! (bool) $this->transferencia_dominio_saldada) {
            $pendientes[] = 'Transferencia de dominio';
        }
        if ((bool) $this->requiere_generar_matricula && ! (bool) $this->generar_matricula_saldada) {
            $pendientes[] = 'Generar matrícula';
        }

        return $pendientes;
    }

    public function getEstaCompletoParaHistorialAttribute(): bool
    {
        if ($this->estado_revision === 'registrada') {
            return true;
        }

        return $this->estado_revision === 'aprobada'
            && $this->puntos_pendientes === [];
    }
}

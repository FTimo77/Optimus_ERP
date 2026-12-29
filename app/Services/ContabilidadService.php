<?php

namespace App\Services;

use App\Models\AsientoContable;
use App\Models\ConfiguracionFiscal;
use App\Models\ConfiguracionRetencion;
use App\Models\Proveedor;
use Illuminate\Support\Facades\DB;
use Throwable;

class ContabilidadService
{
    public const IVA_FALLBACK = 15.00;

    /**
     * Obtiene el porcentaje de IVA general vigente desde `configuracion_fiscal` (fallback 15.00).
     */
    public function obtenerIvaVigente(): float
    {
        try {
            $valor = ConfiguracionFiscal::query()
                ->where('clave', ConfiguracionFiscal::CLAVE_IVA_GENERAL)
                ->where('activo', true)
                ->value('valor');

            if ($valor !== null && is_numeric($valor)) {
                return round((float) $valor, 2);
            }
        } catch (Throwable) {
            // Fallback seguro si la tabla aún no existe o está en entorno sin migrar
        }

        return self::IVA_FALLBACK;
    }

    /**
     * Calcula IVA, total de factura, retenciones (IR e IVA) y total neto a pagar.
     *
     * @param  array<string, mixed>  $data
     * @return array{
     *     subtotal_0: float,
     *     subtotal_iva: float,
     *     porcentaje_iva: float,
     *     valor_iva: float,
     *     total_factura: float,
     *     retencion_ir_id: int|null,
     *     porcentaje_retencion_ir: float,
     *     valor_retencion_ir: float,
     *     retencion_iva_id: int|null,
     *     porcentaje_retencion_iva: float,
     *     valor_retencion_iva: float,
     *     total_neto_a_pagar: float
     * }
     */
    public function calcularTotalesYRetenciones(array $data): array
    {
        $subtotal0 = max(0.0, round((float) ($data['subtotal_0'] ?? 0), 2));
        $subtotalIva = max(0.0, round((float) ($data['subtotal_iva'] ?? 0), 2));
        $porcentajeIva = isset($data['porcentaje_iva']) && is_numeric($data['porcentaje_iva'])
            ? max(0.0, round((float) $data['porcentaje_iva'], 2))
            : $this->obtenerIvaVigente();

        if ($subtotal0 === 0.0 && $subtotalIva === 0.0 && isset($data['total_factura']) && is_numeric($data['total_factura'])) {
            $totalDirecto = max(0.0, round((float) $data['total_factura'], 2));
            $valorIva = isset($data['valor_iva']) && is_numeric($data['valor_iva'])
                ? max(0.0, round((float) $data['valor_iva'], 2))
                : 0.0;
            $subtotal0 = max(0.0, round($totalDirecto - $valorIva, 2));
            $totalFactura = $totalDirecto;
        } else {
            $valorIva = isset($data['valor_iva']) && is_numeric($data['valor_iva']) && $subtotalIva === 0.0
                ? max(0.0, round((float) $data['valor_iva'], 2))
                : round($subtotalIva * ($porcentajeIva / 100), 2);
            $totalFactura = round($subtotal0 + $subtotalIva + $valorIva, 2);
        }

        $retencionIrId = isset($data['retencion_ir_id']) && is_numeric($data['retencion_ir_id'])
            ? (int) $data['retencion_ir_id']
            : null;
        $retencionIvaId = isset($data['retencion_iva_id']) && is_numeric($data['retencion_iva_id'])
            ? (int) $data['retencion_iva_id']
            : null;

        $porcentajeIr = 0.0;
        if ($retencionIrId !== null) {
            $regIr = ConfiguracionRetencion::query()
                ->whereKey($retencionIrId)
                ->where('tipo', ConfiguracionRetencion::TIPO_IR)
                ->where('activo', true)
                ->first();
            if ($regIr !== null) {
                $porcentajeIr = round((float) $regIr->porcentaje, 2);
            } else {
                $retencionIrId = null;
            }
        } elseif (isset($data['porcentaje_retencion_ir']) && is_numeric($data['porcentaje_retencion_ir'])) {
            $porcentajeIr = max(0.0, round((float) $data['porcentaje_retencion_ir'], 2));
        }

        $porcentajeRetIva = 0.0;
        if ($retencionIvaId !== null) {
            $regIva = ConfiguracionRetencion::query()
                ->whereKey($retencionIvaId)
                ->where('tipo', ConfiguracionRetencion::TIPO_IVA)
                ->where('activo', true)
                ->first();
            if ($regIva !== null) {
                $porcentajeRetIva = round((float) $regIva->porcentaje, 2);
            } else {
                $retencionIvaId = null;
            }
        } elseif (isset($data['porcentaje_retencion_iva']) && is_numeric($data['porcentaje_retencion_iva'])) {
            $porcentajeRetIva = max(0.0, round((float) $data['porcentaje_retencion_iva'], 2));
        }

        $baseIr = round($subtotal0 + $subtotalIva, 2);
        $valorRetencionIr = round($baseIr * ($porcentajeIr / 100), 2);
        $valorRetencionIva = round($valorIva * ($porcentajeRetIva / 100), 2);
        $totalNetoAPagar = max(0.0, round($totalFactura - $valorRetencionIr - $valorRetencionIva, 2));

        return [
            'subtotal_0' => $subtotal0,
            'subtotal_iva' => $subtotalIva,
            'porcentaje_iva' => $porcentajeIva,
            'valor_iva' => $valorIva,
            'total_factura' => $totalFactura,
            'retencion_ir_id' => $retencionIrId,
            'porcentaje_retencion_ir' => $porcentajeIr,
            'valor_retencion_ir' => $valorRetencionIr,
            'retencion_iva_id' => $retencionIvaId,
            'porcentaje_retencion_iva' => $porcentajeRetIva,
            'valor_retencion_iva' => $valorRetencionIva,
            'total_neto_a_pagar' => $totalNetoAPagar,
        ];
    }

    /**
     * Inserta o actualiza de forma idempotente un asiento contable desde cualquier módulo operativo.
     *
     * @param  array<string, mixed>  $payload
     */
    public function registrarDesdeModulo(array $payload): AsientoContable
    {
        $idProveedor = isset($payload['id_proveedor']) && is_numeric($payload['id_proveedor'])
            ? (int) $payload['id_proveedor']
            : null;

        // Regla 3: si el registro tiene proveedor con retenciones predeterminadas y no se especificaron manualmente, aplicarlas
        // (salvo cuando el llamador indique explícitamente no aplicarlas, p. ej. pagos de lotes u órdenes de notaría)
        if ($idProveedor !== null && ($payload['aplicar_retencion_proveedor_default'] ?? true) !== false) {
            $tieneIrExplicito = array_key_exists('retencion_ir_id', $payload) && $payload['retencion_ir_id'] !== null && $payload['retencion_ir_id'] !== '';
            $tieneIvaExplicito = array_key_exists('retencion_iva_id', $payload) && $payload['retencion_iva_id'] !== null && $payload['retencion_iva_id'] !== '';

            if (! $tieneIrExplicito || ! $tieneIvaExplicito) {
                $proveedor = Proveedor::query()
                    ->where('id_proveedor', $idProveedor)
                    ->first(['id_proveedor', 'retencion_ir_id', 'retencion_iva_id']);

                if ($proveedor !== null) {
                    if (! $tieneIrExplicito && $proveedor->retencion_ir_id !== null) {
                        $payload['retencion_ir_id'] = (int) $proveedor->retencion_ir_id;
                    }
                    if (! $tieneIvaExplicito && $proveedor->retencion_iva_id !== null) {
                        $payload['retencion_iva_id'] = (int) $proveedor->retencion_iva_id;
                    }
                }
            }
        }

        $calculo = $this->calcularTotalesYRetenciones($payload);

        $idVehiculo = isset($payload['id_vehiculo']) && is_string($payload['id_vehiculo'])
            ? strtoupper(preg_replace('/[^A-Z0-9]/', '', $payload['id_vehiculo']) ?? '')
            : null;
        if ($idVehiculo === '') {
            $idVehiculo = null;
        }

        $tipoMovimiento = in_array($payload['tipo_movimiento'] ?? null, [
            AsientoContable::TIPO_EGRESO,
            AsientoContable::TIPO_INGRESO,
            AsientoContable::TIPO_CXP,
        ], true)
            ? (string) $payload['tipo_movimiento']
            : AsientoContable::TIPO_EGRESO;

        $estado = in_array($payload['estado'] ?? null, [
            AsientoContable::ESTADO_PENDIENTE,
            AsientoContable::ESTADO_PARCIAL,
            AsientoContable::ESTADO_PAGADO,
            AsientoContable::ESTADO_ANULADO,
        ], true)
            ? (string) $payload['estado']
            : AsientoContable::ESTADO_PENDIENTE;

        $atributos = [
            'tipo_movimiento' => $tipoMovimiento,
            'origen_modulo' => (string) ($payload['origen_modulo'] ?? 'Manual'),
            'id_vehiculo' => $idVehiculo,
            'id_proveedor' => isset($payload['id_proveedor']) && is_numeric($payload['id_proveedor'])
                ? (int) $payload['id_proveedor']
                : null,
            'user_id' => isset($payload['user_id']) && is_numeric($payload['user_id'])
                ? (int) $payload['user_id']
                : null,
            'numero_factura' => $payload['numero_factura'] ?? null,
            'clave_acceso_sri' => $payload['clave_acceso_sri'] ?? null,
            'fecha_emision_factura' => $payload['fecha_emision_factura'] ?? null,
            'ruc_emisor' => $payload['ruc_emisor'] ?? null,
            'razon_social_emisor' => $payload['razon_social_emisor'] ?? null,
            'subtotal_0' => $calculo['subtotal_0'],
            'subtotal_iva' => $calculo['subtotal_iva'],
            'porcentaje_iva' => $calculo['porcentaje_iva'],
            'valor_iva' => $calculo['valor_iva'],
            'total_factura' => $calculo['total_factura'],
            'retencion_ir_id' => $calculo['retencion_ir_id'],
            'valor_retencion_ir' => $calculo['valor_retencion_ir'],
            'retencion_iva_id' => $calculo['retencion_iva_id'],
            'valor_retencion_iva' => $calculo['valor_retencion_iva'],
            'numero_comprobante_retencion' => $payload['numero_comprobante_retencion'] ?? null,
            'total_neto_a_pagar' => $calculo['total_neto_a_pagar'],
            'numero_comprobante' => $payload['numero_comprobante'] ?? null,
            'fecha_hora_comprobante' => $payload['fecha_hora_comprobante'] ?? null,
            'nombre_pagador' => $payload['nombre_pagador'] ?? null,
            'beneficiario' => $payload['beneficiario'] ?? null,
            'ruta_factura' => $payload['ruta_factura'] ?? null,
            'ruta_comprobante' => $payload['ruta_comprobante'] ?? null,
            'estado' => $estado,
            'datos_ocr_json' => is_array($payload['datos_ocr_json'] ?? null) ? $payload['datos_ocr_json'] : null,
        ];

        $referenciaTabla = isset($payload['referencia_tabla']) && is_string($payload['referencia_tabla'])
            ? trim($payload['referencia_tabla'])
            : null;
        $referenciaId = isset($payload['referencia_id']) && is_numeric($payload['referencia_id'])
            ? (int) $payload['referencia_id']
            : null;

        return DB::transaction(function () use ($referenciaTabla, $referenciaId, $atributos): AsientoContable {
            if ($referenciaTabla !== null && $referenciaTabla !== '' && $referenciaId !== null) {
                return AsientoContable::query()->updateOrCreate(
                    [
                        'referencia_tabla' => $referenciaTabla,
                        'referencia_id' => $referenciaId,
                    ],
                    $atributos,
                );
            }

            return AsientoContable::query()->create(array_merge($atributos, [
                'referencia_tabla' => null,
                'referencia_id' => null,
            ]));
        });
    }
}

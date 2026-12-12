<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SolicitudCompraAlistamiento extends Model
{
    public const TIPOS_TRABAJO_PLACA = [
        'restauracion' => 'Restauración',
        'fabricacion' => 'Fabricación desde cero',
        '1_restauracion_1_fabricacion' => '1 Restauración + 1 Fabricación desde cero',
    ];

    protected $table = 'solicitudes_compra_alistamiento';

    protected $fillable = [
        'id_vehiculo',
        'placa_referencia',
        'id_alistamiento',
        'solicitante_user_id',
        'origen',
        'categoria_item',
        'tipo_orden',
        'proveedor_id',
        'proveedor_alistamiento_id',
        'proveedor_alistamiento_nombre',
        'cantidad_piezas',
        'piezas_esponja',
        'cantidad_placas',
        'tipo_trabajo_placa',
        'modalidad_cobro',
        'monto_estimado',
        'monto_final',
        'numero_factura',
        'ruta_factura',
        'ruta_comprobante',
        'saldado_por_user_id',
        'fecha_saldado',
        'fecha_comprobante',
        'nombre_pagador',
        'numero_comprobante',
        'monto_comprobante',
        'banco_comprobante',
        'lectura_manual_forzada',
        'datos_ocr_comprobante',
        'items_faltantes',
        'observaciones',
        'estado',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'items_faltantes' => 'array',
            'cantidad_piezas' => 'integer',
            'piezas_esponja' => 'integer',
            'cantidad_placas' => 'integer',
            'monto_estimado' => 'decimal:2',
            'monto_final' => 'decimal:2',
            'monto_comprobante' => 'decimal:2',
            'fecha_saldado' => 'datetime',
            'fecha_comprobante' => 'date:Y-m-d',
            'lectura_manual_forzada' => 'boolean',
            'datos_ocr_comprobante' => 'array',
        ];
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id', 'id_proveedor');
    }

    public function proveedorAlistamiento(): BelongsTo
    {
        return $this->belongsTo(ProveedorAlistamiento::class, 'proveedor_alistamiento_id');
    }

    public function saldadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saldado_por_user_id');
    }

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'id_vehiculo', 'id_vehiculo');
    }

    public function alistamiento(): BelongsTo
    {
        return $this->belongsTo(AlistamientoVehiculo::class, 'id_alistamiento', 'id_alistamiento');
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitante_user_id');
    }

    /**
     * Sincroniza de forma idempotente UNA solicitud de compra individual por cada
     * herramienta, accesorio o novedad faltante reportada en recepción (Conductor o Alistamiento),
     * evitando paquetes agrupados y duplicados.
     *
     * @param  list<array{categoria: string, item: string, motivo: string, detalle: string}>  $itemsFaltantes
     * @return array{total: int, nombres: list<string>}
     */
    public static function sincronizarDesdeRecepcion(
        User $usuario,
        AlistamientoVehiculo $orden,
        array $itemsFaltantes,
        string $origen = 'Conductor - Recepción',
        ?string $observaciones = null,
    ): array {
        $existentes = self::query()
            ->where('id_alistamiento', $orden->id_alistamiento)
            ->where(static function ($q) use ($origen): void {
                $q->where('origen', $origen)
                    ->orWhereNull('origen')
                    ->orWhere('origen', '');
            })
            ->lockForUpdate()
            ->get();

        // Eliminar cualquier solicitud heredada agrupada (múltiples ítems en una sola fila) aún pendiente
        foreach ($existentes as $row) {
            $itemsRow = is_array($row->items_faltantes) ? $row->items_faltantes : [];
            if ($row->estado === 'pendiente' && count($itemsRow) > 1) {
                $row->delete();
            }
        }

        if ($itemsFaltantes === []) {
            foreach ($existentes as $row) {
                if ($row->exists && $row->estado === 'pendiente') {
                    $row->delete();
                }
            }

            return ['total' => 0, 'nombres' => []];
        }

        $placaRef = $orden->id_vehiculo ?? $orden->placa_referencia ?? 'SIN-PLACA';

        // Indexar filas individuales existentes por clave normalizada de ítem
        $porClave = [];
        foreach ($existentes as $row) {
            if (! $row->exists) {
                continue;
            }
            $itemsRow = is_array($row->items_faltantes) ? $row->items_faltantes : [];
            if (count($itemsRow) === 1 && is_string($itemsRow[0]['item'] ?? null)) {
                $clave = mb_strtolower(trim($itemsRow[0]['item']));
                $porClave[$clave] = $row;
            }
        }

        $clavesActivas = [];
        $nombres = [];

        foreach ($itemsFaltantes as $item) {
            $nombreItem = trim((string) ($item['item'] ?? ''));
            if ($nombreItem === '') {
                continue;
            }

            $clave = mb_strtolower($nombreItem);
            $clavesActivas[$clave] = true;
            $nombres[] = $nombreItem;

            $categoriaOrigen = (string) ($item['categoria'] ?? '');
            $categoriaItem = match ($categoriaOrigen) {
                'Checklist Sencillo' => 'Herramienta / Accesorio',
                'Sistema Eléctrico' => 'Sistema Eléctrico',
                'Sistema Mecánico' => 'Sistema Mecánico',
                'Checklist Completo' => 'Repuesto',
                default => $categoriaOrigen !== '' ? $categoriaOrigen : 'Herramienta / Accesorio',
            };

            $filaExistente = $porClave[$clave] ?? null;

            if ($filaExistente !== null) {
                if ($filaExistente->estado !== 'comprado') {
                    $filaExistente->update([
                        'id_vehiculo' => $orden->id_vehiculo,
                        'placa_referencia' => $placaRef,
                        'solicitante_user_id' => $usuario->id,
                        'origen' => $origen,
                        'categoria_item' => $categoriaItem,
                        'tipo_orden' => $filaExistente->tipo_orden ?: 'generica',
                        'items_faltantes' => [$item],
                        'observaciones' => $observaciones,
                    ]);
                }

                continue;
            }

            self::create([
                'id_vehiculo' => $orden->id_vehiculo,
                'placa_referencia' => $placaRef,
                'id_alistamiento' => $orden->id_alistamiento,
                'solicitante_user_id' => $usuario->id,
                'origen' => $origen,
                'categoria_item' => $categoriaItem,
                'tipo_orden' => 'generica',
                'items_faltantes' => [$item],
                'observaciones' => $observaciones,
                'estado' => 'pendiente',
            ]);
        }

        // Eliminar solicitudes individuales pendientes que ya fueron subsanadas antes de entregar
        foreach ($porClave as $clave => $row) {
            if (! isset($clavesActivas[$clave]) && $row->estado === 'pendiente') {
                $row->delete();
            }
        }

        return [
            'total' => count($nombres),
            'nombres' => $nombres,
        ];
    }
}

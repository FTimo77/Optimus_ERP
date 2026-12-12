<?php

namespace App\Services\Alistamiento;

use App\Models\ProveedorAlistamiento;
use App\Models\ProveedorAlistamientoTarifa;
use Illuminate\Support\Facades\Schema;

class TarifarioAlistamientoService
{
    /**
     * Calcula el costo estimado de un servicio según el proveedor seleccionado,
     * la clase/tipo de vehículo (`id_clase`) y la cantidad de piezas.
     *
     * @return array{
     *     modalidad_cobro: string,
     *     precio_unitario: ?float,
     *     cantidad_piezas: int,
     *     monto_estimado: ?float,
     *     origen_tarifa: string,
     *     descripcion_tarifa: ?string
     * }
     */
    public static function calcularCostoEstimado(
        ProveedorAlistamiento $proveedor,
        ?int $idClaseVehiculo,
        int $cantidadPiezas = 1,
    ): array {
        $piezas = max(1, $cantidadPiezas);
        $tarifaAplicada = null;
        $origen = 'sin_tarifa';

        if (Schema::hasTable('proveedor_alistamiento_tarifas')) {
            $tarifas = ProveedorAlistamientoTarifa::query()
                ->where('proveedor_tipo', $proveedor->rubro)
                ->where('proveedor_id', $proveedor->id)
                ->orderBy('id')
                ->get();

            if ($idClaseVehiculo !== null) {
                $tarifaAplicada = $tarifas->first(
                    static fn (ProveedorAlistamientoTarifa $t): bool => $t->id_clase !== null && (int) $t->id_clase === $idClaseVehiculo,
                );
                if ($tarifaAplicada !== null) {
                    $origen = 'clase_vehiculo';
                }
            }

            if ($tarifaAplicada === null) {
                $tarifaAplicada = $tarifas->first(
                    static fn (ProveedorAlistamientoTarifa $t): bool => $t->id_clase === null,
                );
                if ($tarifaAplicada !== null) {
                    $origen = 'tarifa_general_tabla';
                }
            }
        }

        if ($tarifaAplicada !== null) {
            $modalidad = in_array($tarifaAplicada->modalidad_cobro, ['por_orden', 'por_pieza'], true)
                ? $tarifaAplicada->modalidad_cobro
                : ($proveedor->modalidad_cobro ?: ProveedorAlistamiento::MODALIDAD_POR_ORDEN);
            $precioUnitario = round((float) $tarifaAplicada->precio_unitario, 2);
            $monto = $modalidad === ProveedorAlistamiento::MODALIDAD_POR_PIEZA
                ? round($precioUnitario * $piezas, 2)
                : $precioUnitario;

            return [
                'modalidad_cobro' => $modalidad,
                'precio_unitario' => $precioUnitario,
                'cantidad_piezas' => $modalidad === ProveedorAlistamiento::MODALIDAD_POR_PIEZA ? $piezas : 1,
                'monto_estimado' => $monto,
                'origen_tarifa' => $origen,
                'descripcion_tarifa' => $tarifaAplicada->descripcion_item,
            ];
        }

        $modalidadBase = in_array($proveedor->modalidad_cobro, ['por_orden', 'por_pieza'], true)
            ? $proveedor->modalidad_cobro
            : ProveedorAlistamiento::MODALIDAD_POR_ORDEN;

        if ($proveedor->tarifa_base !== null) {
            $precioUnitario = round((float) $proveedor->tarifa_base, 2);
            $monto = $modalidadBase === ProveedorAlistamiento::MODALIDAD_POR_PIEZA
                ? round($precioUnitario * $piezas, 2)
                : $precioUnitario;

            return [
                'modalidad_cobro' => $modalidadBase,
                'precio_unitario' => $precioUnitario,
                'cantidad_piezas' => $modalidadBase === ProveedorAlistamiento::MODALIDAD_POR_PIEZA ? $piezas : 1,
                'monto_estimado' => $monto,
                'origen_tarifa' => 'tarifa_base',
                'descripcion_tarifa' => null,
            ];
        }

        return [
            'modalidad_cobro' => $modalidadBase,
            'precio_unitario' => null,
            'cantidad_piezas' => $modalidadBase === ProveedorAlistamiento::MODALIDAD_POR_PIEZA ? $piezas : 1,
            'monto_estimado' => null,
            'origen_tarifa' => 'sin_tarifa',
            'descripcion_tarifa' => null,
        ];
    }

    /**
     * Calcula el costo estimado de Tapicería diferenciando piezas de tapicería y piezas de esponja.
     * Fórmula: (piezas_tapiceria × tarifa_tapiceria) + (piezas_esponja × tarifa_esponja).
     * Si no existe tarifa diferenciada de esponja, usa la tarifa de tapicería como respaldo.
     *
     * @return array{
     *     modalidad_cobro: string,
     *     precio_tapiceria: ?float,
     *     precio_esponja: ?float,
     *     piezas_tapiceria: int,
     *     piezas_esponja: int,
     *     monto_estimado: ?float,
     *     origen_tarifa: string,
     *     descripcion_tarifa: ?string
     * }
     */
    public static function calcularCostoTapiceria(
        ProveedorAlistamiento $proveedor,
        ?int $idClaseVehiculo,
        int $piezasTapiceria = 0,
        int $piezasEsponja = 0,
    ): array {
        $pTap = max(0, $piezasTapiceria);
        $pEsp = max(0, $piezasEsponja);
        $tarifaAplicada = null;
        $origen = 'sin_tarifa';

        if (Schema::hasTable('proveedor_alistamiento_tarifas')) {
            $tarifas = ProveedorAlistamientoTarifa::query()
                ->where('proveedor_tipo', $proveedor->rubro)
                ->where('proveedor_id', $proveedor->id)
                ->orderBy('id')
                ->get();

            if ($idClaseVehiculo !== null) {
                $tarifaAplicada = $tarifas->first(
                    static fn (ProveedorAlistamientoTarifa $t): bool => $t->id_clase !== null && (int) $t->id_clase === $idClaseVehiculo,
                );
                if ($tarifaAplicada !== null) {
                    $origen = 'clase_vehiculo';
                }
            }

            if ($tarifaAplicada === null) {
                $tarifaAplicada = $tarifas->first(
                    static fn (ProveedorAlistamientoTarifa $t): bool => $t->id_clase === null,
                );
                if ($tarifaAplicada !== null) {
                    $origen = 'tarifa_general_tabla';
                }
            }
        }

        if ($tarifaAplicada !== null) {
            $modalidad = in_array($tarifaAplicada->modalidad_cobro, ['por_orden', 'por_pieza'], true)
                ? $tarifaAplicada->modalidad_cobro
                : ($proveedor->modalidad_cobro ?: ProveedorAlistamiento::MODALIDAD_POR_PIEZA);
            $precioTap = round((float) $tarifaAplicada->precio_unitario, 2);
            $precioEsp = $tarifaAplicada->precio_esponja !== null
                ? round((float) $tarifaAplicada->precio_esponja, 2)
                : ($proveedor->tarifa_esponja_base !== null ? round((float) $proveedor->tarifa_esponja_base, 2) : $precioTap);

            $monto = $modalidad === ProveedorAlistamiento::MODALIDAD_POR_PIEZA
                ? round(($pTap * $precioTap) + ($pEsp * $precioEsp), 2)
                : $precioTap;

            return [
                'modalidad_cobro' => $modalidad,
                'precio_tapiceria' => $precioTap,
                'precio_esponja' => $precioEsp,
                'piezas_tapiceria' => $pTap,
                'piezas_esponja' => $pEsp,
                'monto_estimado' => $monto,
                'origen_tarifa' => $origen,
                'descripcion_tarifa' => $tarifaAplicada->descripcion_item,
            ];
        }

        $modalidadBase = in_array($proveedor->modalidad_cobro, ['por_orden', 'por_pieza'], true)
            ? $proveedor->modalidad_cobro
            : ProveedorAlistamiento::MODALIDAD_POR_PIEZA;

        $precioTapBase = $proveedor->tarifa_base !== null ? round((float) $proveedor->tarifa_base, 2) : null;
        $precioEspBase = $proveedor->tarifa_esponja_base !== null
            ? round((float) $proveedor->tarifa_esponja_base, 2)
            : $precioTapBase;

        if ($precioTapBase !== null || $precioEspBase !== null) {
            $monto = $modalidadBase === ProveedorAlistamiento::MODALIDAD_POR_PIEZA
                ? round(($pTap * ($precioTapBase ?? 0.0)) + ($pEsp * ($precioEspBase ?? 0.0)), 2)
                : ($precioTapBase ?? $precioEspBase);

            return [
                'modalidad_cobro' => $modalidadBase,
                'precio_tapiceria' => $precioTapBase,
                'precio_esponja' => $precioEspBase,
                'piezas_tapiceria' => $pTap,
                'piezas_esponja' => $pEsp,
                'monto_estimado' => $monto,
                'origen_tarifa' => 'tarifa_base',
                'descripcion_tarifa' => null,
            ];
        }

        return [
            'modalidad_cobro' => $modalidadBase,
            'precio_tapiceria' => null,
            'precio_esponja' => null,
            'piezas_tapiceria' => $pTap,
            'piezas_esponja' => $pEsp,
            'monto_estimado' => null,
            'origen_tarifa' => 'sin_tarifa',
            'descripcion_tarifa' => null,
        ];
    }

    /**
     * Carga en bloque (sin N+1) todos los proveedores activos de Etapa 1 con sus tarifas diferenciadas por clase.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function obtenerProveedoresEtapa1ConTarifas(): array
    {
        $resultado = [
            'tapiceria' => [],
            'volantes' => [],
            'placas' => [],
            'plasticos' => [],
        ];

        if (! Schema::hasTable('proveedores_alistamiento')) {
            return $resultado;
        }

        $rubros = array_keys($resultado);
        $proveedores = ProveedorAlistamiento::query()
            ->whereIn('rubro', $rubros)
            ->where('activo', true)
            ->orderBy('nombre')
            ->get();

        $tarifasPorClave = Schema::hasTable('proveedor_alistamiento_tarifas')
            ? ProveedorAlistamientoTarifa::query()
                ->with('claseVehiculo:id_clase,nombre')
                ->whereIn('proveedor_tipo', $rubros)
                ->orderBy('id')
                ->get()
                ->groupBy(static fn (ProveedorAlistamientoTarifa $t): string => "{$t->proveedor_tipo}:{$t->proveedor_id}")
            : collect();

        foreach ($proveedores as $prov) {
            $tarifas = ($tarifasPorClave->get("{$prov->rubro}:{$prov->id}") ?? collect())
                ->map(static fn (ProveedorAlistamientoTarifa $t): array => [
                    'id' => $t->id,
                    'id_clase' => $t->id_clase !== null ? (int) $t->id_clase : null,
                    'clase_nombre' => $t->claseVehiculo?->nombre,
                    'modalidad_cobro' => $t->modalidad_cobro,
                    'precio_unitario' => round((float) $t->precio_unitario, 2),
                    'precio_esponja' => $t->precio_esponja !== null ? round((float) $t->precio_esponja, 2) : null,
                    'descripcion_item' => $t->descripcion_item ?? '',
                ])
                ->values()
                ->all();

            $resultado[$prov->rubro][] = [
                'id' => $prov->id,
                'rubro' => $prov->rubro,
                'nombre' => $prov->nombre,
                'telefono' => $prov->telefono,
                'modalidad_cobro' => $prov->modalidad_cobro ?: ProveedorAlistamiento::MODALIDAD_POR_ORDEN,
                'tarifa_base' => $prov->tarifa_base !== null ? round((float) $prov->tarifa_base, 2) : null,
                'tarifa_esponja_base' => $prov->tarifa_esponja_base !== null ? round((float) $prov->tarifa_esponja_base, 2) : null,
                'tarifas' => $tarifas,
            ];
        }

        return $resultado;
    }
}

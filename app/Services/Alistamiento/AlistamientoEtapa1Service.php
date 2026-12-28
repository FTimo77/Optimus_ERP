<?php

namespace App\Services\Alistamiento;

use App\Models\AlistamientoInternoActividad;
use App\Models\AlistamientoInternoOrden;
use App\Models\AlistamientoServicioFijo;
use App\Models\AlistamientoTapiceriaPieza;
use App\Models\AlistamientoVehiculo;
use App\Models\CatalogoRepuestoAlistamiento;
use App\Models\Movimientos_vehiculo;
use App\Models\ProveedorAlistamiento;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_movimiento;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\NotificacionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AlistamientoEtapa1Service
{
    public const ORIGEN_ETAPA_1 = 'Alistamiento - Etapa 1';

    /**
     * @return array<string, mixed>
     */
    public static function inspeccionPorDefecto(): array
    {
        return [
            'cambio_aceite' => false,
            'cambio_aceite_observacion' => '',
            'refrigerante' => false,
            'refrigerante_observacion' => '',
            'estado_placa' => 'buen_estado',
            'cantidad_placas' => 1,
            'tipo_trabajo_placa' => 'restauracion',
            'placa_proveedor_id' => null,
            'placa_observacion' => '',
            'requiere_tapiceria' => false,
            'tapiceria_proveedor_id' => null,
            'tapiceria_cantidad_piezas' => 1,
            'piezas_esponja' => 0,
            'tapiceria_piezas_claves' => [],
            'tapiceria_observacion' => '',
            'requiere_volante' => false,
            'volante_proveedor_id' => null,
            'volante_observacion' => '',
            'requiere_plasticos' => false,
            'plasticos_proveedor_id' => null,
            'plasticos_cantidad_piezas' => 1,
            'plasticos_detalle' => '',
            'requiere_tapacubos' => false,
            'tapacubos_cantidad' => 1,
            'tapacubos_observacion' => '',
            'requiere_lijado_externo' => false,
            'orden_trabajo_interno' => [
                'niveles' => [
                    'Techo' => null,
                    'Asientos' => null,
                    'Piso' => null,
                    'Entradas' => null,
                    'Chasis' => null,
                ],
                'items' => [],
                'total_minutos' => 0,
                'definida' => false,
            ],
            'repuestos' => [],
            'accesorios' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @return array<string, mixed>
     */
    public static function normalizarInspeccion(array $entrada): array
    {
        $base = self::inspeccionPorDefecto();

        $bool = static fn (mixed $v): bool => is_bool($v)
            ? $v
            : (filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false);

        $str = static fn (mixed $v): string => is_string($v) ? trim($v) : '';

        $estadoPlaca = in_array($entrada['estado_placa'] ?? null, ['buen_estado', 'mal_estado'], true)
            ? (string) $entrada['estado_placa']
            : $base['estado_placa'];

        $piezasClaves = [];
        if (is_array($entrada['tapiceria_piezas_claves'] ?? null)) {
            foreach ($entrada['tapiceria_piezas_claves'] as $clave) {
                if (is_string($clave) && trim($clave) !== '') {
                    $piezasClaves[] = trim($clave);
                }
            }
            $piezasClaves = array_values(array_unique($piezasClaves));
        }

        $piezasEsponja = max(0, min(30, (int) ($entrada['piezas_esponja'] ?? 0)));
        $cantidadTapiceria = max(0, min(20, (int) ($entrada['tapiceria_cantidad_piezas'] ?? ($piezasEsponja > 0 ? 0 : 1))));
        if ($piezasClaves !== []) {
            $cantidadTapiceria = max($cantidadTapiceria, count($piezasClaves));
        }
        if ($cantidadTapiceria === 0 && $piezasEsponja === 0) {
            $cantidadTapiceria = 1;
        }

        $cantidadTapacubos = max(1, min(4, (int) ($entrada['tapacubos_cantidad'] ?? 1)));
        $cantidadPlasticos = max(1, min(30, (int) ($entrada['plasticos_cantidad_piezas'] ?? 1)));
        $cantidadPlacas = (int) ($entrada['cantidad_placas'] ?? 1) === 2 ? 2 : 1;
        $tipoTrabajoPlaca = array_key_exists((string) ($entrada['tipo_trabajo_placa'] ?? ''), SolicitudCompraAlistamiento::TIPOS_TRABAJO_PLACA)
            ? (string) $entrada['tipo_trabajo_placa']
            : 'restauracion';
        if ($cantidadPlacas === 1 && $tipoTrabajoPlaca === '1_restauracion_1_fabricacion') {
            $tipoTrabajoPlaca = 'restauracion';
        }
        $nullableInt = static fn (mixed $v): ?int => is_numeric($v) && (int) $v > 0 ? (int) $v : null;

        $repuestos = [];
        if (is_array($entrada['repuestos'] ?? null)) {
            foreach ($entrada['repuestos'] as $idx => $fila) {
                if (! is_array($fila)) {
                    continue;
                }
                $nombre = $str($fila['nombre'] ?? '');
                if ($nombre === '') {
                    continue;
                }
                $esLlanta = $bool($fila['requiere_estado_llanta'] ?? false)
                    || in_array(mb_strtolower($nombre, 'UTF-8'), ['llantas exteriores', 'llanta de emergencia'], true)
                    || str_contains(mb_strtolower($nombre, 'UTF-8'), 'llanta');

                $estadoLlanta = $str($fila['estado_llanta'] ?? '');
                if ($esLlanta && ! array_key_exists($estadoLlanta, CatalogoRepuestoAlistamiento::ESTADOS_LLANTA_REQUERIDA)) {
                    throw ValidationException::withMessages([
                        "inspeccion.repuestos.{$idx}.estado_llanta" => "Debes seleccionar el estado actual de «{$nombre}» para justificar el pedido a Compras.",
                    ]);
                }

                $repuestos[] = [
                    'catalogo_id' => isset($fila['catalogo_id']) && is_numeric($fila['catalogo_id']) ? (int) $fila['catalogo_id'] : null,
                    'nombre' => $nombre,
                    'cantidad' => max(1, min(50, (int) ($fila['cantidad'] ?? 1))),
                    'requiere_estado_llanta' => $esLlanta,
                    'estado_llanta' => $esLlanta ? $estadoLlanta : null,
                    'observacion' => $str($fila['observacion'] ?? ''),
                ];
            }
        }

        $accesorios = [];
        if (is_array($entrada['accesorios'] ?? null)) {
            foreach ($entrada['accesorios'] as $fila) {
                if (! is_array($fila)) {
                    continue;
                }
                $nombre = $str($fila['nombre'] ?? '');
                if ($nombre === '') {
                    continue;
                }
                $accesorios[] = [
                    'catalogo_id' => isset($fila['catalogo_id']) && is_numeric($fila['catalogo_id']) ? (int) $fila['catalogo_id'] : null,
                    'nombre' => $nombre,
                    'cantidad' => max(1, min(50, (int) ($fila['cantidad'] ?? 1))),
                    'observacion' => $str($fila['observacion'] ?? ''),
                ];
            }
        }

        $ordenTrabajoInterno = AlistamientoInternoActividad::normalizarOrdenTrabajoInterno(
            is_array($entrada['orden_trabajo_interno'] ?? null)
                ? $entrada['orden_trabajo_interno']
                : [],
        );

        return [
            'cambio_aceite' => $bool($entrada['cambio_aceite'] ?? false),
            'cambio_aceite_observacion' => $str($entrada['cambio_aceite_observacion'] ?? ''),
            'refrigerante' => $bool($entrada['refrigerante'] ?? false),
            'refrigerante_observacion' => $str($entrada['refrigerante_observacion'] ?? ''),
            'estado_placa' => $estadoPlaca,
            'cantidad_placas' => $cantidadPlacas,
            'tipo_trabajo_placa' => $tipoTrabajoPlaca,
            'placa_proveedor_id' => $nullableInt($entrada['placa_proveedor_id'] ?? null),
            'placa_observacion' => $str($entrada['placa_observacion'] ?? ''),
            'requiere_tapiceria' => $bool($entrada['requiere_tapiceria'] ?? false),
            'tapiceria_proveedor_id' => $nullableInt($entrada['tapiceria_proveedor_id'] ?? null),
            'tapiceria_cantidad_piezas' => $cantidadTapiceria,
            'piezas_esponja' => $piezasEsponja,
            'tapiceria_piezas_claves' => $piezasClaves,
            'tapiceria_observacion' => $str($entrada['tapiceria_observacion'] ?? ''),
            'requiere_volante' => $bool($entrada['requiere_volante'] ?? false),
            'volante_proveedor_id' => $nullableInt($entrada['volante_proveedor_id'] ?? null),
            'volante_observacion' => $str($entrada['volante_observacion'] ?? ''),
            'requiere_plasticos' => $bool($entrada['requiere_plasticos'] ?? false),
            'plasticos_proveedor_id' => $nullableInt($entrada['plasticos_proveedor_id'] ?? null),
            'plasticos_cantidad_piezas' => $cantidadPlasticos,
            'plasticos_detalle' => $str($entrada['plasticos_detalle'] ?? ''),
            'requiere_tapacubos' => $bool($entrada['requiere_tapacubos'] ?? false),
            'tapacubos_cantidad' => $cantidadTapacubos,
            'tapacubos_observacion' => $str($entrada['tapacubos_observacion'] ?? ''),
            'requiere_lijado_externo' => $bool($entrada['requiere_lijado_externo'] ?? false),
            'orden_trabajo_interno' => $ordenTrabajoInterno,
            'repuestos' => $repuestos,
            'accesorios' => $accesorios,
        ];
    }

    /**
     * Construye las órdenes individuales para Compras a partir de la inspección normalizada,
     * aplicando el tarifario diferenciado por tipo/clase de vehículo cuando existe proveedor configurado.
     *
     * @param  array<string, mixed>  $inspeccion
     * @return list<array{
     *     firma: string,
     *     categoria_item: string,
     *     tipo_orden: string,
     *     proveedor_id: ?int,
     *     proveedor_alistamiento_id?: ?int,
     *     proveedor_alistamiento_nombre?: ?string,
     *     cantidad_piezas?: ?int,
     *     modalidad_cobro?: ?string,
     *     monto_estimado: ?float,
     *     item_payload: array<string, mixed>
     * }>
     */
    public function construirOrdenesCompras(array $inspeccion, ?Vehiculo $vehiculo = null): array
    {
        $ordenes = [];
        $idClaseVehiculo = $vehiculo?->id_clase !== null ? (int) $vehiculo->id_clase : null;
        $claseNombre = $vehiculo?->clase?->nombre;

        $resolverProveedorAlistamiento = static function (string $rubro, mixed $provId): ?ProveedorAlistamiento {
            if (! is_numeric($provId) || (int) $provId <= 0 || ! Schema::hasTable('proveedores_alistamiento')) {
                return null;
            }

            return ProveedorAlistamiento::query()
                ->where('id', (int) $provId)
                ->where('rubro', $rubro)
                ->where('activo', true)
                ->first();
        };

        // Bloque A: Fluidos y Estado de Placa
        if ($inspeccion['cambio_aceite'] === true) {
            $ordenes[] = [
                'firma' => 'fluidos:cambio_aceite',
                'categoria_item' => 'Fluidos',
                'tipo_orden' => 'fluidos',
                'proveedor_id' => null,
                'monto_estimado' => null,
                'item_payload' => [
                    'categoria' => 'Fluidos',
                    'item' => 'Cambio de aceite',
                    'cantidad' => 1,
                    'motivo' => 'Requerido en Etapa 1 Alistamiento',
                    'detalle' => (string) ($inspeccion['cambio_aceite_observacion'] ?? ''),
                ],
            ];
        }

        if ($inspeccion['refrigerante'] === true) {
            $ordenes[] = [
                'firma' => 'fluidos:refrigerante',
                'categoria_item' => 'Fluidos',
                'tipo_orden' => 'fluidos',
                'proveedor_id' => null,
                'monto_estimado' => null,
                'item_payload' => [
                    'categoria' => 'Fluidos',
                    'item' => 'Refrigerante',
                    'cantidad' => 1,
                    'motivo' => 'Requerido en Etapa 1 Alistamiento',
                    'detalle' => (string) ($inspeccion['refrigerante_observacion'] ?? ''),
                ],
            ];
        }

        if (($inspeccion['estado_placa'] ?? 'buen_estado') === 'mal_estado') {
            $cantPlacas = (int) ($inspeccion['cantidad_placas'] ?? 1) === 2 ? 2 : 1;
            $tipoTrabajoPlaca = (string) ($inspeccion['tipo_trabajo_placa'] ?? 'restauracion');
            $etiquetaTrabajoPlaca = SolicitudCompraAlistamiento::TIPOS_TRABAJO_PLACA[$tipoTrabajoPlaca] ?? 'Restauración';

            $provPlaca = $resolverProveedorAlistamiento('placas', $inspeccion['placa_proveedor_id'] ?? null);
            $calculoPlaca = $provPlaca !== null
                ? TarifarioAlistamientoService::calcularCostoEstimado($provPlaca, $idClaseVehiculo, $cantPlacas)
                : null;
            $modalidadPlaca = $calculoPlaca['modalidad_cobro'] ?? null;

            if ($cantPlacas === 2 && $tipoTrabajoPlaca === '1_restauracion_1_fabricacion') {
                $tituloPlaca = 'Placas físicas (2 placas: 1 Restauración + 1 Fabricación desde cero)';
            } elseif ($cantPlacas === 2) {
                $tituloPlaca = "Placas físicas (2 placas — {$etiquetaTrabajoPlaca})";
            } else {
                $tituloPlaca = "Placa física (1 placa — {$etiquetaTrabajoPlaca})";
            }

            $ordenes[] = [
                'firma' => 'placa:mal_estado',
                'categoria_item' => 'Placa',
                'tipo_orden' => 'placa',
                'proveedor_id' => null,
                'proveedor_alistamiento_id' => $provPlaca?->id,
                'proveedor_alistamiento_nombre' => $provPlaca?->nombre,
                'cantidad_piezas' => $cantPlacas,
                'cantidad_placas' => $cantPlacas,
                'tipo_trabajo_placa' => $tipoTrabajoPlaca,
                'modalidad_cobro' => $modalidadPlaca,
                'monto_estimado' => $calculoPlaca['monto_estimado'] ?? null,
                'item_payload' => [
                    'categoria' => 'Placa',
                    'item' => $tituloPlaca,
                    'cantidad' => $cantPlacas,
                    'cantidad_placas' => $cantPlacas,
                    'tipo_trabajo_placa' => $tipoTrabajoPlaca,
                    'tipo_trabajo_placa_etiqueta' => $etiquetaTrabajoPlaca,
                    'modalidad_cobro' => $modalidadPlaca,
                    'clase_vehiculo' => $claseNombre,
                    'motivo' => $provPlaca !== null
                        ? "{$etiquetaTrabajoPlaca} ({$cantPlacas} ".($cantPlacas === 1 ? 'placa' : 'placas').") · Proveedor: {$provPlaca->nombre}"
                        : "{$etiquetaTrabajoPlaca} ({$cantPlacas} ".($cantPlacas === 1 ? 'placa' : 'placas').' · Proveedor por definir)',
                    'detalle' => trim(implode(' · ', array_filter([
                        $calculoPlaca['descripcion_tarifa'] ?? null,
                        (string) ($inspeccion['placa_observacion'] ?? ''),
                    ]))),
                ],
            ];
        }

        // Bloque B: Tapicería, Volante, Plásticos y Tapacubos
        if ($inspeccion['requiere_tapiceria'] === true) {
            $claves = is_array($inspeccion['tapiceria_piezas_claves'] ?? null)
                ? $inspeccion['tapiceria_piezas_claves']
                : [];
            $cantidadPiezas = max(0, (int) ($inspeccion['tapiceria_cantidad_piezas'] ?? 0));
            $piezasEsponja = max(0, (int) ($inspeccion['piezas_esponja'] ?? 0));
            if ($cantidadPiezas === 0 && $piezasEsponja === 0) {
                $cantidadPiezas = 1;
            }

            $piezasCatalogo = $claves !== []
                ? AlistamientoTapiceriaPieza::query()->whereIn('clave', $claves)->get()
                : collect();

            $nombresPiezas = $piezasCatalogo->pluck('nombre')->all();
            $provTapiceriaAlist = $resolverProveedorAlistamiento('tapiceria', $inspeccion['tapiceria_proveedor_id'] ?? null);

            $proveedorGeneralId = null;
            $modalidadTapiceria = ProveedorAlistamiento::MODALIDAD_POR_PIEZA;
            $montoTapiceria = null;
            $descTarifaTap = null;

            if ($provTapiceriaAlist !== null) {
                $calculoTap = TarifarioAlistamientoService::calcularCostoTapiceria(
                    $provTapiceriaAlist,
                    $idClaseVehiculo,
                    $cantidadPiezas,
                    $piezasEsponja,
                );
                $modalidadTapiceria = $calculoTap['modalidad_cobro'];
                $montoTapiceria = $calculoTap['monto_estimado'];
                $descTarifaTap = $calculoTap['descripcion_tarifa'];
            } else {
                $proveedorGeneralId = $piezasCatalogo->whereNotNull('proveedor_id')->first()?->proveedor_id;
                $totalPiezasCombinadas = $cantidadPiezas + $piezasEsponja;
                if ($piezasCatalogo->isNotEmpty() && $piezasCatalogo->every(static fn (AlistamientoTapiceriaPieza $p): bool => $p->tarifa_unitaria_proveedor !== null)) {
                    $montoTapiceria = round((float) $piezasCatalogo->sum('tarifa_unitaria_proveedor'), 2);
                } else {
                    $tarifaBase = AlistamientoTapiceriaPieza::query()
                        ->whereNotNull('tarifa_unitaria_proveedor')
                        ->value('tarifa_unitaria_proveedor');
                    if ($tarifaBase !== null) {
                        $montoTapiceria = round($totalPiezasCombinadas * (float) $tarifaBase, 2);
                    }
                }
            }

            $partesDesglose = [];
            if ($cantidadPiezas > 0) {
                $partesDesglose[] = $cantidadPiezas === 1 ? '1 pieza tapicería' : "{$cantidadPiezas} piezas tapicería";
            }
            if ($piezasEsponja > 0) {
                $partesDesglose[] = $piezasEsponja === 1 ? '1 pieza esponja' : "{$piezasEsponja} piezas esponja";
            }
            $desgloseTexto = implode(' + ', $partesDesglose);

            if ($modalidadTapiceria === ProveedorAlistamiento::MODALIDAD_POR_ORDEN && $piezasEsponja === 0) {
                $tituloTapiceria = $claseNombre ? "Tapicería (Por orden — {$claseNombre})" : 'Tapicería (Por orden)';
            } elseif ($piezasEsponja > 0) {
                $tituloTapiceria = "Tapicería: {$desgloseTexto}".($claseNombre ? " ({$claseNombre})" : '');
            } else {
                $etiquetaCantidadTap = $cantidadPiezas === 1 ? '1 pieza' : "{$cantidadPiezas} piezas";
                $tituloTapiceria = $claseNombre
                    ? "Tapicería ({$etiquetaCantidadTap} — {$claseNombre})"
                    : "Servicio de tapicería ({$cantidadPiezas} pieza(s))";
            }

            $partesDetalle = array_filter([
                $desgloseTexto !== '' ? $desgloseTexto : null,
                $descTarifaTap,
                $nombresPiezas !== [] ? 'Piezas: '.implode(', ', $nombresPiezas) : null,
                trim((string) ($inspeccion['tapiceria_observacion'] ?? '')) ?: null,
            ]);

            $ordenes[] = [
                'firma' => 'tapiceria:servicio',
                'categoria_item' => 'Tapicería',
                'tipo_orden' => 'tapiceria',
                'proveedor_id' => $proveedorGeneralId !== null ? (int) $proveedorGeneralId : null,
                'proveedor_alistamiento_id' => $provTapiceriaAlist?->id,
                'proveedor_alistamiento_nombre' => $provTapiceriaAlist?->nombre,
                'cantidad_piezas' => $cantidadPiezas,
                'piezas_esponja' => $piezasEsponja,
                'modalidad_cobro' => $modalidadTapiceria,
                'monto_estimado' => $montoTapiceria,
                'item_payload' => [
                    'categoria' => 'Tapicería',
                    'item' => $tituloTapiceria,
                    'cantidad' => $cantidadPiezas + $piezasEsponja,
                    'piezas_tapiceria' => $cantidadPiezas,
                    'piezas_esponja' => $piezasEsponja,
                    'modalidad_cobro' => $modalidadTapiceria,
                    'clase_vehiculo' => $claseNombre,
                    'motivo' => $provTapiceriaAlist !== null
                        ? "Tarifario {$provTapiceriaAlist->nombre}"
                        : 'Requerido en Etapa 1 Alistamiento',
                    'detalle' => implode(' · ', $partesDetalle),
                ],
            ];
        }

        if ($inspeccion['requiere_volante'] === true) {
            $provVolanteAlist = $resolverProveedorAlistamiento('volantes', $inspeccion['volante_proveedor_id'] ?? null);
            $servicioVolante = $provVolanteAlist === null
                ? AlistamientoServicioFijo::query()
                    ->where('clave', 'volante')
                    ->where('activo', true)
                    ->first()
                : null;

            $calculoVolante = $provVolanteAlist !== null
                ? TarifarioAlistamientoService::calcularCostoEstimado($provVolanteAlist, $idClaseVehiculo, 1)
                : null;
            $modalidadVolante = $calculoVolante['modalidad_cobro'] ?? ProveedorAlistamiento::MODALIDAD_POR_ORDEN;
            $etiquetaModVolante = $modalidadVolante === ProveedorAlistamiento::MODALIDAD_POR_PIEZA ? '1 pieza' : 'Por orden';
            $tituloVolante = $provVolanteAlist !== null && $claseNombre
                ? "Volante ({$etiquetaModVolante} — {$claseNombre})"
                : ($servicioVolante?->nombre ?? 'Tapizado / Arreglo de Volante');

            $ordenes[] = [
                'firma' => 'volante:tapizado',
                'categoria_item' => 'Volante',
                'tipo_orden' => 'volante',
                'proveedor_id' => $servicioVolante?->proveedor_id !== null ? (int) $servicioVolante->proveedor_id : null,
                'proveedor_alistamiento_id' => $provVolanteAlist?->id,
                'proveedor_alistamiento_nombre' => $provVolanteAlist?->nombre,
                'cantidad_piezas' => 1,
                'modalidad_cobro' => $modalidadVolante,
                'monto_estimado' => $calculoVolante !== null
                    ? $calculoVolante['monto_estimado']
                    : ($servicioVolante?->valor_fijo !== null ? (float) $servicioVolante->valor_fijo : null),
                'item_payload' => [
                    'categoria' => 'Volante',
                    'item' => $tituloVolante,
                    'cantidad' => 1,
                    'modalidad_cobro' => $modalidadVolante,
                    'clase_vehiculo' => $claseNombre,
                    'motivo' => $provVolanteAlist !== null
                        ? "Tarifario {$provVolanteAlist->nombre}"
                        : ($servicioVolante?->proveedor_id !== null
                            ? 'Orden con proveedor y tarifa predefinida'
                            : 'Requerido en Etapa 1 Alistamiento'),
                    'detalle' => trim(implode(' · ', array_filter([
                        $calculoVolante['descripcion_tarifa'] ?? null,
                        (string) ($inspeccion['volante_observacion'] ?? ''),
                    ]))),
                ],
            ];
        }

        if ($inspeccion['requiere_plasticos'] === true) {
            $cantPlasticos = max(1, (int) ($inspeccion['plasticos_cantidad_piezas'] ?? 1));
            $provPlasticos = $resolverProveedorAlistamiento('plasticos', $inspeccion['plasticos_proveedor_id'] ?? null);
            $calculoPlasticos = $provPlasticos !== null
                ? TarifarioAlistamientoService::calcularCostoEstimado($provPlasticos, $idClaseVehiculo, $cantPlasticos)
                : null;
            $modalidadPlasticos = $calculoPlasticos['modalidad_cobro'] ?? null;
            $etiquetaModPlasticos = $modalidadPlasticos === ProveedorAlistamiento::MODALIDAD_POR_PIEZA
                ? ($cantPlasticos === 1 ? '1 pieza' : "{$cantPlasticos} piezas")
                : 'Por orden';
            $tituloPlasticos = $provPlasticos !== null && $claseNombre
                ? "Plásticos ({$etiquetaModPlasticos} — {$claseNombre})"
                : 'Reparación / reposición de plásticos';

            $ordenes[] = [
                'firma' => 'plasticos:reparacion',
                'categoria_item' => 'Plásticos',
                'tipo_orden' => 'plasticos',
                'proveedor_id' => null,
                'proveedor_alistamiento_id' => $provPlasticos?->id,
                'proveedor_alistamiento_nombre' => $provPlasticos?->nombre,
                'cantidad_piezas' => $calculoPlasticos['cantidad_piezas'] ?? $cantPlasticos,
                'modalidad_cobro' => $modalidadPlasticos,
                'monto_estimado' => $calculoPlasticos['monto_estimado'] ?? null,
                'item_payload' => [
                    'categoria' => 'Plásticos',
                    'item' => $tituloPlasticos,
                    'cantidad' => $calculoPlasticos['cantidad_piezas'] ?? $cantPlasticos,
                    'modalidad_cobro' => $modalidadPlasticos,
                    'clase_vehiculo' => $claseNombre,
                    'motivo' => $provPlasticos !== null
                        ? "Tarifario {$provPlasticos->nombre}"
                        : 'Requerido en Etapa 1 Alistamiento',
                    'detalle' => trim(implode(' · ', array_filter([
                        $calculoPlasticos['descripcion_tarifa'] ?? null,
                        (string) ($inspeccion['plasticos_detalle'] ?? ''),
                    ]))),
                ],
            ];
        }

        if ($inspeccion['requiere_tapacubos'] === true) {
            $cantTapacubos = (int) ($inspeccion['tapacubos_cantidad'] ?? 1);
            $ordenes[] = [
                'firma' => 'tapacubos:reposicion',
                'categoria_item' => 'Tapacubos',
                'tipo_orden' => 'tapacubos',
                'proveedor_id' => null,
                'monto_estimado' => null,
                'item_payload' => [
                    'categoria' => 'Tapacubos',
                    'item' => "Tapacubos (x{$cantTapacubos})",
                    'cantidad' => $cantTapacubos,
                    'motivo' => 'Orden genérica sin proveedor definido',
                    'detalle' => (string) ($inspeccion['tapacubos_observacion'] ?? ''),
                ],
            ];
        }

        // Bloque C: Repuestos dinámicos
        foreach ($inspeccion['repuestos'] ?? [] as $rep) {
            $nombre = (string) $rep['nombre'];
            $cant = (int) ($rep['cantidad'] ?? 1);
            $estadoLlantaClave = $rep['estado_llanta'] ?? null;
            $estadoLlantaTexto = $estadoLlantaClave !== null
                ? (CatalogoRepuestoAlistamiento::ESTADOS_LLANTA_REQUERIDA[$estadoLlantaClave] ?? $estadoLlantaClave)
                : null;

            $partesDetalle = array_filter([
                "Cantidad: {$cant}",
                $estadoLlantaTexto !== null ? "Estado actual llanta: {$estadoLlantaTexto}" : null,
                trim((string) ($rep['observacion'] ?? '')) ?: null,
            ]);

            $ordenes[] = [
                'firma' => 'repuesto:'.mb_strtolower($nombre, 'UTF-8'),
                'categoria_item' => 'Repuesto',
                'tipo_orden' => 'repuesto',
                'proveedor_id' => null,
                'monto_estimado' => null,
                'item_payload' => [
                    'categoria' => 'Repuesto',
                    'item' => $cant > 1 ? "{$nombre} (x{$cant})" : $nombre,
                    'cantidad' => $cant,
                    'estado_llanta' => $estadoLlantaTexto,
                    'motivo' => $estadoLlantaTexto !== null
                        ? "Llanta: {$estadoLlantaTexto}"
                        : 'Repuesto requerido en Etapa 1',
                    'detalle' => implode(' · ', $partesDetalle),
                ],
            ];
        }

        // Bloque D: Accesorios dinámicos
        foreach ($inspeccion['accesorios'] ?? [] as $acc) {
            $nombre = (string) $acc['nombre'];
            $cant = (int) ($acc['cantidad'] ?? 1);
            $partesDetalle = array_filter([
                "Cantidad: {$cant}",
                trim((string) ($acc['observacion'] ?? '')) ?: null,
            ]);

            $ordenes[] = [
                'firma' => 'accesorio:'.mb_strtolower($nombre, 'UTF-8'),
                'categoria_item' => 'Accesorio',
                'tipo_orden' => 'accesorio',
                'proveedor_id' => null,
                'monto_estimado' => null,
                'item_payload' => [
                    'categoria' => 'Accesorio',
                    'item' => $cant > 1 ? "{$nombre} (x{$cant})" : $nombre,
                    'cantidad' => $cant,
                    'motivo' => 'Accesorio requerido en Etapa 1',
                    'detalle' => implode(' · ', $partesDetalle),
                ],
            ];
        }

        return $ordenes;
    }

    /**
     * Persiste la inspección de Etapa 1 y genera/actualiza las solicitudes automáticas en Compras.
     *
     * @param  array<string, mixed>  $inspeccionEntrada
     * @return array{ordenes_creadas: int, total_requerimientos: int}
     */
    public function guardarYSincronizarCompras(
        User $usuario,
        Vehiculo $vehiculo,
        array $inspeccionEntrada,
    ): array {
        $vehiculo->loadMissing('clase:id_clase,nombre');
        $inspeccion = self::normalizarInspeccion($inspeccionEntrada);
        $ordenesCalculadas = $this->construirOrdenesCompras($inspeccion, $vehiculo);
        $creadasCount = 0;
        $repuestosCreadosCount = 0;
        $serviciosCreadosCount = 0;

        DB::transaction(function () use (
            $usuario,
            $vehiculo,
            $inspeccion,
            $ordenesCalculadas,
            &$creadasCount,
            &$repuestosCreadosCount,
            &$serviciosCreadosCount,
        ): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->with('estado:id_estado,nombre')
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $vehiculoBloqueado->estado?->nombre === 'En Alistamiento',
                409,
                'Solo se puede registrar la Etapa 1 mientras el vehículo se encuentra En Alistamiento.',
            );

            $alistamiento = AlistamientoVehiculo::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->whereIn('estado', ['pendiente', 'en_proceso'])
                ->orderByDesc('id_alistamiento')
                ->lockForUpdate()
                ->first();

            if ($alistamiento === null) {
                $alistamiento = AlistamientoVehiculo::query()->create([
                    'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                    'placa_referencia' => $vehiculoBloqueado->id_vehiculo,
                    'user_id' => $usuario->id,
                    'estado' => 'en_proceso',
                    'checklist_verificacion' => [],
                    'fecha_inicio' => now(),
                ]);
            }

            $datosAlistamientoUpdate = [
                'user_id' => $alistamiento->user_id ?? $usuario->id,
                'estado' => $alistamiento->estado === 'pendiente' ? 'en_proceso' : $alistamiento->estado,
                'inspeccion_etapa1' => $inspeccion,
                'etapa1_guardada_en' => now(),
            ];
            if (Schema::hasColumn('alistamientos_vehiculos', 'cantidad_placas')) {
                $datosAlistamientoUpdate['cantidad_placas'] = ($inspeccion['estado_placa'] ?? 'buen_estado') === 'mal_estado'
                    ? (int) ($inspeccion['cantidad_placas'] ?? 1)
                    : 1;
                $datosAlistamientoUpdate['tipo_trabajo_placa'] = ($inspeccion['estado_placa'] ?? 'buen_estado') === 'mal_estado'
                    ? (string) ($inspeccion['tipo_trabajo_placa'] ?? 'restauracion')
                    : null;
            }
            if (Schema::hasColumn('alistamientos_vehiculos', 'piezas_esponja')) {
                $datosAlistamientoUpdate['piezas_esponja'] = $inspeccion['requiere_tapiceria'] === true
                    ? (int) ($inspeccion['piezas_esponja'] ?? 0)
                    : 0;
            }
            if (Schema::hasColumn('alistamientos_vehiculos', 'requiere_lijado_externo')) {
                $datosAlistamientoUpdate['requiere_lijado_externo'] = (bool) ($inspeccion['requiere_lijado_externo'] ?? false);
            }
            if (Schema::hasColumn('alistamientos_vehiculos', 'orden_trabajo_interno')) {
                $datosAlistamientoUpdate['orden_trabajo_interno'] = $inspeccion['orden_trabajo_interno'] ?? null;
            }
            $alistamiento->update($datosAlistamientoUpdate);

            if (Schema::hasTable('alistamiento_interno_ordenes')) {
                $ordenTrabajo = is_array($inspeccion['orden_trabajo_interno'] ?? null)
                    ? $inspeccion['orden_trabajo_interno']
                    : [];

                $ordenInternaPendiente = AlistamientoInternoOrden::query()
                    ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                    ->where('modulo', AlistamientoInternoOrden::MODULO_INTERNO)
                    ->where('estado', AlistamientoInternoOrden::ESTADO_PENDIENTE)
                    ->latest('id')
                    ->first();

                if ($ordenInternaPendiente !== null && ($ordenTrabajo['definida'] ?? false) === true) {
                    $ordenInternaPendiente->update([
                        'detalle_orden_trabajo' => $ordenTrabajo,
                        'minutos_estimados' => (int) ($ordenTrabajo['total_minutos'] ?? 0),
                    ]);
                }

                $ordenExternaPendiente = AlistamientoInternoOrden::query()
                    ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                    ->where('modulo', AlistamientoInternoOrden::MODULO_EXTERNO)
                    ->where('estado', AlistamientoInternoOrden::ESTADO_PENDIENTE)
                    ->latest('id')
                    ->first();

                if ($ordenExternaPendiente !== null) {
                    $ordenExternaPendiente->update([
                        'requiere_lijado' => (bool) ($inspeccion['requiere_lijado_externo'] ?? false),
                    ]);
                }
            }

            // Limpiar solicitudes anteriores de Etapa 1 que sigan en 'pendiente' para reflejar la edición actual
            SolicitudCompraAlistamiento::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->where('origen', self::ORIGEN_ETAPA_1)
                ->where('estado', 'pendiente')
                ->delete();

            // Evitar duplicar requerimientos que Compras ya pasó a 'en_gestion' o 'comprado'
            $solicitudesEnCurso = SolicitudCompraAlistamiento::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->where('origen', self::ORIGEN_ETAPA_1)
                ->whereIn('estado', ['en_gestion', 'comprado'])
                ->get();

            $firmasEnCurso = [];
            foreach ($solicitudesEnCurso as $solExistente) {
                $cat = mb_strtolower((string) ($solExistente->categoria_item ?? ''), 'UTF-8');
                foreach ((array) $solExistente->items_faltantes as $it) {
                    $nombreIt = mb_strtolower((string) ($it['item'] ?? ''), 'UTF-8');
                    $firmasEnCurso["{$cat}:{$nombreIt}"] = true;
                }
            }

            foreach ($ordenesCalculadas as $ordenData) {
                $claveUnica = mb_strtolower($ordenData['categoria_item'].':'.$ordenData['item_payload']['item'], 'UTF-8');
                if (isset($firmasEnCurso[$claveUnica])) {
                    continue;
                }

                $categoriaSolicitud = SolicitudCompraAlistamiento::determinarCategoriaSolicitud(
                    $ordenData['tipo_orden'] ?? null,
                    $ordenData['categoria_item'] ?? null,
                    $ordenData['item_payload']['item'] ?? null,
                );

                $datosCrear = [
                    'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                    'placa_referencia' => $vehiculoBloqueado->id_vehiculo,
                    'id_alistamiento' => $alistamiento->id_alistamiento,
                    'solicitante_user_id' => $usuario->id,
                    'origen' => self::ORIGEN_ETAPA_1,
                    'categoria_solicitud' => $categoriaSolicitud,
                    'categoria_item' => $ordenData['categoria_item'],
                    'tipo_orden' => $ordenData['tipo_orden'],
                    'proveedor_id' => $ordenData['proveedor_id'],
                    'monto_estimado' => $ordenData['monto_estimado'],
                    'items_faltantes' => [$ordenData['item_payload']],
                    'observaciones' => $categoriaSolicitud === SolicitudCompraAlistamiento::CATEGORIA_SERVICIO
                        ? "Servicio externo solicitado en Etapa 1 por {$usuario->name}."
                        : "Generado automáticamente desde Alistamiento (Etapa 1) por {$usuario->name}.",
                    'estado' => 'pendiente',
                ];

                if (Schema::hasColumn('solicitudes_compra_alistamiento', 'proveedor_alistamiento_id')) {
                    $datosCrear['proveedor_alistamiento_id'] = $ordenData['proveedor_alistamiento_id'] ?? null;
                    $datosCrear['proveedor_alistamiento_nombre'] = $ordenData['proveedor_alistamiento_nombre'] ?? null;
                    $datosCrear['cantidad_piezas'] = $ordenData['cantidad_piezas'] ?? null;
                    $datosCrear['modalidad_cobro'] = $ordenData['modalidad_cobro'] ?? null;
                }
                if (Schema::hasColumn('solicitudes_compra_alistamiento', 'cantidad_placas')) {
                    $datosCrear['cantidad_placas'] = $ordenData['cantidad_placas'] ?? null;
                    $datosCrear['tipo_trabajo_placa'] = $ordenData['tipo_trabajo_placa'] ?? null;
                }
                if (Schema::hasColumn('solicitudes_compra_alistamiento', 'piezas_esponja')) {
                    $datosCrear['piezas_esponja'] = (int) ($ordenData['piezas_esponja'] ?? 0);
                }

                SolicitudCompraAlistamiento::query()->create($datosCrear);

                $creadasCount++;
                if ($categoriaSolicitud === SolicitudCompraAlistamiento::CATEGORIA_SERVICIO) {
                    $serviciosCreadosCount++;
                } else {
                    $repuestosCreadosCount++;
                }
            }

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Inspección Etapa 1 Alistamiento']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => sprintf(
                    'Inspección Etapa 1 guardada por %s · %d requerimiento(s) detectado(s): %d para Compras (repuestos/herramientas) y %d en Servicios Externos de Alistamiento.',
                    $usuario->name,
                    count($ordenesCalculadas),
                    $repuestosCreadosCount,
                    $serviciosCreadosCount,
                ),
                'fecha_movimiento' => now(),
            ]);
        });

        if ($repuestosCreadosCount > 0) {
            NotificacionService::enviarARol(
                ['Compras', 'Administrador'],
                [
                    'categoria' => 'compras_faltantes',
                    'prioridad' => 'alta',
                    'titulo' => "Nuevos requerimientos de repuestos Etapa 1 ({$vehiculo->id_vehiculo})",
                    'mensaje' => "{$usuario->name} registró {$repuestosCreadosCount} solicitud(es) de repuestos/herramientas desde Etapa 1 de Alistamiento para {$vehiculo->id_vehiculo}.",
                    'url_accion' => '/compras',
                    'referencia_placa' => $vehiculo->id_vehiculo,
                    'actor_nombre' => $usuario->name,
                ],
                $usuario->id,
            );
        }

        return [
            'ordenes_creadas' => $creadasCount,
            'repuestos_creados' => $repuestosCreadosCount,
            'servicios_creados' => $serviciosCreadosCount,
            'total_requerimientos' => count($ordenesCalculadas),
        ];
    }
}

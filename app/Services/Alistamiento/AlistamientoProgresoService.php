<?php

namespace App\Services\Alistamiento;

use App\Models\AlistamientoVehiculo;

class AlistamientoProgresoService
{
    /**
     * Calcula el objeto estructurado `progreso_etapas` (porcentaje global 0-100 y
     * desglose visual de ítems cumplidos vs. pendientes para cada una de las 4 etapas).
     *
     * @param  array<string, mixed>  $inspeccionEtapa1
     * @param  array<string, array<string, mixed>>  $etapa2Servicios
     * @param  array<string, array<string, mixed>>  $etapa3Servicios
     * @return array<string, mixed>
     */
    public static function calcular(
        string $categoriaIngreso,
        string $estadoAlistamiento,
        string $estadoVehiculo,
        bool $etapa1Guardada,
        array $inspeccionEtapa1,
        int $comprasTotal,
        int $comprasSaldadas,
        int $comprasPendientes,
        array $etapa2Servicios,
        array $etapa3Servicios,
        ?string $nivelCombustible,
        ?int $idPatioDestino,
        ?string $patioDestinoNombre,
    ): array {
        $enInstalaciones = in_array($estadoAlistamiento, ['pendiente', 'en_proceso', 'completado'], true);

        // 0. Ponderación inicial de recepción / llegada a instalaciones (20 pts)
        $puntajeRecepcion = 0;
        if ($categoriaIngreso === 'particular' || $enInstalaciones) {
            $puntajeRecepcion = 20;
        } elseif ($estadoAlistamiento === 'pendiente_retiro') {
            $puntajeRecepcion = 10;
        } elseif ($estadoAlistamiento === 'listo_para_retirar') {
            $puntajeRecepcion = 5;
        }

        // 1. ETAPA 1 — Inspección y Compras (25 pts)
        $itemsEtapa1 = [];
        if ($etapa1Guardada) {
            $fluidosMarcados = (bool) ($inspeccionEtapa1['cambio_aceite'] ?? false)
                || (bool) ($inspeccionEtapa1['refrigerante'] ?? false);
            $itemsEtapa1[] = [
                'texto' => $fluidosMarcados ? 'Fluidos con requerimiento' : 'Fluidos revisados',
                'estado' => ($fluidosMarcados && $comprasPendientes > 0) ? 'pendiente' : 'ok',
            ];

            $placaMalEstado = ($inspeccionEtapa1['estado_placa'] ?? 'buen_estado') === 'mal_estado';
            $itemsEtapa1[] = [
                'texto' => $placaMalEstado ? 'Placa requiere reposición' : 'Placa verificada',
                'estado' => ($placaMalEstado && $comprasPendientes > 0) ? 'pendiente' : 'ok',
            ];

            $esteticaMarcada = (bool) ($inspeccionEtapa1['requiere_tapiceria'] ?? false)
                || (bool) ($inspeccionEtapa1['requiere_volante'] ?? false)
                || (bool) ($inspeccionEtapa1['requiere_plasticos'] ?? false)
                || (bool) ($inspeccionEtapa1['requiere_tapacubos'] ?? false);
            $itemsEtapa1[] = [
                'texto' => $esteticaMarcada ? 'Tapicería/Volante/Plásticos con pedido' : 'Tapicería/Volante/Plásticos OK',
                'estado' => ($esteticaMarcada && $comprasPendientes > 0) ? 'pendiente' : 'ok',
            ];

            if ($comprasTotal > 0) {
                $itemsEtapa1[] = [
                    'texto' => "{$comprasSaldadas}/{$comprasTotal} compras saldadas",
                    'estado' => $comprasPendientes === 0 ? 'ok' : 'pendiente',
                ];
            } else {
                $itemsEtapa1[] = [
                    'texto' => 'Sin pedidos pendientes en Compras',
                    'estado' => 'ok',
                ];
            }
        } else {
            $itemsEtapa1[] = [
                'texto' => 'Inspección técnica pendiente',
                'estado' => 'pendiente',
            ];
            if ($comprasPendientes > 0) {
                $itemsEtapa1[] = [
                    'texto' => "{$comprasPendientes} req. pendiente(s) en Compras",
                    'estado' => 'pendiente',
                ];
            } elseif ($comprasTotal > 0) {
                $itemsEtapa1[] = [
                    'texto' => "{$comprasSaldadas}/{$comprasTotal} compras saldadas",
                    'estado' => 'ok',
                ];
            }
        }

        if ($etapa1Guardada && $comprasPendientes === 0) {
            $estadoEtapa1 = 'completado';
            $puntajeEtapa1 = 25;
        } elseif ($etapa1Guardada || $comprasSaldadas > 0) {
            $estadoEtapa1 = 'en_progreso';
            $puntajeEtapa1 = 15;
        } else {
            $estadoEtapa1 = 'pendiente';
            $puntajeEtapa1 = 0;
        }

        // 2. ETAPA 2 — Preparación para la Venta (25 pts)
        $metaEtapa2 = [
            'lavanderia' => 'Lavandería',
            'pintura' => 'Pintura',
            'electronica' => 'Electrónica',
            'mecanica' => 'Mecánica',
        ];
        $itemsEtapa2 = [];
        $etapa2Pendientes = 0;
        $etapa2Saldados = 0;
        $etapa2EnProceso = 0;

        foreach ($metaEtapa2 as $clave => $etiqueta) {
            $srv = $etapa2Servicios[$clave] ?? ['estado' => $clave === 'lavanderia' ? 'pendiente' : 'no_aplica'];
            $est = (string) ($srv['estado'] ?? 'no_aplica');
            $arrastrados = is_array($srv['items_arrastrados_conductor'] ?? null)
                ? $srv['items_arrastrados_conductor']
                : [];
            $tieneId = ($srv['id'] ?? null) !== null;

            if ($est === 'saldado') {
                $etapa2Saldados++;
                $itemsEtapa2[] = [
                    'clave' => $clave,
                    'texto' => "{$etiqueta}: Saldado",
                    'estado' => 'ok',
                ];
            } elseif ($est === 'no_aplica') {
                $esResueltoSinCosto = in_array($clave, ['electronica', 'mecanica'], true)
                    && ($arrastrados !== [] || $tieneId);
                $itemsEtapa2[] = [
                    'clave' => $clave,
                    'texto' => $esResueltoSinCosto ? "{$etiqueta}: Sin costo ext." : "{$etiqueta}: No aplica",
                    'estado' => $esResueltoSinCosto ? 'ok' : 'na',
                ];
            } else {
                $etapa2Pendientes++;
                if ($est === 'en_proceso') {
                    $etapa2EnProceso++;
                }
                $sufijo = $arrastrados !== [] ? ' ('.count($arrastrados).' fallo'.(count($arrastrados) === 1 ? '' : 's').')' : '';
                $itemsEtapa2[] = [
                    'clave' => $clave,
                    'texto' => "{$etiqueta}: Pendiente{$sufijo}",
                    'estado' => 'pendiente',
                ];
            }
        }

        if ($enInstalaciones && $etapa2Pendientes === 0) {
            $estadoEtapa2 = 'completado';
            $puntajeEtapa2 = 25;
        } elseif ($etapa2Saldados > 0 || $etapa2EnProceso > 0) {
            $estadoEtapa2 = 'en_progreso';
            $totalActivos2 = max(1, $etapa2Saldados + $etapa2Pendientes);
            $puntajeEtapa2 = max(8, (int) round(25 * ($etapa2Saldados / $totalActivos2)));
        } else {
            $estadoEtapa2 = 'pendiente';
            $puntajeEtapa2 = 0;
        }

        // 3. ETAPA 3 — Acabado Final y Combustible (20 pts)
        $metaEtapa3 = [
            'pulido' => 'Pulido',
            'limpieza_interiores' => 'Limpieza Interiores',
        ];
        $itemsEtapa3 = [];
        $etapa3Pendientes = 0;
        $etapa3Saldados = 0;

        foreach ($metaEtapa3 as $clave => $etiqueta) {
            $srv = $etapa3Servicios[$clave] ?? ['estado' => 'no_aplica'];
            $est = (string) ($srv['estado'] ?? 'no_aplica');

            if ($est === 'saldado') {
                $etapa3Saldados++;
                $itemsEtapa3[] = [
                    'clave' => $clave,
                    'texto' => "{$etiqueta}: Saldado",
                    'estado' => 'ok',
                ];
            } elseif ($est === 'no_aplica') {
                $itemsEtapa3[] = [
                    'clave' => $clave,
                    'texto' => "{$etiqueta}: No aplica",
                    'estado' => 'na',
                ];
            } else {
                $etapa3Pendientes++;
                $itemsEtapa3[] = [
                    'clave' => $clave,
                    'texto' => "{$etiqueta}: Pendiente",
                    'estado' => 'pendiente',
                ];
            }
        }

        $combustibleRegistrado = is_string($nivelCombustible) && trim($nivelCombustible) !== '';
        $combustibleBajo = $combustibleRegistrado
            && in_array($nivelCombustible, AlistamientoVehiculo::NIVELES_COMBUSTIBLE_ALERTA, true);
        $etiquetaCombustible = $combustibleRegistrado
            ? (AlistamientoVehiculo::NIVELES_COMBUSTIBLE[$nivelCombustible] ?? $nivelCombustible)
            : 'Sin registrar';

        $itemsEtapa3[] = [
            'clave' => 'combustible',
            'texto' => $combustibleRegistrado
                ? "Combustible: {$etiquetaCombustible}"
                : 'Combustible: Sin registrar',
            'estado' => ! $combustibleRegistrado
                ? 'pendiente'
                : ($combustibleBajo ? 'alerta' : 'ok'),
        ];

        if ($enInstalaciones && $etapa3Pendientes === 0 && $combustibleRegistrado && ! $combustibleBajo) {
            $estadoEtapa3 = 'completado';
            $puntajeEtapa3 = 20;
        } elseif ($combustibleRegistrado || $etapa3Saldados > 0 || $etapa3Pendientes > 0) {
            $estadoEtapa3 = 'en_progreso';
            $puntajeEtapa3 = 10;
        } else {
            $estadoEtapa3 = 'pendiente';
            $puntajeEtapa3 = 0;
        }

        // 4. ETAPA 4 — Asignación de Patio y Liberación (10 pts)
        $yaLiberado = $estadoAlistamiento === 'completado' || $estadoVehiculo === 'Disponible';
        $tienePatioPreseleccionado = $idPatioDestino !== null
            && $patioDestinoNombre !== null
            && $patioDestinoNombre !== 'Alistamiento';

        if ($yaLiberado) {
            $estadoEtapa4 = 'completado';
            $puntajeEtapa4 = 10;
            $itemsEtapa4 = [
                ['texto' => 'Patio asignado: '.($patioDestinoNombre ?: 'Definido'), 'estado' => 'ok'],
                ['texto' => 'Disponible en Inventario', 'estado' => 'ok'],
            ];
        } elseif ($tienePatioPreseleccionado) {
            $estadoEtapa4 = 'en_progreso';
            $puntajeEtapa4 = 5;
            $itemsEtapa4 = [
                ['texto' => "Patio preseleccionado: {$patioDestinoNombre}", 'estado' => 'ok'],
                ['texto' => 'Pendiente liberar a Disponible', 'estado' => 'pendiente'],
            ];
        } else {
            $estadoEtapa4 = 'pendiente';
            $puntajeEtapa4 = 0;
            $itemsEtapa4 = [
                ['texto' => 'Pendiente definir patio destino', 'estado' => 'pendiente'],
            ];
        }

        $porcentajeGlobal = min(
            100,
            max(0, $puntajeRecepcion + $puntajeEtapa1 + $puntajeEtapa2 + $puntajeEtapa3 + $puntajeEtapa4),
        );

        $tienePendientesComprasOServicios = $comprasPendientes > 0
            || ($enInstalaciones && ($etapa2Pendientes > 0 || $etapa3Pendientes > 0))
            || $combustibleBajo;

        $listoParaEtapa4 = $enInstalaciones
            && ! $yaLiberado
            && $estadoEtapa1 === 'completado'
            && $estadoEtapa2 === 'completado'
            && $estadoEtapa3 === 'completado';

        return [
            'porcentaje_global' => $porcentajeGlobal,
            'tiene_pendientes_compras_o_servicios' => $tienePendientesComprasOServicios,
            'listo_para_etapa4' => $listoParaEtapa4,
            'compras_total' => $comprasTotal,
            'compras_saldadas' => $comprasSaldadas,
            'compras_pendientes' => $comprasPendientes,
            'etapas' => [
                [
                    'clave' => 'etapa1',
                    'numero' => 1,
                    'titulo' => 'Inspección y Compras',
                    'estado' => $estadoEtapa1,
                    'items' => $itemsEtapa1,
                ],
                [
                    'clave' => 'etapa2',
                    'numero' => 2,
                    'titulo' => 'Preparación Venta',
                    'estado' => $estadoEtapa2,
                    'items' => $itemsEtapa2,
                ],
                [
                    'clave' => 'etapa3',
                    'numero' => 3,
                    'titulo' => 'Acabado y Combustible',
                    'estado' => $estadoEtapa3,
                    'items' => $itemsEtapa3,
                ],
                [
                    'clave' => 'etapa4',
                    'numero' => 4,
                    'titulo' => 'Asignación de Patio',
                    'estado' => $estadoEtapa4,
                    'items' => $itemsEtapa4,
                ],
            ],
        ];
    }
}

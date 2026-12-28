<?php

namespace App\Services\Alistamiento;

use App\Models\AlistamientoPreparacionServicio;
use App\Models\AlistamientoVehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Proveedor;
use App\Models\ProveedorLimpiezaInteriores;
use App\Models\ProveedorPulido;
use App\Models\RegistroPago;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_movimiento;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\Costos\CostoVehiculoService;
use App\Services\NotificacionService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AlistamientoEtapa3Service
{
    /**
     * Construye el mapa estructurado de los 2 servicios opcionales de Etapa 3
     * (Pulido y Limpieza de Interiores) para un vehículo.
     *
     * @param  Collection<string, AlistamientoPreparacionServicio>  $serviciosPorTipo
     * @return array<string, array<string, mixed>>
     */
    public static function construirBloquesParaVehiculo(
        ?string $idVehiculo,
        Collection $serviciosPorTipo,
    ): array {
        $bloques = [];

        foreach (AlistamientoPreparacionServicio::TIPOS_ETAPA3 as $tipo => $etiqueta) {
            /** @var AlistamientoPreparacionServicio|null $reg */
            $reg = $serviciosPorTipo->get($tipo);

            if ($reg !== null) {
                $bloques[$tipo] = [
                    'id' => $reg->id,
                    'tipo_servicio' => $tipo,
                    'etiqueta' => $etiqueta,
                    'es_opcional' => true,
                    'estado' => $reg->estado,
                    'proveedor_nombre' => $reg->proveedor_nombre ?? '',
                    'proveedor_pulido_id' => $reg->proveedor_pulido_id,
                    'proveedor_limpieza_interiores_id' => $reg->proveedor_limpieza_interiores_id,
                    'descripcion_trabajo' => $reg->descripcion_trabajo ?? '',
                    'monto_final' => $reg->monto_final !== null ? round((float) $reg->monto_final, 2) : null,
                    'numero_factura' => $reg->numero_factura ?? '',
                    'fecha_comprobante' => $reg->fecha_comprobante?->format('Y-m-d'),
                    'nombre_pagador' => $reg->nombre_pagador ?? '',
                    'numero_comprobante' => $reg->numero_comprobante ?? '',
                    'banco_comprobante' => $reg->banco_comprobante ?? '',
                    'factura_url' => $reg->ruta_factura
                        ? route('alistamiento.etapa3.archivo.ver', [$reg->id, 'factura'])
                        : null,
                    'comprobante_url' => $reg->ruta_comprobante
                        ? route('alistamiento.etapa3.archivo.ver', [$reg->id, 'comprobante'])
                        : null,
                    'saldado_por_nombre' => $reg->saldadoPor?->name,
                    'fecha_saldado' => $reg->fecha_saldado?->format('d/m/Y H:i'),
                ];

                continue;
            }

            $bloques[$tipo] = [
                'id' => null,
                'tipo_servicio' => $tipo,
                'etiqueta' => $etiqueta,
                'es_opcional' => true,
                'estado' => 'no_aplica',
                'proveedor_nombre' => '',
                'proveedor_pulido_id' => null,
                'proveedor_limpieza_interiores_id' => null,
                'descripcion_trabajo' => '',
                'monto_final' => null,
                'numero_factura' => '',
                'fecha_comprobante' => null,
                'nombre_pagador' => '',
                'numero_comprobante' => '',
                'banco_comprobante' => '',
                'factura_url' => null,
                'comprobante_url' => null,
                'saldado_por_nombre' => null,
                'fecha_saldado' => null,
            ];
        }

        return $bloques;
    }

    /**
     * Guarda la configuración/estado de Pulido o Limpieza de Interiores sin liquidar todavía.
     *
     * @param  array<string, mixed>  $validated
     */
    public static function guardarConfiguracionServicio(
        User $usuario,
        Vehiculo $vehiculo,
        array $validated,
    ): AlistamientoPreparacionServicio {
        $tipo = (string) $validated['tipo_servicio'];
        $estadoSolicitado = (string) ($validated['estado'] ?? 'pendiente');

        return DB::transaction(function () use ($usuario, $vehiculo, $validated, $tipo, $estadoSolicitado): AlistamientoPreparacionServicio {
            $orden = AlistamientoVehiculo::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->latest('id_alistamiento')
                ->first();

            $existente = AlistamientoPreparacionServicio::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->where('tipo_servicio', $tipo)
                ->lockForUpdate()
                ->first();

            if ($existente !== null && $existente->estado === 'saldado') {
                throw ValidationException::withMessages([
                    'tipo_servicio' => 'Este servicio de Etapa 3 ya fue saldado con factura y comprobante.',
                ]);
            }

            $proveedorGeneral = ! empty($validated['proveedor_id'])
                ? Proveedor::query()->find((int) $validated['proveedor_id'])
                : null;
            $proveedorNombre = $proveedorGeneral?->nombre ?? self::resolverProveedorNombre($tipo, $validated);

            $datosServicio = [
                'orden_alistamiento_id' => $orden?->id_alistamiento,
                'es_opcional' => true,
                'proveedor_nombre' => $proveedorNombre,
                'proveedor_pulido_id' => $tipo === 'pulido' && ! empty($validated['proveedor_pulido_id'])
                    ? (int) $validated['proveedor_pulido_id']
                    : null,
                'proveedor_limpieza_interiores_id' => $tipo === 'limpieza_interiores' && ! empty($validated['proveedor_limpieza_interiores_id'])
                    ? (int) $validated['proveedor_limpieza_interiores_id']
                    : null,
                'descripcion_trabajo' => self::limpiarTexto($validated['descripcion_trabajo'] ?? null),
                'estado' => $estadoSolicitado,
            ];
            if (Schema::hasColumn('alistamiento_preparacion_servicios', 'proveedor_id')) {
                $datosServicio['proveedor_id'] = $proveedorGeneral?->id_proveedor;
            }

            $servicio = AlistamientoPreparacionServicio::query()->updateOrCreate(
                [
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'tipo_servicio' => $tipo,
                ],
                $datosServicio,
            );

            if ($estadoSolicitado !== 'no_aplica' && Schema::hasTable('solicitudes_compra_alistamiento')) {
                $etiqueta = AlistamientoPreparacionServicio::TIPOS_ETAPA3[$tipo] ?? ucfirst($tipo);
                $descripcion = self::limpiarTexto($validated['descripcion_trabajo'] ?? null);
                $itemPayload = [
                    'categoria' => $etiqueta,
                    'item' => "Servicio de {$etiqueta}",
                    'cantidad' => 1,
                    'motivo' => 'Solicitado en Etapa 3 de Alistamiento',
                    'detalle' => $descripcion ?? '',
                ];

                $solicitudExistente = SolicitudCompraAlistamiento::query()
                    ->where('id_vehiculo', $vehiculo->id_vehiculo)
                    ->where('origen', 'Etapa 3')
                    ->where('tipo_orden', $tipo)
                    ->where('estado', '!=', 'comprado')
                    ->lockForUpdate()
                    ->first();

                $datosSolicitud = [
                    'id_alistamiento' => $orden?->id_alistamiento,
                    'solicitante_user_id' => $usuario->id,
                    'categoria_solicitud' => SolicitudCompraAlistamiento::CATEGORIA_SERVICIO,
                    'categoria_item' => $etiqueta,
                    'proveedor_id' => $proveedorGeneral?->id_proveedor,
                    'proveedor_alistamiento_nombre' => $proveedorNombre !== '' ? $proveedorNombre : null,
                    'items_faltantes' => [$itemPayload],
                    'observaciones' => $descripcion ?: "Solicitado en Etapa 3 por {$usuario->name}.",
                ];

                if ($solicitudExistente !== null) {
                    $solicitudExistente->update($datosSolicitud);
                } else {
                    SolicitudCompraAlistamiento::query()->create([
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'placa_referencia' => $vehiculo->id_vehiculo,
                        'origen' => 'Etapa 3',
                        'tipo_orden' => $tipo,
                        'estado' => 'pendiente',
                        ...(Schema::hasColumn('solicitudes_compra_alistamiento', 'estado_servicio')
                            ? ['estado_servicio' => SolicitudCompraAlistamiento::ESTADO_SERVICIO_SOLICITADO]
                            : []),
                        ...$datosSolicitud,
                    ]);
                }
            }

            if ($estadoSolicitado === 'no_aplica') {
                $etiqueta = AlistamientoPreparacionServicio::TIPOS_ETAPA3[$tipo] ?? $tipo;
                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Alistamiento Etapa 3 — Servicio Omitido']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => sprintf(
                        'Etapa 3 (%s) marcado como No requiere por %s%s.',
                        $etiqueta,
                        $usuario->name,
                        $servicio->descripcion_trabajo ? " · Detalle: {$servicio->descripcion_trabajo}" : '',
                    ),
                    'fecha_movimiento' => now(),
                ]);
            }

            return $servicio;
        });
    }

    /**
     * Liquida Pulido o Limpieza de Interiores con Factura + Comprobante en disco privado `local`,
     * registra el costo en `costos_vehiculos` (`Alistamiento - Etapa 3`), recalcula
     * `vehiculos.gastos_acumulados`, registra en `registro_pagos` y asienta el Kardex.
     *
     * @param  array<string, mixed>  $validated
     */
    public static function saldarServicio(
        Request $request,
        Vehiculo $vehiculo,
        array $validated,
    ): AlistamientoPreparacionServicio {
        $usuario = $request->user();
        $tipo = (string) $validated['tipo_servicio'];
        $carpeta = "alistamiento/etapa3/{$vehiculo->id_vehiculo}";

        // Almacenamiento estrictamente privado en disco 'local'
        $rutaFactura = $request->file('archivo_factura')->store($carpeta, 'local');
        $rutaComprobante = $request->file('archivo_comprobante')->store($carpeta, 'local');

        if (! is_string($rutaFactura) || ! is_string($rutaComprobante)) {
            if (is_string($rutaFactura)) {
                Storage::disk('local')->delete($rutaFactura);
            }
            if (is_string($rutaComprobante)) {
                Storage::disk('local')->delete($rutaComprobante);
            }
            throw new RuntimeException('No se pudieron almacenar la factura y el comprobante privados.');
        }

        $montoFinal = round((float) $validated['monto_final'], 2);
        $fechaComp = self::limpiarTexto($validated['fecha_comprobante'] ?? null) ?? now()->format('Y-m-d');
        $datosOcr = null;
        if (is_string($validated['datos_ocr_comprobante'] ?? null) && trim($validated['datos_ocr_comprobante']) !== '') {
            $dec = json_decode($validated['datos_ocr_comprobante'], true);
            if (is_array($dec)) {
                $datosOcr = $dec;
            }
        }

        try {
            return DB::transaction(function () use (
                $usuario,
                $vehiculo,
                $validated,
                $tipo,
                $montoFinal,
                $fechaComp,
                $rutaFactura,
                $rutaComprobante,
                $datosOcr,
            ): AlistamientoPreparacionServicio {
                $vehiculoBloqueado = Vehiculo::query()
                    ->whereKey($vehiculo->id_vehiculo)
                    ->lockForUpdate()
                    ->firstOrFail();

                $orden = AlistamientoVehiculo::query()
                    ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                    ->latest('id_alistamiento')
                    ->first();

                $existente = AlistamientoPreparacionServicio::query()
                    ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                    ->where('tipo_servicio', $tipo)
                    ->lockForUpdate()
                    ->first();

                if ($existente !== null && $existente->estado === 'saldado') {
                    throw ValidationException::withMessages([
                        'tipo_servicio' => 'Este servicio de Etapa 3 ya fue saldado anteriormente.',
                    ]);
                }

                $proveedorNombre = self::resolverProveedorNombre($tipo, $validated);
                $numeroFactura = self::limpiarTexto($validated['numero_factura'] ?? null);
                $nombrePagador = self::limpiarTexto($validated['nombre_pagador'] ?? null);
                $numeroComprobante = self::limpiarTexto($validated['numero_comprobante'] ?? null);
                $bancoComprobante = self::limpiarTexto($validated['banco_comprobante'] ?? null);
                $descripcionTrabajo = self::limpiarTexto($validated['descripcion_trabajo'] ?? null);
                $lecturaManual = (bool) ($validated['lectura_manual_forzada'] ?? false);

                $servicio = AlistamientoPreparacionServicio::query()->updateOrCreate(
                    [
                        'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                        'tipo_servicio' => $tipo,
                    ],
                    [
                        'orden_alistamiento_id' => $orden?->id_alistamiento,
                        'es_opcional' => true,
                        'proveedor_nombre' => $proveedorNombre,
                        'proveedor_pulido_id' => $tipo === 'pulido' && ! empty($validated['proveedor_pulido_id'])
                            ? (int) $validated['proveedor_pulido_id']
                            : null,
                        'proveedor_limpieza_interiores_id' => $tipo === 'limpieza_interiores' && ! empty($validated['proveedor_limpieza_interiores_id'])
                            ? (int) $validated['proveedor_limpieza_interiores_id']
                            : null,
                        'descripcion_trabajo' => $descripcionTrabajo,
                        'estado' => 'saldado',
                        'monto_final' => $montoFinal,
                        'numero_factura' => $numeroFactura,
                        'ruta_factura' => $rutaFactura,
                        'ruta_comprobante' => $rutaComprobante,
                        'fecha_comprobante' => $fechaComp,
                        'nombre_pagador' => $nombrePagador,
                        'numero_comprobante' => $numeroComprobante,
                        'banco_comprobante' => $bancoComprobante,
                        'lectura_manual_forzada' => $lecturaManual,
                        'datos_ocr_json' => $datosOcr,
                        'saldado_por_user_id' => $usuario->id,
                        'fecha_saldado' => now(),
                    ],
                );

                $etiqueta = AlistamientoPreparacionServicio::TIPOS_ETAPA3[$tipo] ?? $tipo;
                $conceptoCosto = "Alistamiento Etapa 3 — {$etiqueta}"
                    .($proveedorNombre ? " ({$proveedorNombre})" : '')
                    .($descripcionTrabajo ? ": {$descripcionTrabajo}" : '');

                // 1. Registrar en costos_vehiculos y recalcular vehiculos.gastos_acumulados
                CostoVehiculoService::registrarDesdeOrigenExterno(
                    $vehiculoBloqueado,
                    'Alistamiento - Etapa 3',
                    $servicio->id,
                    [
                        'user_id' => $usuario->id,
                        'proveedor_id' => null,
                        'categoria' => $servicio->categoriaCostoVehiculo(),
                        'concepto' => mb_substr($conceptoCosto, 0, 255),
                        'monto' => $montoFinal,
                        'fecha_pago' => $fechaComp,
                        'nombre_pagador' => $nombrePagador,
                        'numero_comprobante' => $numeroComprobante,
                        'numero_factura' => $numeroFactura,
                        'banco_comprobante' => $bancoComprobante,
                        'ruta_comprobante' => $rutaComprobante,
                        'ruta_factura' => $rutaFactura,
                        'lectura_manual_forzada' => $lecturaManual,
                        'datos_ocr_json' => $datosOcr,
                        'observaciones' => $descripcionTrabajo,
                    ],
                );

                // 2. Registrar en registro_pagos centralizado
                if (Schema::hasTable('registro_pagos')) {
                    RegistroPago::query()->create([
                        'modulo_origen' => 'alistamiento_etapa3',
                        'referencia_id' => $servicio->id,
                        'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                        'proveedor_id' => null,
                        'user_id' => $usuario->id,
                        'fecha_comprobante' => $fechaComp,
                        'nombre_pagador' => $nombrePagador,
                        'numero_comprobante' => $numeroComprobante,
                        'monto_comprobante' => $montoFinal,
                        'banco_comprobante' => $bancoComprobante,
                        'ruta_comprobante' => $rutaComprobante,
                        'lectura_manual_forzada' => $lecturaManual,
                        'datos_ocr_comprobante' => $datosOcr,
                        'observaciones' => $conceptoCosto,
                    ]);
                }

                // 3. Registrar movimiento auditable en el Kardex
                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Alistamiento Etapa 3 — Servicio Saldado']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => sprintf(
                        'Etapa 3 (%s) saldado por %s%s%s · Monto: $%s (sumado a gastos acumulados: $%s).',
                        $etiqueta,
                        $usuario->name,
                        $proveedorNombre ? " · Proveedor: {$proveedorNombre}" : '',
                        $numeroFactura ? " · Fact.: {$numeroFactura}" : '',
                        number_format($montoFinal, 2, '.', ','),
                        number_format((float) $vehiculoBloqueado->fresh()->gastos_acumulados, 2, '.', ','),
                    ),
                    'fecha_movimiento' => now(),
                ]);

                return $servicio;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete([$rutaFactura, $rutaComprobante]);
            throw $exception;
        }
    }

    /**
     * Guarda el nivel de combustible en la orden de alistamiento del vehículo.
     * Si es menor a 1/2 tanque ('reserva' o '1/4' o 'menos_1/2') y no se ha enviado
     * alerta previa, crea una solicitud en Compras, notifica al rol Compras y asienta Kardex.
     *
     * @return array{orden: AlistamientoVehiculo, alerta_creada: bool, etiqueta_nivel: string}
     */
    public static function guardarNivelCombustible(
        User $usuario,
        Vehiculo $vehiculo,
        string $nivel,
    ): array {
        $etiquetaNivel = AlistamientoVehiculo::NIVELES_COMBUSTIBLE[$nivel] ?? $nivel;
        $requiereAlerta = in_array($nivel, AlistamientoVehiculo::NIVELES_COMBUSTIBLE_ALERTA, true);
        $alertaCreada = false;

        $orden = DB::transaction(function () use (
            $usuario,
            $vehiculo,
            $nivel,
            $etiquetaNivel,
            $requiereAlerta,
            &$alertaCreada,
        ): AlistamientoVehiculo {
            $ordenBloqueada = AlistamientoVehiculo::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->latest('id_alistamiento')
                ->lockForUpdate()
                ->first();

            if ($ordenBloqueada === null) {
                $ordenBloqueada = AlistamientoVehiculo::query()->create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'placa_referencia' => $vehiculo->id_vehiculo,
                    'user_id' => $usuario->id,
                    'lugar_retiro' => $vehiculo->lugar_retiro,
                    'estado' => 'en_proceso',
                    'fecha_inicio' => now(),
                ]);
            }

            $ordenBloqueada->nivel_combustible = $nivel;

            if ($requiereAlerta && ! $ordenBloqueada->alerta_combustible_enviada) {
                $descripcionSolicitud = "Abastecimiento de combustible (Nivel reportado: {$etiquetaNivel})";

                SolicitudCompraAlistamiento::query()->create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'placa_referencia' => $vehiculo->id_vehiculo,
                    'id_alistamiento' => $ordenBloqueada->id_alistamiento,
                    'solicitante_user_id' => $usuario->id,
                    'origen' => 'Alistamiento - Etapa 3',
                    'categoria_item' => 'Combustible',
                    'tipo_orden' => 'generica',
                    'items_faltantes' => [[
                        'categoria' => 'Combustible',
                        'item' => $descripcionSolicitud,
                        'motivo' => 'Nivel bajo de combustible (< 1/2 tanque)',
                        'detalle' => "Nivel registrado en Etapa 3 de Alistamiento: {$etiquetaNivel}.",
                    ]],
                    'observaciones' => $descripcionSolicitud,
                    'estado' => 'pendiente',
                ]);

                $ordenBloqueada->alerta_combustible_enviada = true;
                $alertaCreada = true;

                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Alistamiento Etapa 3 — Alerta de Combustible']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => sprintf(
                        'Etapa 3: nivel de combustible bajo (%s) registrado por %s. Se generó solicitud automática de abastecimiento en Compras.',
                        $etiquetaNivel,
                        $usuario->name,
                    ),
                    'fecha_movimiento' => now(),
                ]);
            }

            $ordenBloqueada->save();

            return $ordenBloqueada;
        });

        if ($alertaCreada) {
            NotificacionService::enviarARol(
                'Compras',
                [
                    'categoria' => 'compras_faltantes',
                    'prioridad' => 'alta',
                    'titulo' => "Combustible bajo en {$vehiculo->id_vehiculo} ({$etiquetaNivel})",
                    'mensaje' => "El vehículo {$vehiculo->id_vehiculo} registró nivel de combustible «{$etiquetaNivel}» (< 1/2 tanque) en Alistamiento Etapa 3. Se generó un requerimiento de abastecimiento en Compras.",
                    'url_accion' => '/compras',
                    'referencia_placa' => $vehiculo->id_vehiculo,
                    'actor_nombre' => $usuario->name,
                ],
                $usuario->id,
            );
        }

        return [
            'orden' => $orden,
            'alerta_creada' => $alertaCreada,
            'etiqueta_nivel' => $etiquetaNivel,
        ];
    }

    public static function servirArchivoPrivado(
        Request $request,
        AlistamientoPreparacionServicio $servicio,
        string $tipo,
    ): StreamedResponse {
        abort_unless(in_array($tipo, ['factura', 'comprobante'], true), 404);
        abort_unless(
            array_key_exists($servicio->tipo_servicio, AlistamientoPreparacionServicio::TIPOS_ETAPA3),
            404,
        );

        $ruta = $tipo === 'factura' ? $servicio->ruta_factura : $servicio->ruta_comprobante;
        abort_unless(
            is_string($ruta) && $ruta !== '' && Storage::disk('local')->exists($ruta),
            404,
        );

        $headers = ['X-Content-Type-Options' => 'nosniff'];

        if ($request->boolean('download')) {
            $ext = pathinfo($ruta, PATHINFO_EXTENSION) ?: 'pdf';

            return Storage::disk('local')->download(
                $ruta,
                "etapa3-{$servicio->tipo_servicio}-{$tipo}-{$servicio->id_vehiculo}.{$ext}",
                $headers,
            );
        }

        return Storage::disk('local')->response($ruta, null, $headers);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private static function resolverProveedorNombre(string $tipo, array $validated): ?string
    {
        if ($tipo === 'pulido' && ! empty($validated['proveedor_pulido_id'])) {
            $prov = ProveedorPulido::query()->find((int) $validated['proveedor_pulido_id']);
            if ($prov !== null) {
                return $prov->nombre;
            }
        }

        if ($tipo === 'limpieza_interiores' && ! empty($validated['proveedor_limpieza_interiores_id'])) {
            $prov = ProveedorLimpiezaInteriores::query()->find((int) $validated['proveedor_limpieza_interiores_id']);
            if ($prov !== null) {
                return $prov->nombre;
            }
        }

        return self::limpiarTexto($validated['proveedor_nombre'] ?? null);
    }

    private static function limpiarTexto(mixed $valor): ?string
    {
        if (! is_string($valor)) {
            return null;
        }
        $limpio = trim($valor);

        return $limpio === '' ? null : $limpio;
    }
}

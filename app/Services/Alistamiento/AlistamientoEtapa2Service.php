<?php

namespace App\Services\Alistamiento;

use App\Http\Controllers\UbicacionVehiculoController;
use App\Models\AlistamientoPreparacionServicio;
use App\Models\AlistamientoVehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\ProveedorLavanderia;
use App\Models\ProveedorPintura;
use App\Models\RegistroPago;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_movimiento;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\ContabilidadService;
use App\Services\Costos\CostoVehiculoService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AlistamientoEtapa2Service
{
    /**
     * Construye el mapa estructurado de los 4 bloques de Etapa 2 para un vehículo,
     * arrastrando automáticamente fallos eléctricos y mecánicos del checklist del Conductor.
     *
     * @param  array<string, mixed>  $checklistSencillo
     * @param  Collection<string, AlistamientoPreparacionServicio>  $serviciosPorTipo
     * @return array<string, array<string, mixed>>
     */
    public static function construirBloquesParaVehiculo(
        ?string $idVehiculo,
        array $checklistSencillo,
        Collection $serviciosPorTipo,
    ): array {
        $fallosElectricosConductor = self::extraerFallosConductor($checklistSencillo, 'electronica');
        $fallosMecanicosConductor = self::extraerFallosConductor($checklistSencillo, 'mecanica');

        $arrastrePorTipo = [
            'lavanderia' => [],
            'pintura' => [],
            'electronica' => $fallosElectricosConductor,
            'mecanica' => $fallosMecanicosConductor,
        ];

        $bloques = [];

        foreach (AlistamientoPreparacionServicio::TIPOS as $tipo => $etiqueta) {
            /** @var AlistamientoPreparacionServicio|null $reg */
            $reg = $serviciosPorTipo->get($tipo);
            $arrastrados = $arrastrePorTipo[$tipo];

            if ($reg !== null) {
                $itemsArrastrados = is_array($reg->items_arrastrados_conductor) && $reg->items_arrastrados_conductor !== []
                    ? $reg->items_arrastrados_conductor
                    : $arrastrados;

                $bloques[$tipo] = [
                    'id' => $reg->id,
                    'tipo_servicio' => $tipo,
                    'etiqueta' => $etiqueta,
                    'es_opcional' => (bool) $reg->es_opcional,
                    'estado' => $reg->estado,
                    'proveedor_nombre' => $reg->proveedor_nombre ?? '',
                    'proveedor_lavanderia_id' => $reg->proveedor_lavanderia_id,
                    'proveedor_pintura_id' => $reg->proveedor_pintura_id,
                    'cantidad_piezas' => $reg->cantidad_piezas,
                    'items_arrastrados_conductor' => $itemsArrastrados,
                    'descripcion_trabajo' => $reg->descripcion_trabajo ?? '',
                    'monto_final' => $reg->monto_final !== null ? round((float) $reg->monto_final, 2) : null,
                    'numero_factura' => $reg->numero_factura ?? '',
                    'fecha_comprobante' => $reg->fecha_comprobante?->format('Y-m-d'),
                    'nombre_pagador' => $reg->nombre_pagador ?? '',
                    'numero_comprobante' => $reg->numero_comprobante ?? '',
                    'banco_comprobante' => $reg->banco_comprobante ?? '',
                    'factura_url' => $reg->ruta_factura
                        ? route('alistamiento.etapa2.archivo.ver', [$reg->id, 'factura'])
                        : null,
                    'comprobante_url' => $reg->ruta_comprobante
                        ? route('alistamiento.etapa2.archivo.ver', [$reg->id, 'comprobante'])
                        : null,
                    'saldado_por_nombre' => $reg->saldadoPor?->name,
                    'fecha_saldado' => $reg->fecha_saldado?->format('d/m/Y H:i'),
                ];

                continue;
            }

            $estadoPorDefecto = match ($tipo) {
                'lavanderia' => 'pendiente',
                'pintura' => 'no_aplica',
                'electronica' => $fallosElectricosConductor !== [] ? 'pendiente' : 'no_aplica',
                'mecanica' => $fallosMecanicosConductor !== [] ? 'pendiente' : 'no_aplica',
            };

            $bloques[$tipo] = [
                'id' => null,
                'tipo_servicio' => $tipo,
                'etiqueta' => $etiqueta,
                'es_opcional' => $tipo !== 'lavanderia',
                'estado' => $estadoPorDefecto,
                'proveedor_nombre' => '',
                'proveedor_lavanderia_id' => null,
                'proveedor_pintura_id' => null,
                'cantidad_piezas' => null,
                'items_arrastrados_conductor' => $arrastrados,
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
     * Extrae la lista de fallos marcados por el Conductor en Sistema Eléctrico o Mecánico.
     *
     * @param  array<string, mixed>  $checklistSencillo
     * @return list<string>
     */
    public static function extraerFallosConductor(array $checklistSencillo, string $tipo): array
    {
        if ($tipo === 'electronica') {
            if (($checklistSencillo['todo_electrico_ok'] ?? true) !== false) {
                return [];
            }
            $lista = is_array($checklistSencillo['fallos_electricos'] ?? null)
                ? array_values(array_filter(array_map('strval', $checklistSencillo['fallos_electricos'])))
                : [];
            $detalle = trim((string) ($checklistSencillo['fallos_electricos_detalle'] ?? ''));
            if ($detalle !== '') {
                $lista[] = "Obs.: {$detalle}";
            }

            return $lista !== [] ? $lista : ['Fallo eléctrico reportado sin especificar'];
        }

        if ($tipo === 'mecanica') {
            if (($checklistSencillo['todo_mecanico_ok'] ?? true) !== false) {
                return [];
            }
            $lista = is_array($checklistSencillo['fallos_mecanicos'] ?? null)
                ? array_values(array_filter(array_map('strval', $checklistSencillo['fallos_mecanicos'])))
                : [];
            $detalle = trim((string) ($checklistSencillo['fallos_mecanicos_detalle'] ?? ''));
            if ($detalle !== '') {
                $lista[] = "Obs.: {$detalle}";
            }

            return $lista !== [] ? $lista : ['Novedad mecánica reportada sin especificar'];
        }

        return [];
    }

    /**
     * Guarda la configuración/estado de un bloque de Etapa 2 (ej. activar, marcar no aplica / resuelto sin costo,
     * elegir proveedor o piezas) sin liquidar todavía.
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
                    'tipo_servicio' => 'Este servicio ya fue saldado con factura y comprobante.',
                ]);
            }

            $proveedorNombre = self::resolverProveedorNombre($tipo, $validated);
            $arrastrados = $orden !== null && is_array($orden->checklist_sencillo)
                ? self::extraerFallosConductor($orden->checklist_sencillo, $tipo)
                : [];

            $servicio = AlistamientoPreparacionServicio::query()->updateOrCreate(
                [
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'tipo_servicio' => $tipo,
                ],
                [
                    'orden_alistamiento_id' => $orden?->id_alistamiento,
                    'es_opcional' => $tipo !== 'lavanderia',
                    'proveedor_nombre' => $proveedorNombre,
                    'proveedor_lavanderia_id' => $tipo === 'lavanderia' && ! empty($validated['proveedor_lavanderia_id'])
                        ? (int) $validated['proveedor_lavanderia_id']
                        : null,
                    'proveedor_pintura_id' => $tipo === 'pintura' && ! empty($validated['proveedor_pintura_id'])
                        ? (int) $validated['proveedor_pintura_id']
                        : null,
                    'cantidad_piezas' => $tipo === 'pintura' && isset($validated['cantidad_piezas']) && $validated['cantidad_piezas'] !== ''
                        ? (int) $validated['cantidad_piezas']
                        : null,
                    'items_arrastrados_conductor' => $arrastrados !== [] ? $arrastrados : ($existente?->items_arrastrados_conductor ?? null),
                    'descripcion_trabajo' => self::limpiarTexto($validated['descripcion_trabajo'] ?? null),
                    'estado' => $estadoSolicitado,
                ],
            );

            if ($estadoSolicitado === 'no_aplica') {
                $etiqueta = AlistamientoPreparacionServicio::TIPOS[$tipo] ?? $tipo;
                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Alistamiento Etapa 2 — Servicio Omitido / Sin Costo']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => sprintf(
                        'Etapa 2 (%s) marcado como No Aplica / Resuelto sin costo externo por %s%s.',
                        $etiqueta,
                        $usuario->name,
                        $servicio->descripcion_trabajo ? " · Detalle: {$servicio->descripcion_trabajo}" : '',
                    ),
                    'fecha_movimiento' => now(),
                ]);
            } elseif (trim((string) $proveedorNombre) !== '') {
                $etiqueta = AlistamientoPreparacionServicio::TIPOS[$tipo] ?? ucfirst($tipo);
                $responsableTrasladoId = isset($validated['responsable_traslado_id']) && is_numeric($validated['responsable_traslado_id'])
                    ? (int) $validated['responsable_traslado_id']
                    : null;

                UbicacionVehiculoController::registrarSolicitudDesdeServicioProveedor(
                    $usuario,
                    $vehiculo,
                    (string) $proveedorNombre,
                    $etiqueta,
                    $responsableTrasladoId,
                    $servicio->descripcion_trabajo,
                );
            }

            return $servicio;
        });
    }

    /**
     * Guarda en bloque los 4 servicios opcionales de Etapa 2 y envía los seleccionados
     * directamente como solicitudes a la pestaña "Servicios" de Alistamiento (sin pedir
     * factura ni comprobante en Etapa 2).
     *
     * @param  array<string, array{requiere?: bool, descripcion_trabajo?: ?string}>  $serviciosInput
     * @return array{enviados: int, nombres: list<string>}
     */
    public static function guardarEtapa2YEnviarAServicios(
        User $usuario,
        Vehiculo $vehiculo,
        array $serviciosInput,
    ): array {
        $enviados = 0;
        $nombresEnviados = [];

        DB::transaction(function () use ($usuario, $vehiculo, $serviciosInput, &$enviados, &$nombresEnviados): void {
            $orden = AlistamientoVehiculo::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->latest('id_alistamiento')
                ->first();

            foreach (AlistamientoPreparacionServicio::TIPOS as $tipo => $etiqueta) {
                $entrada = is_array($serviciosInput[$tipo] ?? null) ? $serviciosInput[$tipo] : [];
                $requiere = filter_var($entrada['requiere'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $descripcion = self::limpiarTexto($entrada['descripcion_trabajo'] ?? null);

                $existente = AlistamientoPreparacionServicio::query()
                    ->where('id_vehiculo', $vehiculo->id_vehiculo)
                    ->where('tipo_servicio', $tipo)
                    ->lockForUpdate()
                    ->first();

                // Si ya fue saldado, respetar el estado cerrado
                if ($existente !== null && $existente->estado === 'saldado') {
                    continue;
                }

                $arrastrados = $orden !== null && is_array($orden->checklist_sencillo)
                    ? self::extraerFallosConductor($orden->checklist_sencillo, $tipo)
                    : [];

                AlistamientoPreparacionServicio::query()->updateOrCreate(
                    [
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'tipo_servicio' => $tipo,
                    ],
                    [
                        'orden_alistamiento_id' => $orden?->id_alistamiento,
                        'es_opcional' => true,
                        'items_arrastrados_conductor' => $arrastrados !== [] ? $arrastrados : ($existente?->items_arrastrados_conductor ?? null),
                        'descripcion_trabajo' => $descripcion,
                        'estado' => $requiere ? 'pendiente' : 'no_aplica',
                    ],
                );

                $solicitudExistente = SolicitudCompraAlistamiento::query()
                    ->where('id_vehiculo', $vehiculo->id_vehiculo)
                    ->where('origen', 'Etapa 2')
                    ->where('tipo_orden', $tipo)
                    ->lockForUpdate()
                    ->first();

                if ($requiere) {
                    $detalleCompleto = trim(implode(' · ', array_filter([
                        $descripcion,
                        $arrastrados !== [] ? 'Conductor: '.implode(', ', $arrastrados) : null,
                    ])));

                    $itemPayload = [
                        'categoria' => $etiqueta,
                        'item' => "Servicio de {$etiqueta}",
                        'cantidad' => 1,
                        'motivo' => 'Solicitado en Etapa 2 de Alistamiento',
                        'detalle' => $detalleCompleto,
                    ];

                    if ($solicitudExistente !== null) {
                        if ($solicitudExistente->estado !== 'comprado') {
                            $solicitudExistente->update([
                                'id_alistamiento' => $orden?->id_alistamiento ?? $solicitudExistente->id_alistamiento,
                                'solicitante_user_id' => $usuario->id,
                                'categoria_solicitud' => SolicitudCompraAlistamiento::CATEGORIA_SERVICIO,
                                'categoria_item' => $etiqueta,
                                'items_faltantes' => [$itemPayload],
                                'observaciones' => $detalleCompleto !== '' ? $detalleCompleto : "Solicitado en Etapa 2 por {$usuario->name}.",
                            ]);
                            $enviados++;
                            $nombresEnviados[] = $etiqueta;
                        }
                    } else {
                        SolicitudCompraAlistamiento::query()->create([
                            'id_vehiculo' => $vehiculo->id_vehiculo,
                            'placa_referencia' => $vehiculo->id_vehiculo,
                            'id_alistamiento' => $orden?->id_alistamiento,
                            'solicitante_user_id' => $usuario->id,
                            'origen' => 'Etapa 2',
                            'categoria_solicitud' => SolicitudCompraAlistamiento::CATEGORIA_SERVICIO,
                            'categoria_item' => $etiqueta,
                            'tipo_orden' => $tipo,
                            'items_faltantes' => [$itemPayload],
                            'observaciones' => $detalleCompleto !== '' ? $detalleCompleto : "Solicitado en Etapa 2 por {$usuario->name}.",
                            'estado' => 'pendiente',
                        ]);
                        $enviados++;
                        $nombresEnviados[] = $etiqueta;
                    }
                } elseif ($solicitudExistente !== null && $solicitudExistente->estado === 'pendiente') {
                    $solicitudExistente->delete();
                }
            }

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Alistamiento Etapa 2 — Solicitud de Servicios']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => $nombresEnviados !== []
                    ? sprintf(
                        'Etapa 2 guardada por %s · Solicitudes enviadas a pestaña Servicios: %s.',
                        $usuario->name,
                        implode(', ', $nombresEnviados),
                    )
                    : "Etapa 2 guardada por {$usuario->name} sin servicios externos requeridos.",
                'fecha_movimiento' => now(),
            ]);
        });

        return [
            'enviados' => $enviados,
            'nombres' => $nombresEnviados,
        ];
    }

    /**
     * Liquida un servicio de Etapa 2 con Factura + Comprobante en disco privado `local`,
     * registra el costo en `costos_vehiculos`, recalcula `vehiculos.gastos_acumulados`,
     * registra en `registro_pagos` y asienta el Kardex (`movimientos_vehiculos`).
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
        $carpeta = "alistamiento/etapa2/{$vehiculo->id_vehiculo}";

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
                $request,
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
                        'tipo_servicio' => 'Este servicio de Etapa 2 ya fue saldado anteriormente.',
                    ]);
                }

                $proveedorNombre = self::resolverProveedorNombre($tipo, $validated);
                $arrastrados = $orden !== null && is_array($orden->checklist_sencillo)
                    ? self::extraerFallosConductor($orden->checklist_sencillo, $tipo)
                    : [];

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
                        'es_opcional' => $tipo !== 'lavanderia',
                        'proveedor_nombre' => $proveedorNombre,
                        'proveedor_lavanderia_id' => $tipo === 'lavanderia' && ! empty($validated['proveedor_lavanderia_id'])
                            ? (int) $validated['proveedor_lavanderia_id']
                            : null,
                        'proveedor_pintura_id' => $tipo === 'pintura' && ! empty($validated['proveedor_pintura_id'])
                            ? (int) $validated['proveedor_pintura_id']
                            : null,
                        'cantidad_piezas' => $tipo === 'pintura' && isset($validated['cantidad_piezas']) && $validated['cantidad_piezas'] !== ''
                            ? (int) $validated['cantidad_piezas']
                            : null,
                        'items_arrastrados_conductor' => $arrastrados !== [] ? $arrastrados : ($existente?->items_arrastrados_conductor ?? null),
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

                $etiqueta = AlistamientoPreparacionServicio::TIPOS[$tipo] ?? $tipo;
                $conceptoCosto = "Alistamiento Etapa 2 — {$etiqueta}"
                    .($proveedorNombre ? " ({$proveedorNombre})" : '')
                    .($descripcionTrabajo ? ": {$descripcionTrabajo}" : '');

                // 1. Registrar en costos_vehiculos y recalcular vehiculos.gastos_acumulados
                CostoVehiculoService::registrarDesdeOrigenExterno(
                    $vehiculoBloqueado,
                    'Alistamiento - Etapa 2',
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
                        'modulo_origen' => 'alistamiento_etapa2',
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

                // 2B. Registrar en Módulo Contable centralizado (idempotente)
                app(ContabilidadService::class)->registrarDesdeModulo([
                    'tipo_movimiento' => 'egreso',
                    'origen_modulo' => 'Alistamiento - Etapa 2',
                    'referencia_tabla' => 'alistamiento_preparacion_servicios',
                    'referencia_id' => $servicio->id,
                    'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                    'id_proveedor' => $request->filled('proveedor_id') ? (int) $request->input('proveedor_id') : null,
                    'user_id' => $usuario->id,
                    'numero_factura' => $numeroFactura,
                    'clave_acceso_sri' => $request->input('clave_acceso_sri') ?: null,
                    'fecha_emision_factura' => $request->input('fecha_emision_factura') ?: $fechaComp,
                    'ruc_emisor' => $request->input('ruc_emisor') ?: null,
                    'razon_social_emisor' => $request->input('razon_social_emisor') ?: $proveedorNombre,
                    'subtotal_0' => $request->filled('subtotal_0') ? (float) $request->input('subtotal_0') : null,
                    'subtotal_iva' => $request->filled('subtotal_iva') ? (float) $request->input('subtotal_iva') : null,
                    'porcentaje_iva' => $request->filled('porcentaje_iva') ? (float) $request->input('porcentaje_iva') : null,
                    'valor_iva' => $request->filled('valor_iva') ? (float) $request->input('valor_iva') : null,
                    'total_factura' => $montoFinal,
                    'retencion_ir_id' => $request->filled('retencion_ir_id') ? (int) $request->input('retencion_ir_id') : null,
                    'retencion_iva_id' => $request->filled('retencion_iva_id') ? (int) $request->input('retencion_iva_id') : null,
                    'numero_comprobante' => $numeroComprobante,
                    'fecha_hora_comprobante' => $fechaComp,
                    'nombre_pagador' => $nombrePagador,
                    'beneficiario' => $proveedorNombre,
                    'ruta_factura' => $rutaFactura,
                    'ruta_comprobante' => $rutaComprobante,
                    'estado' => 'pagado',
                    'datos_ocr_json' => $datosOcr,
                ]);

                // 3. Registrar movimiento auditable en el Kardex
                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Alistamiento Etapa 2 — Servicio Saldado']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => sprintf(
                        'Etapa 2 (%s) saldado por %s%s%s · Monto: $%s (sumado a gastos acumulados: $%s).',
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

    public static function servirArchivoPrivado(
        Request $request,
        AlistamientoPreparacionServicio $servicio,
        string $tipo,
    ): StreamedResponse {
        abort_unless(in_array($tipo, ['factura', 'comprobante'], true), 404);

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
                "etapa2-{$servicio->tipo_servicio}-{$tipo}-{$servicio->id_vehiculo}.{$ext}",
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
        if ($tipo === 'lavanderia' && ! empty($validated['proveedor_lavanderia_id'])) {
            $prov = ProveedorLavanderia::query()->find((int) $validated['proveedor_lavanderia_id']);
            if ($prov !== null) {
                return $prov->nombre;
            }
        }

        if ($tipo === 'pintura' && ! empty($validated['proveedor_pintura_id'])) {
            $prov = ProveedorPintura::query()->find((int) $validated['proveedor_pintura_id']);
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

<?php

namespace App\Http\Controllers;

use App\Models\Movimientos_vehiculo;
use App\Models\Proveedor;
use App\Models\ProveedorAlistamiento;
use App\Models\RegistroPago;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_movimiento;
use App\Models\Vehiculo;
use App\Services\Costos\CostoVehiculoService;
use App\Services\NotificacionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ComprasController extends Controller
{
    public function index(): Response
    {
        $solicitudes = SolicitudCompraAlistamiento::query()
            ->with([
                'vehiculo.marca:id_marca,nombre',
                'vehiculo.clase:id_clase,nombre',
                'vehiculo.color:id_color,nombre',
                'vehiculo.estado:id_estado,nombre',
                'vehiculo.tipoVehiculo:id_tipo_vehiculo,nombre',
                'alistamiento.validacionDocumento:id,datos_ingreso',
                'solicitante:id,name',
                'proveedor:id_proveedor,nombre',
                'proveedorAlistamiento:id,rubro,nombre,modalidad_cobro',
                'saldadoPor:id,name',
            ])
            ->when(
                Schema::hasColumn('solicitudes_compra_alistamiento', 'categoria_solicitud'),
                static fn ($q) => $q->where('categoria_solicitud', SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA),
            )
            ->orderByRaw("CASE estado WHEN 'pendiente' THEN 1 WHEN 'en_gestion' THEN 2 WHEN 'comprado' THEN 3 ELSE 4 END")
            ->orderBy('created_at')
            ->get();

        $sinVehiculo = $solicitudes->filter(static fn (SolicitudCompraAlistamiento $s): bool => $s->vehiculo === null);
        $marcasPorId = $sinVehiculo->isNotEmpty()
            ? DB::table('marca_vehiculos')->pluck('nombre', 'id_marca')
            : collect();
        $coloresPorId = $sinVehiculo->isNotEmpty()
            ? DB::table('color_vehiculos')->pluck('nombre', 'id_color')
            : collect();

        $grupos = [];

        foreach ($solicitudes as $s) {
            $vehiculo = $s->vehiculo;
            $placa = $vehiculo?->id_vehiculo ?? $s->placa_referencia ?? "SOL-{$s->id}";
            $datosIngreso = is_array($s->alistamiento?->validacionDocumento?->datos_ingreso)
                ? $s->alistamiento->validacionDocumento->datos_ingreso
                : [];

            if (! isset($grupos[$placa])) {
                $marca = $vehiculo?->marca?->nombre
                    ?? ($marcasPorId[$datosIngreso['id_marca'] ?? null] ?? null)
                    ?? ($datosIngreso['marca_nombre'] ?? 'Sin marca');
                $color = $vehiculo?->color?->nombre
                    ?? ($coloresPorId[$datosIngreso['id_color'] ?? null] ?? null)
                    ?? ($datosIngreso['color_nombre'] ?? '');

                $grupos[$placa] = [
                    'id_vehiculo' => $vehiculo?->id_vehiculo ?? $placa,
                    'placa' => $placa,
                    'marca' => $marca,
                    'modelo' => $vehiculo?->modelo ?? ($datosIngreso['modelo'] ?? 'Sin modelo'),
                    'anio' => $vehiculo?->anio ?? ($datosIngreso['anio'] ?? null),
                    'color' => $color,
                    'estado_vehiculo' => $vehiculo?->estado?->nombre ?? 'En proceso',
                    'total_pendientes' => 0,
                    'total_saldados' => 0,
                    'monto_total_comprado' => 0.0,
                    'primera_fecha_pendiente' => null,
                    'solicitudes' => [],
                ];
            }

            $esSaldada = $s->estado === 'comprado';
            if ($esSaldada) {
                $grupos[$placa]['total_saldados']++;
                $grupos[$placa]['monto_total_comprado'] = round(
                    $grupos[$placa]['monto_total_comprado'] + (float) ($s->monto_final ?? 0),
                    2,
                );
            } else {
                $grupos[$placa]['total_pendientes']++;
                $ts = $s->created_at?->timestamp;
                if ($ts !== null && ($grupos[$placa]['primera_fecha_pendiente'] === null || $ts < $grupos[$placa]['primera_fecha_pendiente'])) {
                    $grupos[$placa]['primera_fecha_pendiente'] = $ts;
                }
            }

            $grupos[$placa]['solicitudes'][] = [
                'id' => $s->id,
                'placa' => $placa,
                'solicitante_nombre' => $s->solicitante?->name ?? 'Alistamiento',
                'origen' => $s->origen ?: 'Conductor - Recepción',
                'categoria_item' => $s->categoria_item,
                'tipo_orden' => $s->tipo_orden,
                'proveedor_id' => $s->proveedor_id,
                'proveedor_alistamiento_id' => $s->proveedor_alistamiento_id,
                'proveedor_nombre' => $s->proveedor?->nombre
                    ?? $s->proveedorAlistamiento?->nombre
                    ?? $s->proveedor_alistamiento_nombre,
                'cantidad_piezas' => $s->cantidad_piezas,
                'piezas_esponja' => (int) ($s->piezas_esponja ?? 0),
                'cantidad_placas' => $s->cantidad_placas,
                'tipo_trabajo_placa' => $s->tipo_trabajo_placa,
                'tipo_trabajo_placa_etiqueta' => $s->tipo_trabajo_placa
                    ? (SolicitudCompraAlistamiento::TIPOS_TRABAJO_PLACA[$s->tipo_trabajo_placa] ?? $s->tipo_trabajo_placa)
                    : null,
                'modalidad_cobro' => $s->modalidad_cobro,
                'clase_vehiculo' => $vehiculo?->clase?->nombre,
                'monto_estimado' => $s->monto_estimado !== null ? (float) $s->monto_estimado : null,
                'monto_final' => $s->monto_final !== null ? (float) $s->monto_final : null,
                'numero_factura' => $s->numero_factura,
                'factura_url' => $s->ruta_factura ? route('compras.archivo.ver', [$s->id, 'factura']) : null,
                'comprobante_url' => $s->ruta_comprobante ? route('compras.archivo.ver', [$s->id, 'comprobante']) : null,
                'saldado_por_nombre' => $s->saldadoPor?->name,
                'fecha_saldado' => $s->fecha_saldado?->format('d/m/Y H:i'),
                'fecha_comprobante' => $s->fecha_comprobante?->format('Y-m-d'),
                'nombre_pagador' => $s->nombre_pagador,
                'numero_comprobante' => $s->numero_comprobante,
                'banco_comprobante' => $s->banco_comprobante,
                'items_faltantes' => is_array($s->items_faltantes) ? $s->items_faltantes : [],
                'observaciones' => $s->observaciones ?? '',
                'estado' => $s->estado,
                'fecha_reporte' => $s->created_at?->format('d/m/Y H:i'),
            ];
        }

        $vehiculosAgrupados = collect(array_values($grupos))
            ->sort(static function (array $a, array $b): int {
                $tieneA = $a['total_pendientes'] > 0 ? 1 : 0;
                $tieneB = $b['total_pendientes'] > 0 ? 1 : 0;
                if ($tieneA !== $tieneB) {
                    return $tieneB <=> $tieneA;
                }
                if ($a['total_pendientes'] !== $b['total_pendientes']) {
                    return $b['total_pendientes'] <=> $a['total_pendientes'];
                }

                return ($a['primera_fecha_pendiente'] ?? PHP_INT_MAX) <=> ($b['primera_fecha_pendiente'] ?? PHP_INT_MAX);
            })
            ->values();

        $proveedoresAlistamiento = Schema::hasTable('proveedores_alistamiento')
            ? ProveedorAlistamiento::query()
                ->where('activo', true)
                ->orderBy('rubro')
                ->orderBy('nombre')
                ->get(['id', 'rubro', 'nombre', 'modalidad_cobro', 'tarifa_base'])
                ->map(static fn (ProveedorAlistamiento $p): array => [
                    'id' => $p->id,
                    'rubro' => $p->rubro,
                    'rubro_etiqueta' => ProveedorAlistamiento::RUBROS_ETAPA1[$p->rubro] ?? ucfirst($p->rubro),
                    'nombre' => $p->nombre,
                    'modalidad_cobro' => $p->modalidad_cobro,
                    'tarifa_base' => $p->tarifa_base !== null ? (float) $p->tarifa_base : null,
                ])
                ->values()
            : collect();

        return Inertia::render('Compras/Index', [
            'vehiculos' => $vehiculosAgrupados,
            'proveedores' => Proveedor::query()
                ->orderBy('nombre')
                ->get(['id_proveedor', 'nombre', 'tipo']),
            'proveedoresAlistamiento' => $proveedoresAlistamiento,
            'resumen' => [
                'total_vehiculos' => $vehiculosAgrupados->count(),
                'vehiculos_con_pendientes' => $vehiculosAgrupados->where('total_pendientes', '>', 0)->count(),
                'pendientes' => $vehiculosAgrupados->sum('total_pendientes'),
                'saldados' => $vehiculosAgrupados->sum('total_saldados'),
                'monto_total_comprado' => round((float) $vehiculosAgrupados->sum('monto_total_comprado'), 2),
            ],
            'success' => session('success'),
        ]);
    }

    public function actualizarEstado(Request $request, SolicitudCompraAlistamiento $solicitud): RedirectResponse
    {
        $validated = $request->validate([
            'estado' => ['required', 'string', Rule::in(['pendiente', 'en_gestion', 'comprado'])],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ]);

        $solicitud->update([
            'estado' => $validated['estado'],
            'observaciones' => array_key_exists('observaciones', $validated)
                ? (trim((string) $validated['observaciones']) ?: null)
                : $solicitud->observaciones,
        ]);

        return back()->with('success', "Solicitud #{$solicitud->id} actualizada a estado {$validated['estado']}.");
    }

    public function saldar(Request $request, SolicitudCompraAlistamiento $solicitud): RedirectResponse
    {
        $validated = $request->validate([
            'proveedor_id' => ['required_without:proveedor_alistamiento_id', 'nullable', 'integer', 'exists:proveedores,id_proveedor'],
            'proveedor_alistamiento_id' => ['required_without:proveedor_id', 'nullable', 'integer', 'exists:proveedores_alistamiento,id'],
            'monto_final' => ['required', 'numeric', 'min:0.01', 'max:999999.99'],
            'numero_factura' => ['nullable', 'string', 'max:80'],
            'archivo_factura' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'archivo_comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'fecha_comprobante' => ['nullable', 'date'],
            'nombre_pagador' => ['nullable', 'string', 'max:180'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'banco_comprobante' => ['nullable', 'string', 'max:120'],
            'lectura_manual_forzada' => ['nullable', 'boolean'],
            'datos_ocr_comprobante' => ['nullable', 'string', 'max:8000'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ], [
            'proveedor_id.required_without' => 'Debes seleccionar un proveedor para registrar la compra.',
            'proveedor_alistamiento_id.required_without' => 'Debes seleccionar un proveedor para registrar la compra.',
            'monto_final.required' => 'Debes ingresar el monto real pagado.',
            'archivo_factura.required' => 'Es obligatorio adjuntar la factura (PDF o imagen).',
            'archivo_comprobante.required' => 'Es obligatorio adjuntar el comprobante de pago (PDF o imagen).',
        ]);

        $usuario = $request->user();
        $placa = $solicitud->id_vehiculo ?? $solicitud->placa_referencia ?? "SOL-{$solicitud->id}";
        $carpeta = "compras/{$placa}";

        // Almacenamiento estrictamente privado en disco 'local' (storage/app/private/compras/{placa})
        $rutaFactura = $request->file('archivo_factura')->store($carpeta, 'local');
        $rutaComprobante = $request->file('archivo_comprobante')->store($carpeta, 'local');

        if (! is_string($rutaFactura) || ! is_string($rutaComprobante)) {
            if (is_string($rutaFactura)) {
                Storage::disk('local')->delete($rutaFactura);
            }
            if (is_string($rutaComprobante)) {
                Storage::disk('local')->delete($rutaComprobante);
            }
            throw new RuntimeException('No se pudieron guardar los archivos privados de la compra.');
        }

        $pendientesRestantes = 1;
        $montoFinal = round((float) $validated['monto_final'], 2);
        $enviadoABodega = false;
        $conceptoNotificacion = '';

        try {
            DB::transaction(function () use (
                $solicitud,
                $validated,
                $usuario,
                $rutaFactura,
                $rutaComprobante,
                $montoFinal,
                $placa,
                &$pendientesRestantes,
                &$enviadoABodega,
                &$conceptoNotificacion,
            ): void {
                $solBloqueada = SolicitudCompraAlistamiento::query()
                    ->whereKey($solicitud->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($solBloqueada->estado === 'comprado') {
                    throw ValidationException::withMessages([
                        'solicitud' => 'Esta solicitud de compra ya fue saldada anteriormente.',
                    ]);
                }

                $provAlistamiento = ! empty($validated['proveedor_alistamiento_id'])
                    ? ProveedorAlistamiento::query()->findOrFail((int) $validated['proveedor_alistamiento_id'])
                    : null;

                if (! empty($validated['proveedor_id'])) {
                    $proveedor = Proveedor::query()->findOrFail((int) $validated['proveedor_id']);
                } else {
                    $proveedor = Proveedor::query()->firstOrCreate(
                        ['nombre' => $provAlistamiento->nombre],
                        [
                            'ruc' => $provAlistamiento->ruc_ci,
                            'telefono' => $provAlistamiento->telefono,
                            'direccion' => $provAlistamiento->direccion,
                            'tipo' => 'Taller / Alistamiento',
                        ],
                    );
                }
                $numeroFactura = isset($validated['numero_factura']) && trim((string) $validated['numero_factura']) !== ''
                    ? trim((string) $validated['numero_factura'])
                    : null;
                $observaciones = isset($validated['observaciones']) && trim((string) $validated['observaciones']) !== ''
                    ? trim((string) $validated['observaciones'])
                    : $solBloqueada->observaciones;

                $datosOcr = null;
                if (is_string($validated['datos_ocr_comprobante'] ?? null) && trim($validated['datos_ocr_comprobante']) !== '') {
                    $dec = json_decode($validated['datos_ocr_comprobante'], true);
                    if (is_array($dec)) {
                        $datosOcr = $dec;
                    }
                }

                $fechaComp = isset($validated['fecha_comprobante']) && trim((string) $validated['fecha_comprobante']) !== ''
                    ? trim((string) $validated['fecha_comprobante'])
                    : null;
                $nombrePagador = isset($validated['nombre_pagador']) && trim((string) $validated['nombre_pagador']) !== ''
                    ? trim((string) $validated['nombre_pagador'])
                    : null;
                $numComp = isset($validated['numero_comprobante']) && trim((string) $validated['numero_comprobante']) !== ''
                    ? trim((string) $validated['numero_comprobante'])
                    : null;
                $bancoComp = isset($validated['banco_comprobante']) && trim((string) $validated['banco_comprobante']) !== ''
                    ? trim((string) $validated['banco_comprobante'])
                    : null;
                $lecturaManual = (bool) ($validated['lectura_manual_forzada'] ?? false);

                $esRepuestoOHerramienta = ($solBloqueada->categoria_solicitud ?? SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA)
                    === SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA;

                $updateSol = [
                    'estado' => 'comprado',
                    'proveedor_id' => $proveedor->id_proveedor,
                    'monto_final' => $montoFinal,
                    'numero_factura' => $numeroFactura,
                    'ruta_factura' => $rutaFactura,
                    'ruta_comprobante' => $rutaComprobante,
                    'saldado_por_user_id' => $usuario->id,
                    'fecha_saldado' => now(),
                    'fecha_comprobante' => $fechaComp,
                    'nombre_pagador' => $nombrePagador,
                    'numero_comprobante' => $numComp,
                    'monto_comprobante' => $montoFinal,
                    'banco_comprobante' => $bancoComp,
                    'lectura_manual_forzada' => $lecturaManual,
                    'datos_ocr_comprobante' => $datosOcr,
                    'observaciones' => $observaciones,
                ];

                if ($esRepuestoOHerramienta && Schema::hasColumn('solicitudes_compra_alistamiento', 'pendiente_recepcion_bodega')) {
                    $updateSol['pendiente_recepcion_bodega'] = true;
                    $updateSol['recibido_bodega'] = false;
                    $enviadoABodega = true;
                }

                if ($provAlistamiento !== null && Schema::hasColumn('solicitudes_compra_alistamiento', 'proveedor_alistamiento_id')) {
                    $updateSol['proveedor_alistamiento_id'] = $provAlistamiento->id;
                    $updateSol['proveedor_alistamiento_nombre'] = $provAlistamiento->nombre;
                }

                $solBloqueada->update($updateSol);

                if (Schema::hasTable('registro_pagos')) {
                    RegistroPago::query()->create([
                        'modulo_origen' => 'compras',
                        'referencia_id' => $solBloqueada->id,
                        'id_vehiculo' => $solBloqueada->id_vehiculo,
                        'proveedor_id' => $proveedor->id_proveedor,
                        'user_id' => $usuario->id,
                        'fecha_comprobante' => $fechaComp,
                        'nombre_pagador' => $nombrePagador,
                        'numero_comprobante' => $numComp,
                        'monto_comprobante' => $montoFinal,
                        'banco_comprobante' => $bancoComp,
                        'ruta_comprobante' => $rutaComprobante,
                        'lectura_manual_forzada' => $lecturaManual,
                        'datos_ocr_comprobante' => $datosOcr,
                        'observaciones' => $observaciones,
                    ]);
                }

                if ($solBloqueada->id_vehiculo !== null) {
                    $vehiculoBloqueado = Vehiculo::query()
                        ->with('clase:id_clase,nombre')
                        ->whereKey($solBloqueada->id_vehiculo)
                        ->lockForUpdate()
                        ->first();

                    if ($vehiculoBloqueado !== null) {
                        $conceptoCompra = CostoVehiculoService::conceptoDesdeSolicitudCompra(
                            $solBloqueada,
                            $vehiculoBloqueado,
                        );
                        $conceptoNotificacion = $conceptoCompra;

                        CostoVehiculoService::registrarDesdeOrigenExterno(
                            $vehiculoBloqueado,
                            'Compras',
                            $solBloqueada->id,
                            [
                                'user_id' => $usuario->id,
                                'proveedor_id' => $proveedor->id_proveedor,
                                'categoria' => CostoVehiculoService::categoriaDesdeSolicitudCompra($solBloqueada),
                                'concepto' => $conceptoCompra,
                                'monto' => $montoFinal,
                                'fecha_pago' => $fechaComp ?? now()->format('Y-m-d'),
                                'nombre_pagador' => $nombrePagador,
                                'numero_comprobante' => $numComp,
                                'numero_factura' => $numeroFactura,
                                'banco_comprobante' => $bancoComp,
                                'ruta_comprobante' => $rutaComprobante,
                                'ruta_factura' => $rutaFactura,
                                'lectura_manual_forzada' => $lecturaManual,
                                'datos_ocr_json' => $datosOcr,
                                'observaciones' => $observaciones,
                            ],
                        );

                        $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Compra Alistamiento Saldada']);
                        Movimientos_vehiculo::create([
                            'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                            'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                            'id_usuario' => $usuario->id,
                            'descripcion' => sprintf(
                                'Compra confirmada de %s para vehículo %s%s · Proveedor: %s · Monto: $%s (sumado a gastos acumulados: $%s).',
                                $conceptoCompra,
                                $vehiculoBloqueado->id_vehiculo,
                                $enviadoABodega ? '; enviada solicitud de recepción física a Bodega' : '',
                                $proveedor->nombre,
                                number_format($montoFinal, 2, '.', ','),
                                number_format((float) $vehiculoBloqueado->fresh()->gastos_acumulados, 2, '.', ','),
                            ),
                            'fecha_movimiento' => now(),
                        ]);
                    }
                }

                if ($conceptoNotificacion === '') {
                    $conceptoNotificacion = CostoVehiculoService::conceptoDesdeSolicitudCompra($solBloqueada);
                }

                $pendientesRestantes = SolicitudCompraAlistamiento::query()
                    ->where(static function ($q) use ($solBloqueada, $placa): void {
                        if ($solBloqueada->id_vehiculo !== null) {
                            $q->where('id_vehiculo', $solBloqueada->id_vehiculo);
                        } else {
                            $q->where('placa_referencia', $placa);
                        }
                    })
                    ->when(
                        Schema::hasColumn('solicitudes_compra_alistamiento', 'categoria_solicitud'),
                        static fn ($q) => $q->where('categoria_solicitud', SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA),
                    )
                    ->where('estado', '!=', 'comprado')
                    ->count();
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete([$rutaFactura, $rutaComprobante]);
            throw $e;
        }

        if ($enviadoABodega) {
            NotificacionService::enviarARol(
                ['Bodega', 'Administrador'],
                [
                    'categoria' => 'bodega_recepcion',
                    'prioridad' => 'alta',
                    'titulo' => "Repuesto comprado listo para recepción en Bodega ({$placa})",
                    'mensaje' => "Compras confirmó la compra de «{$conceptoNotificacion}» para {$placa}. Confirma su recepción física en Bodega.",
                    'url_accion' => '/bodega',
                    'referencia_placa' => $placa,
                    'actor_nombre' => $usuario->name,
                ],
                $usuario->id,
            );
        }

        if ($pendientesRestantes === 0) {
            NotificacionService::enviarARol(
                ['Alistamiento', 'Jefe de Alistamiento'],
                [
                    'categoria' => 'alistamiento_retiro',
                    'prioridad' => 'alta',
                    'titulo' => "Compras completadas para {$placa}",
                    'mensaje' => "Todas las compras requeridas para la placa {$placa} ya fueron saldadas por {$usuario->name}. Puedes continuar el alistamiento.",
                    'url_accion' => '/alistamiento',
                    'referencia_placa' => $placa,
                    'actor_nombre' => $usuario->name,
                ],
                $usuario->id,
            );
        }

        $sufijoBodega = $enviadoABodega ? ' Se envió orden de recepción física a Bodega.' : '';
        $mensaje = $pendientesRestantes === 0
            ? 'Compra saldada ($'.number_format($montoFinal, 2).") para {$placa}.{$sufijoBodega} Todos los requerimientos de este vehículo están completos y se notificó a Alistamiento."
            : 'Compra saldada ($'.number_format($montoFinal, 2).") para {$placa} y sumada al costo del vehículo.{$sufijoBodega} Quedan {$pendientesRestantes} requerimiento(s) pendiente(s).";

        return back()->with('success', $mensaje);
    }

    public function descargarArchivo(
        Request $request,
        SolicitudCompraAlistamiento $solicitud,
        string $tipo,
    ): StreamedResponse {
        abort_unless(in_array($tipo, ['factura', 'comprobante'], true), 404);

        $ruta = $tipo === 'factura' ? $solicitud->ruta_factura : $solicitud->ruta_comprobante;
        abort_unless(
            is_string($ruta) && $ruta !== '' && Storage::disk('local')->exists($ruta),
            404,
        );

        if ($request->boolean('download')) {
            $ext = pathinfo($ruta, PATHINFO_EXTENSION) ?: 'pdf';
            $placa = $solicitud->id_vehiculo ?? $solicitud->placa_referencia ?? $solicitud->id;

            return Storage::disk('local')->download(
                $ruta,
                "{$tipo}-compra-{$placa}-{$solicitud->id}.{$ext}",
                ['X-Content-Type-Options' => 'nosniff'],
            );
        }

        return Storage::disk('local')->response($ruta, null, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

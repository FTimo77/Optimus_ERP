<?php

namespace App\Http\Controllers;

use App\Models\Movimientos_vehiculo;
use App\Models\Proveedor;
use App\Models\ProveedorAlistamiento;
use App\Models\RegistroPago;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_movimiento;
use App\Models\Vehiculo;
use App\Services\ContabilidadService;
use App\Services\Costos\CostoVehiculoService;
use App\Services\NotificacionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
                'validacionDocumento:id,placa,categoria_ingreso,datos_ingreso,datos_documento,datos_oficiales',
                'alistamiento.validacionDocumento:id,placa,categoria_ingreso,datos_ingreso,datos_documento,datos_oficiales',
                'solicitante:id,name',
                'proveedor:id_proveedor,nombre',
                'proveedorAlistamiento:id,rubro,nombre,modalidad_cobro',
                'saldadoPor:id,name',
            ])
            ->when(
                Schema::hasColumn('solicitudes_compra_alistamiento', 'categoria_solicitud'),
                static fn ($q) => $q->where('categoria_solicitud', SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA),
            )
            ->orderByRaw("CASE WHEN desvinculado_logico = 1 THEN 5 WHEN estado = 'pendiente' THEN 1 WHEN estado = 'en_gestion' THEN 2 WHEN estado = 'asignado_bodega' THEN 3 WHEN estado = 'comprado' THEN 4 ELSE 5 END")
            ->orderBy('created_at')
            ->get();

        $stockPermanente = Schema::hasColumn('solicitudes_compra_alistamiento', 'disponible_bodega_permanente')
            ? SolicitudCompraAlistamiento::query()
                ->with('vehiculo.marca:id_marca,nombre')
                ->where('disponible_bodega_permanente', true)
                ->orderByDesc('desvinculado_at')
                ->get()
                ->map(static function (SolicitudCompraAlistamiento $item): array {
                    $itemsFaltantes = is_array($item->items_faltantes) ? $item->items_faltantes : [];
                    $descripcion = trim((string) ($itemsFaltantes[0]['item'] ?? ''))
                        ?: ($item->categoria_item ?: "Repuesto #{$item->id}");
                    $modeloRef = trim((string) ($item->modelo_referencia ?: trim(implode(' ', array_filter([
                        $item->vehiculo?->marca?->nombre,
                        $item->vehiculo?->modelo,
                    ])))));

                    return [
                        'id' => $item->id,
                        'descripcion' => $descripcion,
                        'categoria_item' => $item->categoria_item ?: 'Repuesto / Herramienta',
                        'modelo_referencia' => $modeloRef,
                        'placa_origen' => $item->id_vehiculo ?? $item->placa_referencia ?? "SOL-{$item->id}",
                        'fecha_liberacion' => $item->desvinculado_at?->format('d/m/Y H:i'),
                    ];
                })
                ->values()
            : collect();

        $sinVehiculo = $solicitudes->filter(static fn (SolicitudCompraAlistamiento $s): bool => $s->vehiculo === null);
        $marcasPorId = $sinVehiculo->isNotEmpty()
            ? DB::table('marca_vehiculos')->pluck('nombre', 'id_marca')
            : collect();
        $coloresPorId = $sinVehiculo->isNotEmpty()
            ? DB::table('color_vehiculos')->pluck('nombre', 'id_color')
            : collect();

        $grupos = [];
        $comprasCreditoPendientes = [];

        foreach ($solicitudes as $s) {
            $vehiculo = $s->vehiculo;
            $validacionOrigen = $s->validacionDocumento ?? $s->alistamiento?->validacionDocumento;
            $placa = $vehiculo?->id_vehiculo
                ?? $s->placa_referencia
                ?? $validacionOrigen?->placa
                ?? "SOL-{$s->id}";

            $datosIngreso = is_array($validacionOrigen?->datos_ingreso)
                ? $validacionOrigen->datos_ingreso
                : [];
            $datosDocumento = is_array($validacionOrigen?->datos_documento)
                ? $validacionOrigen->datos_documento
                : [];
            $datosOficiales = is_array($validacionOrigen?->datos_oficiales)
                ? $validacionOrigen->datos_oficiales
                : [];

            $enDocumentosParticular = $vehiculo === null && (
                $s->validacion_documento_id !== null
                || strtolower((string) ($validacionOrigen?->categoria_ingreso ?? '')) === 'particular'
                || str_contains(strtolower((string) $s->origen), 'particular')
                || str_contains(strtolower((string) $s->origen), 'vendedor')
            );

            if (! isset($grupos[$placa])) {
                $marca = $vehiculo?->marca?->nombre
                    ?? ($marcasPorId[$datosIngreso['id_marca'] ?? null] ?? null)
                    ?? ($datosIngreso['marca_nombre'] ?? null)
                    ?? ($datosDocumento['marca'] ?? null)
                    ?? ($datosOficiales['marca'] ?? null);
                $modelo = $vehiculo?->modelo
                    ?? ($datosIngreso['modelo'] ?? null)
                    ?? ($datosDocumento['modelo'] ?? null)
                    ?? ($datosOficiales['modelo'] ?? null);
                $anio = $vehiculo?->anio
                    ?? ($datosIngreso['anio'] ?? null)
                    ?? ($datosDocumento['anio'] ?? null)
                    ?? ($datosOficiales['anio'] ?? null);
                $color = $vehiculo?->color?->nombre
                    ?? ($coloresPorId[$datosIngreso['id_color'] ?? null] ?? null)
                    ?? ($datosIngreso['color_nombre'] ?? null)
                    ?? ($datosDocumento['color'] ?? null)
                    ?? ($datosOficiales['color'] ?? '');

                $vehiculoMostrar = trim(implode(' ', array_filter([
                    trim((string) ($marca ?? '')),
                    trim((string) ($modelo ?? '')),
                    $anio !== null && trim((string) $anio) !== '' ? "({$anio})" : null,
                ])));
                if ($vehiculoMostrar === '' && ! empty($s->vehiculo_descripcion)) {
                    $vehiculoMostrar = trim((string) $s->vehiculo_descripcion);
                }

                $grupos[$placa] = [
                    'id_vehiculo' => $vehiculo?->id_vehiculo ?? $placa,
                    'placa' => $placa,
                    'placa_mostrar' => $placa,
                    'vehiculo_mostrar' => $vehiculoMostrar !== '' ? $vehiculoMostrar : 'Vehículo en registro documental',
                    'en_documentos_particular' => $enDocumentosParticular,
                    'marca' => $marca ?: ($s->vehiculo_descripcion ? '' : 'Sin marca'),
                    'modelo' => $modelo ?: ($s->vehiculo_descripcion ?: 'Sin modelo'),
                    'anio' => $anio,
                    'color' => (string) ($color ?? ''),
                    'estado_vehiculo' => $vehiculo?->estado?->nombre ?? ($enDocumentosParticular ? 'Ingreso Particular - En Documentos' : 'En proceso'),
                    'total_pendientes' => 0,
                    'total_saldados' => 0,
                    'monto_total_comprado' => 0.0,
                    'primera_fecha_pendiente' => null,
                    'solicitudes' => [],
                ];
            }

            $esDesvinculada = (bool) ($s->desvinculado_logico ?? false);
            $esAsignadaBodega = $s->estado === 'asignado_bodega';
            $esSaldada = $s->estado === 'comprado' || $esAsignadaBodega;
            if ($esDesvinculada) {
                // Liberada al stock permanente de Bodega por venta del vehículo.
            } elseif ($esSaldada) {
                $grupos[$placa]['total_saldados']++;
                if ($s->estado === 'comprado') {
                    $grupos[$placa]['monto_total_comprado'] = round(
                        $grupos[$placa]['monto_total_comprado'] + (float) ($s->monto_final ?? 0),
                        2,
                    );
                }
            } else {
                $grupos[$placa]['total_pendientes']++;
                $ts = $s->created_at?->timestamp;
                if ($ts !== null && ($grupos[$placa]['primera_fecha_pendiente'] === null || $ts < $grupos[$placa]['primera_fecha_pendiente'])) {
                    $grupos[$placa]['primera_fecha_pendiente'] = $ts;
                }
            }

            $itemsFaltantesArr = is_array($s->items_faltantes) ? $s->items_faltantes : [];
            $coincidenciasBodega = [];
            if (! $esDesvinculada && in_array($s->estado, ['pendiente', 'en_gestion'], true) && $stockPermanente->isNotEmpty()) {
                $modeloGrupo = trim(implode(' ', array_filter([
                    $grupos[$placa]['marca'] !== 'Sin marca' ? $grupos[$placa]['marca'] : '',
                    $grupos[$placa]['modelo'] !== 'Sin modelo' ? $grupos[$placa]['modelo'] : '',
                ])));
                $itemNombreSol = trim((string) ($itemsFaltantesArr[0]['item'] ?? ''))
                    ?: (string) ($s->categoria_item ?? '');

                foreach ($stockPermanente as $itemStock) {
                    if ($itemStock['id'] === $s->id) {
                        continue;
                    }
                    if (
                        $this->modelosCoinciden($modeloGrupo, $itemStock['modelo_referencia'])
                        && $this->itemsCoinciden($itemNombreSol, $itemStock['descripcion'])
                    ) {
                        $coincidenciasBodega[] = $itemStock;
                    }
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
                'es_credito' => (bool) ($s->es_credito ?? false),
                'docs_credito_pendientes' => (bool) ($s->docs_credito_pendientes ?? false),
                'docs_credito_regularizado_at' => $s->docs_credito_regularizado_at?->format('d/m/Y H:i'),
                'falta_factura' => empty($s->ruta_factura),
                'falta_comprobante' => empty($s->ruta_comprobante),
                'desvinculado_logico' => $esDesvinculada,
                'disponible_bodega_permanente' => (bool) ($s->disponible_bodega_permanente ?? false),
                'modelo_referencia' => $s->modelo_referencia,
                'vehiculo_reasignado_id' => $s->vehiculo_reasignado_id,
                'coincidencias_bodega' => $coincidenciasBodega,
                'fecha_reporte' => $s->created_at?->format('d/m/Y H:i'),
            ];

            if ((bool) ($s->es_credito ?? false) && (bool) ($s->docs_credito_pendientes ?? false)) {
                $comprasCreditoPendientes[] = [
                    'id' => $s->id,
                    'placa_mostrar' => $placa,
                    'vehiculo_mostrar' => $grupos[$placa]['vehiculo_mostrar'],
                    'en_documentos_particular' => $grupos[$placa]['en_documentos_particular'],
                    'items_faltantes' => is_array($s->items_faltantes) ? $s->items_faltantes : [],
                    'proveedor_nombre' => $s->proveedor?->nombre
                        ?? $s->proveedorAlistamiento?->nombre
                        ?? $s->proveedor_alistamiento_nombre
                        ?? 'Sin proveedor',
                    'monto_final' => $s->monto_final !== null ? (float) $s->monto_final : null,
                    'numero_factura' => $s->numero_factura,
                    'fecha_saldado' => $s->fecha_saldado?->format('d/m/Y H:i') ?? $s->created_at?->format('d/m/Y H:i'),
                    'factura_url' => $s->ruta_factura ? route('compras.archivo.ver', [$s->id, 'factura']) : null,
                    'comprobante_url' => $s->ruta_comprobante ? route('compras.archivo.ver', [$s->id, 'comprobante']) : null,
                    'falta_factura' => empty($s->ruta_factura),
                    'falta_comprobante' => empty($s->ruta_comprobante),
                    'observaciones' => $s->observaciones ?? '',
                ];
            }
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
            'comprasCreditoPendientes' => $comprasCreditoPendientes,
            'totalCreditoPendientes' => count($comprasCreditoPendientes),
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
        $esCredito = $request->boolean('es_credito');

        $validated = $request->validate([
            'es_credito' => ['nullable', 'boolean'],
            'proveedor_id' => ['required_without:proveedor_alistamiento_id', 'nullable', 'integer', 'exists:proveedores,id_proveedor'],
            'proveedor_alistamiento_id' => ['required_without:proveedor_id', 'nullable', 'integer', 'exists:proveedores_alistamiento,id'],
            'monto_final' => [$esCredito ? 'nullable' : 'required', 'numeric', 'min:0.01', 'max:999999.99'],
            'numero_factura' => ['nullable', 'string', 'max:80'],
            'archivo_factura' => [$esCredito ? 'nullable' : 'required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'archivo_comprobante' => [$esCredito ? 'nullable' : 'required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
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
        $rutaFactura = $request->hasFile('archivo_factura')
            ? $request->file('archivo_factura')->store($carpeta, 'local')
            : null;
        $rutaComprobante = $request->hasFile('archivo_comprobante')
            ? $request->file('archivo_comprobante')->store($carpeta, 'local')
            : null;

        if (($request->hasFile('archivo_factura') && ! is_string($rutaFactura))
            || ($request->hasFile('archivo_comprobante') && ! is_string($rutaComprobante))) {
            if (is_string($rutaFactura)) {
                Storage::disk('local')->delete($rutaFactura);
            }
            if (is_string($rutaComprobante)) {
                Storage::disk('local')->delete($rutaComprobante);
            }
            throw new RuntimeException('No se pudieron guardar los archivos privados de la compra.');
        }

        $docsCreditoPendientes = $esCredito && ($rutaFactura === null || $rutaComprobante === null);
        $pendientesRestantes = 1;
        $montoFinal = isset($validated['monto_final']) && $validated['monto_final'] !== ''
            ? round((float) $validated['monto_final'], 2)
            : 0.0;
        $enviadoABodega = false;
        $conceptoNotificacion = '';

        try {
            DB::transaction(function () use (
                $request,
                $solicitud,
                $validated,
                $usuario,
                $esCredito,
                $docsCreditoPendientes,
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
                    'es_credito' => $esCredito,
                    'docs_credito_pendientes' => $docsCreditoPendientes,
                    'docs_credito_regularizado_at' => $esCredito && ! $docsCreditoPendientes ? now() : null,
                    'proveedor_id' => $proveedor->id_proveedor,
                    'monto_final' => $montoFinal > 0 ? $montoFinal : null,
                    'numero_factura' => $numeroFactura,
                    'ruta_factura' => $rutaFactura,
                    'ruta_comprobante' => $rutaComprobante,
                    'saldado_por_user_id' => $usuario->id,
                    'fecha_saldado' => now(),
                    'fecha_comprobante' => $fechaComp,
                    'nombre_pagador' => $nombrePagador,
                    'numero_comprobante' => $numComp,
                    'monto_comprobante' => $montoFinal > 0 ? $montoFinal : null,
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

                if ($rutaComprobante !== null && Schema::hasTable('registro_pagos')) {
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

                        if ($montoFinal > 0) {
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
                        }

                        $tipoMov = Tipo_movimiento::firstOrCreate([
                            'nombre' => $esCredito ? 'Compra a Crédito Registrada' : 'Compra Alistamiento Saldada',
                        ]);
                        $descMov = $esCredito && $docsCreditoPendientes
                            ? sprintf(
                                'Compra registrada a crédito con proveedor %s (%s). Documentos pendientes de carga.%s',
                                $proveedor->nombre,
                                $conceptoCompra,
                                $enviadoABodega ? ' Enviada solicitud de recepción física a Bodega.' : '',
                            )
                            : sprintf(
                                'Compra confirmada de %s para vehículo %s%s · Proveedor: %s · Monto: $%s (sumado a gastos acumulados: $%s).',
                                $conceptoCompra,
                                $vehiculoBloqueado->id_vehiculo,
                                $enviadoABodega ? '; enviada solicitud de recepción física a Bodega' : '',
                                $proveedor->nombre,
                                number_format($montoFinal, 2, '.', ','),
                                number_format((float) $vehiculoBloqueado->fresh()->gastos_acumulados, 2, '.', ','),
                            );
                        Movimientos_vehiculo::create([
                            'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                            'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                            'id_usuario' => $usuario->id,
                            'descripcion' => $descMov,
                            'fecha_movimiento' => now(),
                        ]);
                    }
                }

                if ($conceptoNotificacion === '') {
                    $conceptoNotificacion = CostoVehiculoService::conceptoDesdeSolicitudCompra($solBloqueada);
                }

                // Sincronizar asiento en el Módulo Contable centralizado (idempotente)
                app(ContabilidadService::class)->registrarDesdeModulo([
                    'tipo_movimiento' => ($esCredito && $docsCreditoPendientes) ? 'cxp' : 'egreso',
                    'origen_modulo' => 'Compras',
                    'referencia_tabla' => 'solicitudes_compra_alistamiento',
                    'referencia_id' => $solBloqueada->id,
                    'id_vehiculo' => $solBloqueada->id_vehiculo ?? $placa,
                    'id_proveedor' => $proveedor->id_proveedor,
                    'user_id' => $usuario->id,
                    'numero_factura' => $numeroFactura,
                    'clave_acceso_sri' => $request->input('clave_acceso_sri') ?: null,
                    'fecha_emision_factura' => $request->input('fecha_emision_factura') ?: ($fechaComp ?? now()->format('Y-m-d')),
                    'ruc_emisor' => $request->input('ruc_emisor') ?: ($proveedor->ruc_cedula ?? null),
                    'razon_social_emisor' => $request->input('razon_social_emisor') ?: $proveedor->nombre,
                    'subtotal_0' => $request->filled('subtotal_0') ? (float) $request->input('subtotal_0') : null,
                    'subtotal_iva' => $request->filled('subtotal_iva') ? (float) $request->input('subtotal_iva') : null,
                    'porcentaje_iva' => $request->filled('porcentaje_iva') ? (float) $request->input('porcentaje_iva') : null,
                    'valor_iva' => $request->filled('valor_iva') ? (float) $request->input('valor_iva') : null,
                    'total_factura' => $montoFinal,
                    'retencion_ir_id' => $request->filled('retencion_ir_id') ? (int) $request->input('retencion_ir_id') : null,
                    'retencion_iva_id' => $request->filled('retencion_iva_id') ? (int) $request->input('retencion_iva_id') : null,
                    'numero_comprobante' => $numComp,
                    'fecha_hora_comprobante' => $fechaComp,
                    'nombre_pagador' => $nombrePagador,
                    'beneficiario' => $proveedor->nombre,
                    'ruta_factura' => $rutaFactura,
                    'ruta_comprobante' => $rutaComprobante,
                    'estado' => ($esCredito && $docsCreditoPendientes) ? 'pendiente' : 'pagado',
                    'datos_ocr_json' => $datosOcr,
                ]);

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
            foreach (array_filter([$rutaFactura, $rutaComprobante]) as $rutaBorrar) {
                Storage::disk('local')->delete($rutaBorrar);
            }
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

    public function subirDocsCredito(Request $request, SolicitudCompraAlistamiento $solicitud): RedirectResponse
    {
        $validated = $request->validate([
            'archivo_factura' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'archivo_comprobante' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'numero_factura' => ['nullable', 'string', 'max:80'],
            'monto_final' => ['nullable', 'numeric', 'min:0.01', 'max:999999.99'],
            'fecha_comprobante' => ['nullable', 'date'],
            'nombre_pagador' => ['nullable', 'string', 'max:180'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'banco_comprobante' => ['nullable', 'string', 'max:120'],
            'lectura_manual_forzada' => ['nullable', 'boolean'],
            'datos_ocr_comprobante' => ['nullable', 'string', 'max:8000'],
        ]);

        if (! $request->hasFile('archivo_factura') && ! $request->hasFile('archivo_comprobante')) {
            throw ValidationException::withMessages([
                'archivo_factura' => 'Debes adjuntar al menos la factura o el comprobante de pago.',
            ]);
        }

        $usuario = $request->user();
        $placa = $solicitud->id_vehiculo ?? $solicitud->placa_referencia ?? "SOL-{$solicitud->id}";
        $carpeta = "compras/{$placa}";

        $nuevaFactura = $request->hasFile('archivo_factura')
            ? $request->file('archivo_factura')->store($carpeta, 'local')
            : null;
        $nuevoComprobante = $request->hasFile('archivo_comprobante')
            ? $request->file('archivo_comprobante')->store($carpeta, 'local')
            : null;

        $regularizada = false;

        try {
            DB::transaction(function () use (

                $solicitud,
                $validated,
                $usuario,
                $nuevaFactura,
                $nuevoComprobante,
                &$regularizada,
            ): void {
                $sol = SolicitudCompraAlistamiento::query()
                    ->with('proveedor:id_proveedor,nombre')
                    ->whereKey($solicitud->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $rutaFacturaFinal = $nuevaFactura ?? $sol->ruta_factura;
                $rutaComprobanteFinal = $nuevoComprobante ?? $sol->ruta_comprobante;
                $montoFinal = isset($validated['monto_final']) && $validated['monto_final'] !== ''
                    ? round((float) $validated['monto_final'], 2)
                    : (float) ($sol->monto_final ?? 0);
                $numFactura = isset($validated['numero_factura']) && trim((string) $validated['numero_factura']) !== ''
                    ? trim((string) $validated['numero_factura'])
                    : $sol->numero_factura;

                $pendientes = empty($rutaFacturaFinal) || empty($rutaComprobanteFinal);
                $regularizada = ! $pendientes;

                $sol->update([
                    'ruta_factura' => $rutaFacturaFinal,
                    'ruta_comprobante' => $rutaComprobanteFinal,
                    'numero_factura' => $numFactura,
                    'monto_final' => $montoFinal > 0 ? $montoFinal : $sol->monto_final,
                    'monto_comprobante' => $montoFinal > 0 ? $montoFinal : $sol->monto_comprobante,
                    'fecha_comprobante' => ($validated['fecha_comprobante'] ?? null) ?: $sol->fecha_comprobante,
                    'nombre_pagador' => ($validated['nombre_pagador'] ?? null) ?: $sol->nombre_pagador,
                    'numero_comprobante' => ($validated['numero_comprobante'] ?? null) ?: $sol->numero_comprobante,
                    'banco_comprobante' => ($validated['banco_comprobante'] ?? null) ?: $sol->banco_comprobante,
                    'docs_credito_pendientes' => $pendientes,
                    'docs_credito_regularizado_at' => $regularizada ? ($sol->docs_credito_regularizado_at ?? now()) : null,
                ]);

                if ($sol->id_vehiculo !== null) {
                    $vehiculo = Vehiculo::query()->with('clase:id_clase,nombre')->whereKey($sol->id_vehiculo)->lockForUpdate()->first();
                    if ($vehiculo !== null) {
                        if ($montoFinal > 0) {
                            CostoVehiculoService::registrarDesdeOrigenExterno(
                                $vehiculo,
                                'Compras',
                                $sol->id,
                                [
                                    'user_id' => $usuario->id,
                                    'proveedor_id' => $sol->proveedor_id,
                                    'categoria' => CostoVehiculoService::categoriaDesdeSolicitudCompra($sol),
                                    'concepto' => CostoVehiculoService::conceptoDesdeSolicitudCompra($sol, $vehiculo),
                                    'monto' => $montoFinal,
                                    'fecha_pago' => $sol->fecha_comprobante?->format('Y-m-d') ?? now()->format('Y-m-d'),
                                    'nombre_pagador' => $sol->nombre_pagador,
                                    'numero_comprobante' => $sol->numero_comprobante,
                                    'numero_factura' => $sol->numero_factura,
                                    'banco_comprobante' => $sol->banco_comprobante,
                                    'ruta_comprobante' => $rutaComprobanteFinal,
                                    'ruta_factura' => $rutaFacturaFinal,
                                    'observaciones' => $sol->observaciones,
                                ],
                            );
                        }

                        if ($regularizada) {
                            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Compra a Crédito Regularizada']);
                            Movimientos_vehiculo::create([
                                'id_vehiculo' => $vehiculo->id_vehiculo,
                                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                                'id_usuario' => $usuario->id,
                                'descripcion' => sprintf(
                                    'Compra a crédito #%d (proveedor %s) regularizada con factura y comprobante por %s.',
                                    $sol->id,
                                    $sol->proveedor?->nombre ?? 'N/D',
                                    $usuario->name,
                                ),
                                'fecha_movimiento' => now(),
                            ]);
                        }
                    }
                }

                // Actualizar asiento contable existente de forma idempotente
                app(ContabilidadService::class)->registrarDesdeModulo([
                    'tipo_movimiento' => $regularizada ? 'egreso' : 'cxp',
                    'origen_modulo' => 'Compras',
                    'referencia_tabla' => 'solicitudes_compra_alistamiento',
                    'referencia_id' => $sol->id,
                    'id_vehiculo' => $sol->id_vehiculo ?? $sol->placa_referencia,
                    'id_proveedor' => $sol->proveedor_id,
                    'user_id' => $usuario->id,
                    'numero_factura' => $sol->numero_factura,
                    'fecha_emision_factura' => $sol->fecha_comprobante?->format('Y-m-d') ?? now()->format('Y-m-d'),
                    'total_factura' => $montoFinal > 0 ? $montoFinal : (float) ($sol->monto_final ?? 0),
                    'numero_comprobante' => $sol->numero_comprobante,
                    'fecha_hora_comprobante' => $sol->fecha_comprobante?->format('Y-m-d'),
                    'nombre_pagador' => $sol->nombre_pagador,
                    'beneficiario' => $sol->proveedor?->nombre,
                    'ruta_factura' => $rutaFacturaFinal,
                    'ruta_comprobante' => $rutaComprobanteFinal,
                    'estado' => $regularizada ? 'pagado' : 'parcial',
                ]);
            });
        } catch (Throwable $e) {
            foreach (array_filter([$nuevaFactura, $nuevoComprobante]) as $rutaBorrar) {
                Storage::disk('local')->delete($rutaBorrar);
            }
            throw $e;
        }

        return back()->with(
            'success',
            $regularizada
                ? "Compra a crédito #{$solicitud->id} regularizada completamente con factura y comprobante."
                : "Documento(s) adjuntado(s) a la compra a crédito #{$solicitud->id}. Aún queda pendiente completar el respaldo faltante.",
        );
    }

    public function asignarDesdeBodega(Request $request, SolicitudCompraAlistamiento $solicitud): RedirectResponse
    {
        $validated = $request->validate([
            'item_bodega_id' => ['required', 'integer', 'exists:solicitudes_compra_alistamiento,id'],
        ]);

        $usuario = $request->user();
        $itemBodegaId = (int) $validated['item_bodega_id'];

        if ($itemBodegaId === $solicitud->id) {
            throw ValidationException::withMessages([
                'item_bodega_id' => 'No puedes asignar una solicitud a sí misma.',
            ]);
        }

        $placaDestino = '';
        $placaOrigen = '';
        $descripcionItem = '';

        DB::transaction(function () use ($solicitud, $itemBodegaId, $usuario, &$placaDestino, &$placaOrigen, &$descripcionItem): void {
            $idsOrdenados = [$solicitud->id, $itemBodegaId];
            sort($idsOrdenados);

            $bloqueadas = SolicitudCompraAlistamiento::query()
                ->whereIn('id', $idsOrdenados)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var SolicitudCompraAlistamiento $solNueva */
            $solNueva = $bloqueadas->get($solicitud->id);
            /** @var SolicitudCompraAlistamiento $itemBodega */
            $itemBodega = $bloqueadas->get($itemBodegaId);

            if (! $solNueva || ! $itemBodega) {
                throw ValidationException::withMessages([
                    'item_bodega_id' => 'No se encontraron los registros indicados.',
                ]);
            }

            if ((bool) $solNueva->desvinculado_logico || ! in_array($solNueva->estado, ['pendiente', 'en_gestion'], true)) {
                throw ValidationException::withMessages([
                    'solicitud' => 'Esta solicitud ya no está pendiente de asignación.',
                ]);
            }

            if (! (bool) $itemBodega->disponible_bodega_permanente) {
                throw ValidationException::withMessages([
                    'item_bodega_id' => 'Este repuesto ya no está disponible en el stock permanente de Bodega.',
                ]);
            }

            $ahora = now();
            $placaDestino = $solNueva->id_vehiculo ?? $solNueva->placa_referencia ?? "SOL-{$solNueva->id}";
            $placaOrigen = $itemBodega->id_vehiculo ?? $itemBodega->placa_referencia ?? "SOL-{$itemBodega->id}";
            $itemsStock = is_array($itemBodega->items_faltantes) ? $itemBodega->items_faltantes : [];
            $descripcionItem = trim((string) ($itemsStock[0]['item'] ?? ''))
                ?: ($itemBodega->categoria_item ?: "Repuesto #{$itemBodega->id}");

            $itemBodega->update([
                'disponible_bodega_permanente' => false,
                'vehiculo_reasignado_id' => $solNueva->id_vehiculo ?? $solNueva->placa_referencia,
            ]);

            $notaReasignacion = "Reasignado desde stock permanente de Bodega (ítem #{$itemBodega->id}, origen placa {$placaOrigen}).";
            $observacionesActuales = trim((string) ($solNueva->observaciones ?? ''));

            $solNueva->update([
                'estado' => 'asignado_bodega',
                'pendiente_recepcion_bodega' => true,
                'recibido_bodega' => false,
                'saldado_por_user_id' => $usuario->id,
                'fecha_saldado' => $ahora,
                'observaciones' => $observacionesActuales !== ''
                    ? $observacionesActuales."\n".$notaReasignacion
                    : $notaReasignacion,
            ]);

            if ($solNueva->id_vehiculo !== null && $solNueva->id_vehiculo !== '') {
                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Reasignación de Repuesto desde Bodega']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $solNueva->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => "Repuesto/herramienta «{$descripcionItem}» (origen placa {$placaOrigen}, ítem #{$itemBodega->id}) asignado desde stock permanente de Bodega sin generar nueva compra.",
                    'fecha_movimiento' => $ahora,
                ]);
            }
        });

        NotificacionService::enviarARol(
            ['Bodega', 'Administrador'],
            [
                'categoria' => 'bodega_recepcion',
                'prioridad' => 'alta',
                'titulo' => "Repuesto reasignado desde stock permanente ({$placaDestino})",
                'mensaje' => "Compras reasignó «{$descripcionItem}» (origen {$placaOrigen}) hacia {$placaDestino} sin generar una nueva compra. Confirma su recepción/despacho en Bodega.",
                'url_accion' => '/bodega',
                'referencia_placa' => $placaDestino,
                'actor_nombre' => $usuario->name,
            ],
            $usuario->id,
        );

        return back()->with(
            'success',
            "Repuesto «{$descripcionItem}» asignado desde el stock permanente de Bodega (origen {$placaOrigen}) a {$placaDestino} sin generar compra.",
        );
    }

    private static function normalizarTextoBusqueda(string $texto): string
    {
        $limpio = Str::upper(Str::ascii(trim($texto)));

        return trim((string) preg_replace('/[^A-Z0-9]+/', ' ', $limpio));
    }

    private function modelosCoinciden(string $modeloA, string $modeloB): bool
    {
        $a = self::normalizarTextoBusqueda($modeloA);
        $b = self::normalizarTextoBusqueda($modeloB);
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b || str_contains($a, $b) || str_contains($b, $a)) {
            return true;
        }

        $tokensA = array_values(array_unique(array_filter(explode(' ', $a), static fn (string $t): bool => strlen($t) >= 3)));
        $tokensB = array_values(array_unique(array_filter(explode(' ', $b), static fn (string $t): bool => strlen($t) >= 3)));
        if ($tokensA === [] || $tokensB === []) {
            return false;
        }

        $comunes = array_intersect($tokensA, $tokensB);
        $minimo = min(count($tokensA), count($tokensB));

        return $minimo >= 2 ? count($comunes) >= 2 : count($comunes) >= 1;
    }

    private function itemsCoinciden(string $itemA, string $itemB): bool
    {
        $a = self::normalizarTextoBusqueda($itemA);
        $b = self::normalizarTextoBusqueda($itemB);
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b || str_contains($a, $b) || str_contains($b, $a)) {
            return true;
        }

        $tokensA = array_values(array_unique(array_filter(explode(' ', $a), static fn (string $t): bool => strlen($t) >= 3)));
        $tokensB = array_values(array_unique(array_filter(explode(' ', $b), static fn (string $t): bool => strlen($t) >= 3)));
        if ($tokensA === [] || $tokensB === []) {
            return false;
        }

        return count(array_intersect($tokensA, $tokensB)) >= 1;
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

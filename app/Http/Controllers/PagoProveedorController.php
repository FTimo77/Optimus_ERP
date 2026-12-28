<?php

namespace App\Http\Controllers;

use App\Models\AsientoContable;
use App\Models\LotePagoProveedor;
use App\Models\LoteProveedor;
use App\Models\Movimientos_vehiculo;
use App\Models\OrdenPagoProveedor;
use App\Models\Proveedor;
use App\Models\Tipo_movimiento;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use App\Services\ContabilidadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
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

class PagoProveedorController extends Controller
{
    /**
     * @var list<string>
     */
    private const ROLES_AUTORIZADOS = [
        'Administrador',
        'Administracion',
        'Administración',
        'Administrativo',
        'Contabilidad',
    ];

    public function index(Request $request): Response|JsonResponse
    {
        $this->asegurarAcceso($request->user());

        $estado = trim((string) $request->query('estado', ''));
        $proveedorId = $request->query('proveedor_id');
        $buscar = trim((string) $request->query('buscar', ''));

        $ordenes = OrdenPagoProveedor::query()
            ->with([
                'proveedor:id_proveedor,nombre,tipo,ruc_cedula',
                'notaria:id,nombre,numero_notaria,ciudad',
                'proveedorOrigen:id_proveedor,nombre',
                'expediente:id,placa,categoria_ingreso',
                'asientoContable:id,numero_factura,fecha_emision_factura,subtotal_0,subtotal_iva,valor_iva,valor_retencion_ir,valor_retencion_iva,total_factura,total_neto_a_pagar',
                'creadoPor:id,name',
                'pagadoPor:id,name',
            ])
            ->when(
                in_array($estado, OrdenPagoProveedor::ESTADOS, true),
                static fn ($q) => $q->where('estado', $estado),
            )
            ->when(
                $proveedorId !== null && $proveedorId !== '' && is_numeric($proveedorId),
                static fn ($q) => $q->where(static function ($sub) use ($proveedorId): void {
                    $sub->where('proveedor_id', (int) $proveedorId)
                        ->orWhere('proveedor_origen_id', (int) $proveedorId);
                }),
            )
            ->when($buscar !== '', static function ($q) use ($buscar): void {
                $termino = "%{$buscar}%";
                $q->where(static function ($sub) use ($termino): void {
                    $sub->where('numero_orden', 'like', $termino)
                        ->orWhere('vehiculo_id', 'like', $termino)
                        ->orWhere('concepto', 'like', $termino)
                        ->orWhere('tipo_contrato', 'like', $termino)
                        ->orWhereHas('expediente', static fn ($eq) => $eq->where('placa', 'like', $termino))
                        ->orWhereHas('asientoContable', static fn ($aq) => $aq->where('numero_factura', 'like', $termino));
                });
            })
            ->orderByRaw("CASE estado WHEN 'pendiente' THEN 1 WHEN 'pagado' THEN 2 WHEN 'anulado' THEN 3 ELSE 4 END")
            ->orderByDesc('fecha_emision')
            ->orderByDesc('id')
            ->get()
            ->map(static function (OrdenPagoProveedor $orden): array {
                $categoriaPago = $orden->categoria_pago
                    ?: ($orden->notaria_id !== null ? OrdenPagoProveedor::CATEGORIA_NOTARIA : OrdenPagoProveedor::CATEGORIA_PROVEEDOR);
                $esImpuestoSri = $categoriaPago === OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI;

                $subtotal = $orden->subtotal !== null
                    ? round((float) $orden->subtotal, 2)
                    : ($esImpuestoSri ? 0.0 : round((float) $orden->monto, 2));
                $iva = round((float) ($orden->iva ?? 0), 2);
                $retencion = round((float) ($orden->retencion ?? 0), 2);

                return [
                    'id' => $orden->id,
                    'numero_orden' => $orden->numero_orden,
                    'vehiculo_id' => $orden->vehiculo_id,
                    'placa' => $orden->vehiculo_id ?? $orden->expediente?->placa,
                    'expediente_id' => $orden->expediente_id,
                    'asiento_contable_id' => $orden->asiento_contable_id,
                    'numero_factura' => $orden->asientoContable?->numero_factura,
                    'proveedor_id' => $orden->proveedor_id,
                    'notaria_id' => $orden->notaria_id,
                    'notaria_nombre' => $orden->notaria?->nombre,
                    'proveedor_nombre' => $esImpuestoSri
                        ? 'SRI / Impuestos Mensuales'
                        : ($orden->notaria?->nombre ?? $orden->proveedor?->nombre ?? 'Proveedor'),
                    'proveedor_tipo' => $esImpuestoSri
                        ? 'Impuestos SRI'
                        : ($orden->notaria !== null ? 'Notaria' : $orden->proveedor?->tipo),
                    'proveedor_origen_id' => $orden->proveedor_origen_id,
                    'proveedor_origen_nombre' => $orden->proveedorOrigen?->nombre,
                    'tipo_contrato' => $orden->tipo_contrato,
                    'concepto' => $orden->concepto,
                    'categoria_pago' => $categoriaPago,
                    'subtotal' => $subtotal,
                    'iva' => $iva,
                    'retencion' => $retencion,
                    'monto' => (float) $orden->monto,
                    'estado' => $orden->estado,
                    'fecha_emision' => $orden->fecha_emision?->format('d/m/Y H:i'),
                    'fecha_pago' => $orden->fecha_pago?->format('d/m/Y H:i'),
                    'tiene_comprobante' => is_string($orden->ruta_comprobante_pago) && $orden->ruta_comprobante_pago !== '',
                    'comprobante_url' => (is_string($orden->ruta_comprobante_pago) && $orden->ruta_comprobante_pago !== '')
                        ? route('pagos-proveedores.comprobante.ver', $orden->id)
                        : null,
                    'observaciones' => $orden->observaciones ?? '',
                    'creado_por_nombre' => $orden->creadoPor?->name,
                    'pagado_por_nombre' => $orden->pagadoPor?->name,
                    'created_at' => $orden->created_at?->toIso8601String(),
                ];
            })
            ->values();

        [$lotes, $alertasLotes] = $this->cargarLotesParaListado();
        [$deudasParticularesPendientes, $totalDeudasParticulares, $montoTotalDeudasParticulares] = $this->cargarDeudasParticularesPendientes();

        $ordenesNoAnuladas = $ordenes->where('estado', '!=', OrdenPagoProveedor::ESTADO_ANULADO);
        $ordenesOperativas = $ordenesNoAnuladas->where('categoria_pago', '!=', OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI);
        $ordenesImpuestosSri = $ordenes->where('categoria_pago', OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI);
        $ordenesImpuestosSriPendientes = $ordenesImpuestosSri->where('estado', OrdenPagoProveedor::ESTADO_PENDIENTE);

        $payload = [
            'ordenes' => $ordenes,
            'lotes' => $lotes,
            'alertasLotes' => $alertasLotes,
            'deudas_particulares_pendientes' => $deudasParticularesPendientes,
            'total_deudas_particulares' => $totalDeudasParticulares,
            'monto_total_deudas_particulares' => $montoTotalDeudasParticulares,
            'filtros' => [
                'estado' => $estado,
                'proveedor_id' => $proveedorId !== null && $proveedorId !== '' ? (int) $proveedorId : null,
                'buscar' => $buscar,
            ],
            'estados' => OrdenPagoProveedor::ESTADOS,
            'proveedores' => Proveedor::query()
                ->orderBy('nombre')
                ->get(['id_proveedor', 'nombre', 'tipo']),
            'resumen' => [
                'total' => $ordenesOperativas->count(),
                'pendientes' => $ordenes->where('categoria_pago', '!=', OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI)->where('estado', OrdenPagoProveedor::ESTADO_PENDIENTE)->count(),
                'pagados' => $ordenes->where('categoria_pago', '!=', OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI)->where('estado', OrdenPagoProveedor::ESTADO_PAGADO)->count(),
                'anulados' => $ordenes->where('estado', OrdenPagoProveedor::ESTADO_ANULADO)->count(),
                'monto_pendiente' => round((float) $ordenes->where('categoria_pago', '!=', OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI)->where('estado', OrdenPagoProveedor::ESTADO_PENDIENTE)->sum('monto'), 2),
                'monto_pagado' => round((float) $ordenes->where('categoria_pago', '!=', OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI)->where('estado', OrdenPagoProveedor::ESTADO_PAGADO)->sum('monto'), 2),
                'total_subtotal' => round((float) $ordenesOperativas->sum('subtotal'), 2),
                'total_iva' => round((float) $ordenesOperativas->sum('iva'), 2),
                'total_retenciones' => round((float) $ordenesOperativas->sum('retencion'), 2),
                'total_general_pagar' => round((float) $ordenesOperativas->where('estado', OrdenPagoProveedor::ESTADO_PENDIENTE)->sum('monto'), 2),
                'impuestos_sri_total' => $ordenesImpuestosSri->count(),
                'impuestos_sri_pendientes' => $ordenesImpuestosSriPendientes->count(),
                'impuestos_sri_iva_pendiente' => round((float) $ordenesImpuestosSriPendientes->sum('iva'), 2),
                'impuestos_sri_retencion_pendiente' => round((float) $ordenesImpuestosSriPendientes->sum('retencion'), 2),
                'impuestos_sri_monto_pendiente' => round((float) $ordenesImpuestosSriPendientes->sum('monto'), 2),
            ],
            'success' => session('success'),
            'warning' => session('warning'),
        ];

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($payload);
        }

        return Inertia::render('PagosProveedores/Index', $payload);
    }

    /**
     * Consulta expedientes de ingreso Particular con forma de pago crédito o cuotas y saldo pendiente > 0.
     *
     * @return array{0: Collection<int, array<string, mixed>>, 1: int, 2: float}
     */
    private function cargarDeudasParticularesPendientes(): array
    {
        if (! Schema::hasTable('validacion_documentos')) {
            return [collect(), 0, 0.0];
        }

        $hoy = now()->startOfDay();
        $expedientes = ValidacionDocumento::query()
            ->whereNotIn('estado_revision', ['borrador', 'rechazada'])
            ->where(static function ($q): void {
                $q->whereNull('categoria_ingreso')
                    ->orWhereRaw('LOWER(TRIM(categoria_ingreso)) = ?', ['particular']);
            })
            ->whereIn('forma_pago', ['cuotas', 'credito'])
            ->with([
                'pagos:id_pago,validacion_documento_id,monto,fecha_pago',
                'credito.cuotas',
            ])
            ->orderByDesc('updated_at')
            ->get();

        $lista = collect();

        foreach ($expedientes as $exp) {
            $datosIngreso = is_array($exp->datos_ingreso) ? $exp->datos_ingreso : [];
            $datosDocumento = is_array($exp->datos_documento) ? $exp->datos_documento : [];
            $datosOficiales = is_array($exp->datos_oficiales) ? $exp->datos_oficiales : [];

            $credito = $exp->credito;
            $formaPago = (string) $exp->forma_pago;

            if ($formaPago === 'credito' && $credito !== null) {
                $estadoCredito = strtolower(trim((string) ($credito->estado ?? '')));
                if (in_array($estadoCredito, ['pagado', 'cancelado', 'saldado'], true)) {
                    continue;
                }
            }

            $costoIngreso = round((float) ($datosIngreso['costo_adquisicion'] ?? 0), 2);
            $totalAcordado = ($formaPago === 'credito' && $credito !== null && (float) $credito->monto_total > 0)
                ? round((float) $credito->monto_total, 2)
                : $costoIngreso;

            if ($totalAcordado <= 0) {
                continue;
            }

            $pagadoPagos = round((float) $exp->pagos->sum('monto'), 2);
            $totalPagado = $pagadoPagos;

            if ($formaPago === 'credito' && $credito !== null && $credito->cuotas->isNotEmpty()) {
                $pagadoCuotas = round(
                    (float) $credito->cuotas->sum('monto_pagado') + (float) ($credito->monto_inicial ?? 0),
                    2,
                );
                $totalPagado = max($pagadoPagos, $pagadoCuotas);
            }

            $saldoCalculado = max(0.0, round($totalAcordado - $totalPagado, 2));
            if (
                $formaPago === 'credito'
                && $credito !== null
                && $credito->cuotas->isNotEmpty()
                && $credito->saldo_pendiente !== null
            ) {
                $saldoPendiente = min(round(max(0.0, (float) $credito->saldo_pendiente), 2), $saldoCalculado);
            } else {
                $saldoPendiente = $saldoCalculado;
            }

            if ($saldoPendiente <= 0.009) {
                continue;
            }

            $proximaFecha = null;
            if ($credito !== null) {
                if ($credito->cuotas->isNotEmpty()) {
                    $cuotaPendiente = $credito->cuotas
                        ->filter(static fn ($c): bool => ! in_array((string) $c->estado, ['pagada', 'cancelada'], true))
                        ->sortBy('fecha_vencimiento')
                        ->first();
                    $proximaFecha = $cuotaPendiente?->fecha_vencimiento;
                }
                if ($proximaFecha === null) {
                    $proximaFecha = $credito->fecha_vencimiento ?? $credito->fecha_vencimiento_final;
                }
            }

            $estaVencido = $proximaFecha !== null && Carbon::parse($proximaFecha)->startOfDay()->lt($hoy);

            $marcaTexto = trim((string) ($datosDocumento['marca'] ?? $datosOficiales['marca'] ?? ''));
            $modeloTexto = trim((string) ($datosDocumento['modelo'] ?? $datosIngreso['modelo'] ?? $datosOficiales['modelo'] ?? ''));
            $modeloCompleto = trim($marcaTexto !== '' && $modeloTexto !== '' ? "{$marcaTexto} {$modeloTexto}" : ($modeloTexto !== '' ? $modeloTexto : ($marcaTexto !== '' ? $marcaTexto : '—')));

            $beneficiario = trim((string) (
                $datosIngreso['vendedor_nombre']
                ?? $datosDocumento['propietario']
                ?? $datosOficiales['propietario']
                ?? 'Propietario particular'
            ));

            $lista->push([
                'expediente_id' => $exp->id,
                'vehiculo_id' => $exp->placa,
                'placa' => $exp->placa,
                'modelo' => $modeloCompleto,
                'beneficiario' => $beneficiario !== '' ? $beneficiario : 'Propietario particular',
                'forma_pago' => $formaPago,
                'total_acordado' => $totalAcordado,
                'total_pagado' => min($totalPagado, $totalAcordado),
                'saldo_pendiente' => $saldoPendiente,
                'proxima_fecha_vencimiento' => $proximaFecha ? Carbon::parse($proximaFecha)->format('d/m/Y') : null,
                'proxima_fecha_vencimiento_iso' => $proximaFecha ? Carbon::parse($proximaFecha)->format('Y-m-d') : null,
                'esta_vencido' => $estaVencido,
                'expediente_url' => route('validacion-documentos.show', $exp->id),
            ]);
        }

        $ordenadas = $lista
            ->sortBy([
                ['esta_vencido', 'desc'],
                ['saldo_pendiente', 'desc'],
            ])
            ->values();

        return [
            $ordenadas,
            $ordenadas->count(),
            round((float) $ordenadas->sum('saldo_pendiente'), 2),
        ];
    }

    public function marcarPagado(Request $request, OrdenPagoProveedor $orden): RedirectResponse
    {
        $this->asegurarAcceso($request->user());

        $validated = $request->validate([
            'comprobante_pago' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'archivo_factura' => ['nullable', 'file', 'extensions:pdf,jpg,jpeg,png,webp', 'max:10240'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ]);

        $rutaNueva = null;
        $rutaFacturaNueva = null;
        $rutaAnterior = null;
        $archivo = $request->file('comprobante_pago');

        if ($archivo !== null) {
            $rutaNueva = $archivo->store("pagos-proveedores/{$orden->id}/comprobantes", 'local');
            if (! is_string($rutaNueva)) {
                throw new RuntimeException('No se pudo almacenar el comprobante de pago en almacenamiento privado.');
            }
        }

        if ($request->hasFile('archivo_factura')) {
            $rutaFacturaNueva = $request->file('archivo_factura')->store("pagos-proveedores/{$orden->id}/facturas", 'local');
            if (! is_string($rutaFacturaNueva)) {
                if ($rutaNueva !== null) {
                    Storage::disk('local')->delete($rutaNueva);
                }
                throw new RuntimeException('No se pudo almacenar la factura en almacenamiento privado.');
            }
        }

        $usuario = $request->user();

        try {
            DB::transaction(function () use ($request, $orden, $validated, $rutaNueva, $rutaFacturaNueva, &$rutaAnterior, $usuario): void {
                $bloqueada = OrdenPagoProveedor::query()
                    ->whereKey($orden->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($bloqueada->estado !== OrdenPagoProveedor::ESTADO_PENDIENTE) {
                    throw ValidationException::withMessages([
                        'orden' => 'Solo se pueden marcar como pagadas las órdenes en estado pendiente.',
                    ]);
                }

                $rutaAnterior = $bloqueada->ruta_comprobante_pago;
                $obsActual = trim((string) ($bloqueada->observaciones ?? ''));
                $obsNueva = trim((string) ($validated['observaciones'] ?? ''));
                $ahora = now();

                $bloqueada->update([
                    'estado' => OrdenPagoProveedor::ESTADO_PAGADO,
                    'fecha_pago' => $ahora,
                    'pagado_por' => $usuario->id,
                    'ruta_comprobante_pago' => $rutaNueva ?? $bloqueada->ruta_comprobante_pago,
                    'observaciones' => $obsNueva !== ''
                        ? ($obsActual !== '' ? $obsActual."\n".$obsNueva : $obsNueva)
                        : ($obsActual !== '' ? $obsActual : null),
                ]);

                // Sincronizar asiento contable de la orden de pago como pagado (idempotente)
                app(ContabilidadService::class)->registrarDesdeModulo([
                    'tipo_movimiento' => 'egreso',
                    'origen_modulo' => 'Pago a Proveedores',
                    'referencia_tabla' => 'ordenes_pago_proveedores',
                    'referencia_id' => $bloqueada->id,
                    'id_vehiculo' => $bloqueada->vehiculo_id,
                    'id_proveedor' => $bloqueada->proveedor_id,
                    'user_id' => $usuario->id,
                    'numero_factura' => $request->input('numero_factura') ?: null,
                    'clave_acceso_sri' => $request->input('clave_acceso_sri') ?: null,
                    'fecha_emision_factura' => $request->input('fecha_emision_factura') ?: $ahora->toDateString(),
                    'ruc_emisor' => $request->input('ruc_emisor') ?: null,
                    'razon_social_emisor' => $request->input('razon_social_emisor') ?: null,
                    'subtotal_0' => $request->filled('subtotal_0') ? (float) $request->input('subtotal_0') : null,
                    'subtotal_iva' => $request->filled('subtotal_iva') ? (float) $request->input('subtotal_iva') : null,
                    'porcentaje_iva' => $request->filled('porcentaje_iva') ? (float) $request->input('porcentaje_iva') : null,
                    'valor_iva' => $request->filled('valor_iva') ? (float) $request->input('valor_iva') : null,
                    'total_factura' => (float) $bloqueada->monto,
                    'retencion_ir_id' => $request->filled('retencion_ir_id') ? (int) $request->input('retencion_ir_id') : null,
                    'retencion_iva_id' => $request->filled('retencion_iva_id') ? (int) $request->input('retencion_iva_id') : null,
                    'numero_comprobante' => $request->input('numero_comprobante') ?: null,
                    'fecha_hora_comprobante' => $request->input('fecha_comprobante') ?: $ahora->toDateTimeString(),
                    'nombre_pagador' => $request->input('nombre_pagador') ?: null,
                    'beneficiario' => $request->input('beneficiario') ?: null,
                    'ruta_factura' => $rutaFacturaNueva,
                    'ruta_comprobante' => $rutaNueva ?? $bloqueada->ruta_comprobante_pago,
                    'estado' => 'pagado',
                    'datos_ocr_json' => $this->parsearDatosOcr($request->input('datos_ocr_comprobante')),
                ]);

                if (
                    is_string($bloqueada->vehiculo_id)
                    && $bloqueada->vehiculo_id !== ''
                    && Vehiculo::query()->whereKey($bloqueada->vehiculo_id)->exists()
                ) {
                    $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Pago a Proveedor']);
                    Movimientos_vehiculo::create([
                        'id_vehiculo' => $bloqueada->vehiculo_id,
                        'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                        'id_usuario' => $usuario->id,
                        'descripcion' => sprintf(
                            'Orden de pago %s (%s) por $%s marcada como pagada por %s.',
                            $bloqueada->numero_orden,
                            $bloqueada->concepto,
                            number_format((float) $bloqueada->monto, 2),
                            $usuario->name,
                        ),
                        'fecha_movimiento' => $ahora,
                    ]);
                }
            });

            if (
                $rutaNueva !== null
                && is_string($rutaAnterior)
                && $rutaAnterior !== ''
                && $rutaAnterior !== $rutaNueva
                && Storage::disk('local')->exists($rutaAnterior)
            ) {
                Storage::disk('local')->delete($rutaAnterior);
            }
        } catch (Throwable $exception) {
            if ($rutaNueva !== null) {
                Storage::disk('local')->delete($rutaNueva);
            }
            if ($rutaFacturaNueva !== null) {
                Storage::disk('local')->delete($rutaFacturaNueva);
            }
            throw $exception;
        }

        return back()->with('success', "Orden {$orden->numero_orden} marcada como pagada correctamente.");
    }

    public function anular(Request $request, OrdenPagoProveedor $orden): RedirectResponse
    {
        $this->asegurarAcceso($request->user());

        $validated = $request->validate([
            'motivo' => ['required', 'string', 'max:1000'],
        ], [
            'motivo.required' => 'Debes indicar el motivo de anulación de la orden.',
        ]);

        $usuario = $request->user();
        $motivo = trim($validated['motivo']);

        DB::transaction(static function () use ($orden, $motivo, $usuario): void {
            $bloqueada = OrdenPagoProveedor::query()
                ->whereKey($orden->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($bloqueada->estado === OrdenPagoProveedor::ESTADO_ANULADO) {
                throw ValidationException::withMessages([
                    'orden' => 'Esta orden ya se encuentra anulada.',
                ]);
            }

            if ($bloqueada->estado === OrdenPagoProveedor::ESTADO_PAGADO) {
                throw ValidationException::withMessages([
                    'orden' => 'No se puede anular una orden que ya fue pagada.',
                ]);
            }

            $obsActual = trim((string) ($bloqueada->observaciones ?? ''));
            $nota = sprintf('Anulada por %s (%s): %s', $usuario->name, now()->format('d/m/Y H:i'), $motivo);

            $bloqueada->update([
                'estado' => OrdenPagoProveedor::ESTADO_ANULADO,
                'observaciones' => $obsActual !== '' ? $obsActual."\n".$nota : $nota,
            ]);

            // Actualizar asiento contable a estado anulado (idempotente)
            app(ContabilidadService::class)->registrarDesdeModulo([
                'tipo_movimiento' => 'cxp',
                'origen_modulo' => 'Pago a Proveedores',
                'referencia_tabla' => 'ordenes_pago_proveedores',
                'referencia_id' => $bloqueada->id,
                'id_vehiculo' => $bloqueada->vehiculo_id,
                'id_proveedor' => $bloqueada->proveedor_id,
                'user_id' => $usuario->id,
                'fecha_emision_factura' => $bloqueada->fecha_emision?->toDateString() ?? now()->toDateString(),
                'total_factura' => (float) $bloqueada->monto,
                'estado' => 'anulado',
            ]);

            if (
                is_string($bloqueada->vehiculo_id)
                && $bloqueada->vehiculo_id !== ''
                && Vehiculo::query()->whereKey($bloqueada->vehiculo_id)->exists()
            ) {
                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Anulación Orden de Pago a Proveedor']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $bloqueada->vehiculo_id,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => "Orden de pago {$bloqueada->numero_orden} ({$bloqueada->concepto}) anulada: {$motivo}",
                    'fecha_movimiento' => now(),
                ]);
            }
        });

        return back()->with('success', "Orden {$orden->numero_orden} anulada correctamente.");
    }

    public function descargarComprobante(Request $request, OrdenPagoProveedor $orden): StreamedResponse
    {
        $this->asegurarAcceso($request->user());

        $ruta = $orden->ruta_comprobante_pago;
        abort_unless(
            is_string($ruta) && $ruta !== '' && Storage::disk('local')->exists($ruta),
            404,
        );

        if ($request->boolean('download')) {
            $ext = pathinfo($ruta, PATHINFO_EXTENSION) ?: 'pdf';

            return Storage::disk('local')->download(
                $ruta,
                "comprobante-{$orden->numero_orden}.{$ext}",
                ['X-Content-Type-Options' => 'nosniff'],
            );
        }

        return Storage::disk('local')->response($ruta, null, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function showLote(Request $request, LoteProveedor $lote): Response|JsonResponse
    {
        $this->asegurarAcceso($request->user());

        $lote->load([
            'proveedor:id_proveedor,nombre,ruc_cedula,telefono',
            'vehiculos.marca:id_marca,nombre',
            'vehiculos.estado:id_estado,nombre',
            'expedientes' => static fn ($q) => $q->where('estado_revision', '!=', 'rechazada'),
            'pagos' => static fn ($q) => $q->with(['usuario:id,name', 'vehiculo:id_vehiculo,modelo'])->orderBy('numero_cuota')->orderBy('id'),
        ]);

        $hoy = Carbon::today();
        $limiteProximo = $hoy->copy()->addDays(5);

        $pagosPorVehiculo = $lote->pagos
            ->where('estado', LotePagoProveedor::ESTADO_PAGADO)
            ->whereNotNull('id_vehiculo')
            ->groupBy('id_vehiculo')
            ->map(static fn ($g): float => round((float) $g->sum('monto'), 2));

        $expedientePorPlaca = $lote->expedientes
            ->keyBy(static fn ($e): string => (string) $e->placa);

        $placasLote = $lote->vehiculos->pluck('id_vehiculo')
            ->merge($lote->expedientes->pluck('placa'))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $expedienteIdsLote = $lote->expedientes->pluck('id')->filter()->values()->all();

        [$asientosPorExp, $asientosPorPlaca] = $this->cargarAsientosFacturasParaLote($placasLote, $expedienteIdsLote);

        $placasEnVehiculos = [];
        $vehiculosLote = [];
        $totalSubtotalLote = 0.0;
        $totalIvaLote = 0.0;
        $totalRetencionLote = 0.0;
        $totalFacturaLote = 0.0;
        $totalNetoLote = 0.0;

        foreach ($lote->vehiculos as $veh) {
            $placasEnVehiculos[$veh->id_vehiculo] = true;
            $costo = round((float) ($veh->costo_adquisicion ?? 0), 2);
            $pagadoIndiv = (float) ($pagosPorVehiculo[$veh->id_vehiculo] ?? 0);
            $estadoPago = $veh->estado_pago_proveedor ?: LoteProveedor::ESTADO_PENDIENTE;
            if ($lote->estado === LoteProveedor::ESTADO_PAGADO) {
                $estadoPago = LoteProveedor::ESTADO_PAGADO;
            }
            $saldoVeh = $estadoPago === LoteProveedor::ESTADO_PAGADO
                ? 0.0
                : max(0.0, round($costo - $pagadoIndiv, 2));

            $expAsociado = $expedientePorPlaca->get($veh->id_vehiculo);
            $asiento = ($expAsociado !== null ? ($asientosPorExp[$expAsociado->id] ?? null) : null)
                ?? ($asientosPorPlaca[$veh->id_vehiculo] ?? null);
            $desglose = $this->construirDesgloseFiscalVehiculo($asiento, $costo);

            $totalSubtotalLote += $desglose['subtotal'];
            $totalIvaLote += $desglose['iva'];
            $totalRetencionLote += $desglose['retencion'];
            $totalFacturaLote += $desglose['total_factura'];
            $totalNetoLote += $desglose['total_neto'];

            $vehiculosLote[] = [
                'id_vehiculo' => $veh->id_vehiculo,
                'placa' => $veh->id_vehiculo,
                'marca' => $veh->marca?->nombre ?? 'Sin marca',
                'modelo' => $veh->modelo ?? 'Sin modelo',
                'anio' => $veh->anio,
                'categoria_ingreso' => $veh->metodo_ingreso ?: 'empresa',
                'estado_vehiculo' => $veh->estado?->nombre ?? 'En proceso',
                'costo_adquisicion' => $costo,
                'subtotal' => $desglose['subtotal'],
                'iva' => $desglose['iva'],
                'retencion' => $desglose['retencion'],
                'total_factura' => $desglose['total_factura'],
                'total_neto' => $desglose['total_neto'],
                'numero_factura' => $desglose['numero_factura'],
                'tiene_factura_asiento' => $desglose['tiene_factura_asiento'],
                'monto_pagado' => $estadoPago === LoteProveedor::ESTADO_PAGADO ? $costo : $pagadoIndiv,
                'saldo_pendiente' => $saldoVeh,
                'estado_pago_proveedor' => $estadoPago,
                'en_inventario' => true,
            ];
        }

        foreach ($lote->expedientes as $exp) {
            if (isset($placasEnVehiculos[$exp->placa])) {
                continue;
            }
            $datos = is_array($exp->datos_ingreso) ? $exp->datos_ingreso : [];
            $costo = round((float) ($datos['costo_adquisicion'] ?? 0), 2);
            $asiento = ($asientosPorExp[$exp->id] ?? null)
                ?? ($asientosPorPlaca[$exp->placa] ?? null);
            $desglose = $this->construirDesgloseFiscalVehiculo($asiento, $costo);

            $totalSubtotalLote += $desglose['subtotal'];
            $totalIvaLote += $desglose['iva'];
            $totalRetencionLote += $desglose['retencion'];
            $totalFacturaLote += $desglose['total_factura'];
            $totalNetoLote += $desglose['total_neto'];

            $vehiculosLote[] = [
                'id_vehiculo' => null,
                'placa' => $exp->placa,
                'marca' => (string) ($datos['marca_nombre'] ?? ($exp->datos_documento['marca'] ?? 'Sin marca')),
                'modelo' => (string) ($datos['modelo'] ?? ($exp->datos_documento['modelo'] ?? 'Sin modelo')),
                'anio' => $datos['anio'] ?? ($exp->datos_documento['anio'] ?? null),
                'categoria_ingreso' => $exp->categoria_ingreso ?: 'empresa',
                'estado_vehiculo' => 'En Validación Documental',
                'costo_adquisicion' => $costo,
                'subtotal' => $desglose['subtotal'],
                'iva' => $desglose['iva'],
                'retencion' => $desglose['retencion'],
                'total_factura' => $desglose['total_factura'],
                'total_neto' => $desglose['total_neto'],
                'numero_factura' => $desglose['numero_factura'],
                'tiene_factura_asiento' => $desglose['tiene_factura_asiento'],
                'monto_pagado' => 0.0,
                'saldo_pendiente' => $costo,
                'estado_pago_proveedor' => LoteProveedor::ESTADO_PENDIENTE,
                'en_inventario' => false,
            ];
        }

        $cuotasVencidas = 0;
        $cuotasProximas = 0;
        $cuotasPendientes = 0;

        $pagosFormateados = $lote->pagos->map(static function (LotePagoProveedor $p) use ($lote, $hoy, $limiteProximo, &$cuotasVencidas, &$cuotasProximas, &$cuotasPendientes): array {
            $esVencido = $p->estado !== LotePagoProveedor::ESTADO_PAGADO
                && $p->fecha_vencimiento !== null
                && $p->fecha_vencimiento->lt($hoy);
            $esProximo = ! $esVencido
                && $p->estado !== LotePagoProveedor::ESTADO_PAGADO
                && $p->fecha_vencimiento !== null
                && $p->fecha_vencimiento->lte($limiteProximo);

            if ($p->estado !== LotePagoProveedor::ESTADO_PAGADO) {
                $cuotasPendientes++;
                if ($esVencido) {
                    $cuotasVencidas++;
                } elseif ($esProximo) {
                    $cuotasProximas++;
                }
            }

            $estadoVisual = $p->estado === LotePagoProveedor::ESTADO_PAGADO
                ? 'pagado'
                : ($esVencido ? 'vencido' : ($esProximo ? 'proximo' : 'pendiente'));

            return [
                'id' => $p->id,
                'id_vehiculo' => $p->id_vehiculo,
                'modalidad' => $p->modalidad,
                'numero_cuota' => $p->numero_cuota,
                'monto' => round((float) $p->monto, 2),
                'fecha_vencimiento' => $p->fecha_vencimiento?->format('Y-m-d'),
                'fecha_vencimiento_texto' => $p->fecha_vencimiento?->format('d/m/Y'),
                'fecha_pago' => $p->fecha_pago?->format('Y-m-d'),
                'fecha_pago_texto' => $p->fecha_pago?->format('d/m/Y'),
                'hora_pago' => $p->hora_pago,
                'nombre_pagador' => $p->nombre_pagador,
                'numero_comprobante' => $p->numero_comprobante,
                'estado' => $p->estado,
                'estado_visual' => $estadoVisual,
                'tiene_comprobante' => is_string($p->ruta_comprobante) && $p->ruta_comprobante !== '',
                'comprobante_url' => (is_string($p->ruta_comprobante) && $p->ruta_comprobante !== '')
                    ? route('pagos-proveedores.lotes.cuotas.comprobante', [$lote->id, $p->id])
                    : null,
                'registrado_por' => $p->usuario?->name,
                'created_at' => $p->created_at?->format('d/m/Y H:i'),
            ];
        })->values();

        $payload = [
            'lote' => [
                'id' => $lote->id,
                'numero_lote' => $lote->numero_lote,
                'id_proveedor' => $lote->id_proveedor,
                'proveedor_nombre' => $lote->proveedor?->nombre ?? 'Proveedor',
                'proveedor_ruc' => $lote->proveedor?->ruc_cedula ?? '',
                'fecha_lote' => $lote->fecha_lote?->format('Y-m-d'),
                'fecha_lote_texto' => $lote->fecha_lote?->format('d/m/Y'),
                'monto_total' => round((float) $lote->monto_total, 2),
                'monto_pagado' => round((float) $lote->monto_pagado, 2),
                'saldo_pendiente' => round((float) $lote->saldo_pendiente, 2),
                'total_subtotal_lote' => round($totalSubtotalLote, 2),
                'total_iva_lote' => round($totalIvaLote, 2),
                'total_retencion_lote' => round($totalRetencionLote, 2),
                'total_factura_lote' => round($totalFacturaLote, 2),
                'total_lote' => round($totalNetoLote, 2),
                'estado' => $lote->estado,
                'cuotas_pendientes' => $cuotasPendientes,
                'cuotas_vencidas' => $cuotasVencidas,
                'cuotas_proximas' => $cuotasProximas,
            ],
            'vehiculos' => $vehiculosLote,
            'pagos' => $pagosFormateados,
            'success' => session('success'),
            'warning' => session('warning'),
        ];

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($payload);
        }

        return Inertia::render('PagosProveedores/LoteShow', $payload);
    }

    public function registrarPagoLote(Request $request, LoteProveedor $lote): RedirectResponse
    {
        $this->asegurarAcceso($request->user());

        $modalidad = (string) $request->input('modalidad', '');
        $reglas = [
            'modalidad' => ['required', 'string', Rule::in(LotePagoProveedor::MODALIDADES)],
            'alcance' => ['nullable', 'string', Rule::in(['lote', 'vehiculo'])],
            'id_vehiculo' => ['nullable', 'string', 'max:20'],
            'fecha_comprobante' => ['nullable', 'date'],
            'nombre_pagador' => ['nullable', 'string', 'max:150'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'datos_ocr_comprobante' => ['nullable'],
        ];

        if (in_array($modalidad, ['contado_lote', 'contado_vehiculo', '50_50'], true)) {
            $reglas['comprobante'] = ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'];
        }
        if ($modalidad === 'contado_vehiculo') {
            $reglas['id_vehiculo'] = ['required', 'string', 'max:20', 'exists:vehiculos,id_vehiculo'];
        }
        if ($modalidad === 'credito_total') {
            $reglas['cuotas'] = ['required', 'array', 'min:1', 'max:60'];
            $reglas['cuotas.*.monto'] = ['required', 'numeric', 'min:0.01'];
            $reglas['cuotas.*.fecha_vencimiento'] = ['required', 'date'];
        }

        $validated = $request->validate($reglas, [
            'comprobante.required' => 'Debes adjuntar el comprobante de pago para esta modalidad.',
            'id_vehiculo.required' => 'Selecciona el vehículo del lote que deseas saldar.',
            'cuotas.required' => 'Define al menos una cuota con monto y fecha de vencimiento.',
        ]);

        $rutaComprobante = null;
        if ($request->hasFile('comprobante')) {
            $rutaComprobante = $request->file('comprobante')->store(
                "pagos-proveedores/lotes/{$lote->id}/comprobantes",
                'local',
            );
            if (! is_string($rutaComprobante)) {
                throw new RuntimeException('No se pudo almacenar el comprobante de pago en almacenamiento privado.');
            }
        }

        $datosOcr = $this->parsearDatosOcr($validated['datos_ocr_comprobante'] ?? null);
        $fechaPago = ! empty($validated['fecha_comprobante'])
            ? (string) $validated['fecha_comprobante']
            : now()->toDateString();
        $nombrePagador = trim((string) ($validated['nombre_pagador'] ?? '')) ?: null;
        $numComprobante = trim((string) ($validated['numero_comprobante'] ?? '')) ?: null;
        $usuario = $request->user();

        try {
            DB::transaction(function () use (
                $lote,
                $modalidad,
                $validated,
                $rutaComprobante,
                $datosOcr,
                $fechaPago,
                $nombrePagador,
                $numComprobante,
                $usuario,
            ): void {
                $loteBloqueado = LoteProveedor::query()
                    ->whereKey($lote->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $loteBloqueado->recalcularTotales();

                if ((float) $loteBloqueado->saldo_pendiente <= 0) {
                    throw ValidationException::withMessages([
                        'modalidad' => 'Este lote ya se encuentra pagado en su totalidad.',
                    ]);
                }

                $alcance = (string) ($validated['alcance'] ?? ($modalidad === 'contado_vehiculo' ? 'vehiculo' : 'lote'));
                $vehiculoObjetivo = null;
                if ($modalidad === 'contado_vehiculo' || ($alcance === 'vehiculo' && ! empty($validated['id_vehiculo']))) {
                    $vehiculoObjetivo = Vehiculo::query()
                        ->whereKey($validated['id_vehiculo'])
                        ->where('id_lote_proveedor', $loteBloqueado->id)
                        ->lockForUpdate()
                        ->first();

                    if ($vehiculoObjetivo === null) {
                        throw ValidationException::withMessages([
                            'id_vehiculo' => 'El vehículo seleccionado no pertenece a este lote o aún no ingresa a inventario.',
                        ]);
                    }
                }

                $montoBase = $vehiculoObjetivo !== null
                    ? $this->saldoPendienteVehiculoEnLote($loteBloqueado, $vehiculoObjetivo)
                    : (float) $loteBloqueado->saldo_pendiente;

                if ($montoBase <= 0) {
                    throw ValidationException::withMessages([
                        'id_vehiculo' => 'No existe saldo pendiente para el destino seleccionado.',
                    ]);
                }

                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Pago Lote Proveedor']);
                $ahora = now();

                if ($modalidad === 'contado_lote') {
                    $pagoCreado = LotePagoProveedor::query()->create([
                        'id_lote_proveedor' => $loteBloqueado->id,
                        'id_vehiculo' => null,
                        'modalidad' => 'contado_lote',
                        'numero_cuota' => 1,
                        'monto' => $montoBase,
                        'fecha_pago' => $fechaPago,
                        'nombre_pagador' => $nombrePagador,
                        'numero_comprobante' => $numComprobante,
                        'ruta_comprobante' => $rutaComprobante,
                        'estado' => LotePagoProveedor::ESTADO_PAGADO,
                        'user_id' => $usuario->id,
                        'datos_ocr_json' => $datosOcr,
                    ]);
                    $this->sincronizarPagoLoteContable($loteBloqueado, $pagoCreado);

                    $vehiculos = $loteBloqueado->vehiculos()->get();
                    $loteBloqueado->vehiculos()->update(['estado_pago_proveedor' => LoteProveedor::ESTADO_PAGADO]);
                    foreach ($vehiculos as $v) {
                        Movimientos_vehiculo::create([
                            'id_vehiculo' => $v->id_vehiculo,
                            'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                            'id_usuario' => $usuario->id,
                            'descripcion' => sprintf(
                                'Lote %s pagado de contado ($%s). Vehículo marcado como pagado al proveedor.',
                                $loteBloqueado->numero_lote,
                                number_format($montoBase, 2),
                            ),
                            'fecha_movimiento' => $ahora,
                        ]);
                    }
                } elseif ($modalidad === 'contado_vehiculo' && $vehiculoObjetivo !== null) {
                    $pagoCreado = LotePagoProveedor::query()->create([
                        'id_lote_proveedor' => $loteBloqueado->id,
                        'id_vehiculo' => $vehiculoObjetivo->id_vehiculo,
                        'modalidad' => 'contado_vehiculo',
                        'numero_cuota' => 1,
                        'monto' => $montoBase,
                        'fecha_pago' => $fechaPago,
                        'nombre_pagador' => $nombrePagador,
                        'numero_comprobante' => $numComprobante,
                        'ruta_comprobante' => $rutaComprobante,
                        'estado' => LotePagoProveedor::ESTADO_PAGADO,
                        'user_id' => $usuario->id,
                        'datos_ocr_json' => $datosOcr,
                    ]);
                    $this->sincronizarPagoLoteContable($loteBloqueado, $pagoCreado);

                    $vehiculoObjetivo->update(['estado_pago_proveedor' => LoteProveedor::ESTADO_PAGADO]);
                    Movimientos_vehiculo::create([
                        'id_vehiculo' => $vehiculoObjetivo->id_vehiculo,
                        'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                        'id_usuario' => $usuario->id,
                        'descripcion' => sprintf(
                            'Pago individual de contado en lote %s por $%s registrado por %s.',
                            $loteBloqueado->numero_lote,
                            number_format($montoBase, 2),
                            $usuario->name,
                        ),
                        'fecha_movimiento' => $ahora,
                    ]);
                } elseif ($modalidad === '50_50') {
                    $mitadInicial = round($montoBase / 2, 2);
                    $mitadCredito = round($montoBase - $mitadInicial, 2);
                    $fechaVenc30 = now()->addDays(30)->toDateString();

                    $pagoInicial = LotePagoProveedor::query()->create([
                        'id_lote_proveedor' => $loteBloqueado->id,
                        'id_vehiculo' => $vehiculoObjetivo?->id_vehiculo,
                        'modalidad' => '50_50',
                        'numero_cuota' => 1,
                        'monto' => $mitadInicial,
                        'fecha_pago' => $fechaPago,
                        'nombre_pagador' => $nombrePagador,
                        'numero_comprobante' => $numComprobante,
                        'ruta_comprobante' => $rutaComprobante,
                        'estado' => LotePagoProveedor::ESTADO_PAGADO,
                        'user_id' => $usuario->id,
                        'datos_ocr_json' => $datosOcr,
                    ]);
                    $this->sincronizarPagoLoteContable($loteBloqueado, $pagoInicial);

                    $pagoPendiente = LotePagoProveedor::query()->create([
                        'id_lote_proveedor' => $loteBloqueado->id,
                        'id_vehiculo' => $vehiculoObjetivo?->id_vehiculo,
                        'modalidad' => '50_50',
                        'numero_cuota' => 2,
                        'monto' => $mitadCredito,
                        'fecha_vencimiento' => $fechaVenc30,
                        'estado' => LotePagoProveedor::ESTADO_PENDIENTE,
                        'user_id' => $usuario->id,
                    ]);
                    $this->sincronizarPagoLoteContable($loteBloqueado, $pagoPendiente);

                    if ($vehiculoObjetivo !== null) {
                        $vehiculoObjetivo->update(['estado_pago_proveedor' => LoteProveedor::ESTADO_PARCIAL]);
                        Movimientos_vehiculo::create([
                            'id_vehiculo' => $vehiculoObjetivo->id_vehiculo,
                            'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                            'id_usuario' => $usuario->id,
                            'descripcion' => sprintf(
                                'Pago 50%%/50%% en lote %s: abonado $%s; saldo $%s vence el %s.',
                                $loteBloqueado->numero_lote,
                                number_format($mitadInicial, 2),
                                number_format($mitadCredito, 2),
                                $fechaVenc30,
                            ),
                            'fecha_movimiento' => $ahora,
                        ]);
                    } else {
                        $loteBloqueado->vehiculos()
                            ->where('estado_pago_proveedor', '!=', LoteProveedor::ESTADO_PAGADO)
                            ->update(['estado_pago_proveedor' => LoteProveedor::ESTADO_PARCIAL]);
                    }
                } elseif ($modalidad === 'credito_total') {
                    $cuotasInput = $validated['cuotas'];
                    $sumaCuotas = round(array_sum(array_map(static fn (array $c): float => (float) $c['monto'], $cuotasInput)), 2);
                    if (abs($sumaCuotas - $montoBase) > 0.05) {
                        throw ValidationException::withMessages([
                            'cuotas' => sprintf(
                                'La suma de las cuotas ($%s) debe coincidir con el saldo pendiente ($%s).',
                                number_format($sumaCuotas, 2),
                                number_format($montoBase, 2),
                            ),
                        ]);
                    }

                    foreach (array_values($cuotasInput) as $idx => $filaCuota) {
                        $cuotaCreada = LotePagoProveedor::query()->create([
                            'id_lote_proveedor' => $loteBloqueado->id,
                            'id_vehiculo' => $vehiculoObjetivo?->id_vehiculo,
                            'modalidad' => 'credito_total',
                            'numero_cuota' => $idx + 1,
                            'monto' => round((float) $filaCuota['monto'], 2),
                            'fecha_vencimiento' => (string) $filaCuota['fecha_vencimiento'],
                            'estado' => LotePagoProveedor::ESTADO_PENDIENTE,
                            'user_id' => $usuario->id,
                        ]);
                        $this->sincronizarPagoLoteContable($loteBloqueado, $cuotaCreada);
                    }

                    if ($vehiculoObjetivo !== null) {
                        $vehiculoObjetivo->update(['estado_pago_proveedor' => 'credito']);
                        Movimientos_vehiculo::create([
                            'id_vehiculo' => $vehiculoObjetivo->id_vehiculo,
                            'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                            'id_usuario' => $usuario->id,
                            'descripcion' => sprintf(
                                'Crédito total configurado en lote %s (%d cuotas por $%s).',
                                $loteBloqueado->numero_lote,
                                count($cuotasInput),
                                number_format($sumaCuotas, 2),
                            ),
                            'fecha_movimiento' => $ahora,
                        ]);
                    } else {
                        $loteBloqueado->vehiculos()
                            ->where('estado_pago_proveedor', '!=', LoteProveedor::ESTADO_PAGADO)
                            ->update(['estado_pago_proveedor' => 'credito']);
                    }
                }

                $loteBloqueado->recalcularTotales();
            });
        } catch (Throwable $exception) {
            if ($rutaComprobante !== null) {
                Storage::disk('local')->delete($rutaComprobante);
            }
            throw $exception;
        }

        return back()->with('success', "Pago / plan de crédito registrado correctamente en el lote {$lote->numero_lote}.");
    }

    public function saldarCuotaLote(Request $request, LoteProveedor $lote, LotePagoProveedor $pago): RedirectResponse
    {
        $this->asegurarAcceso($request->user());
        abort_unless((int) $pago->id_lote_proveedor === (int) $lote->id, 404);

        $validated = $request->validate([
            'comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'fecha_comprobante' => ['nullable', 'date'],
            'nombre_pagador' => ['nullable', 'string', 'max:150'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'datos_ocr_comprobante' => ['nullable'],
        ], [
            'comprobante.required' => 'Debes adjuntar el comprobante de pago para saldar la cuota.',
        ]);

        $rutaComprobante = $request->file('comprobante')->store(
            "pagos-proveedores/lotes/{$lote->id}/comprobantes",
            'local',
        );
        if (! is_string($rutaComprobante)) {
            throw new RuntimeException('No se pudo almacenar el comprobante de pago en almacenamiento privado.');
        }

        $datosOcr = $this->parsearDatosOcr($validated['datos_ocr_comprobante'] ?? null);
        $fechaPago = ! empty($validated['fecha_comprobante'])
            ? (string) $validated['fecha_comprobante']
            : now()->toDateString();
        $nombrePagador = trim((string) ($validated['nombre_pagador'] ?? '')) ?: null;
        $numComprobante = trim((string) ($validated['numero_comprobante'] ?? '')) ?: null;
        $usuario = $request->user();

        try {
            DB::transaction(function () use (
                $lote,
                $pago,
                $rutaComprobante,
                $datosOcr,
                $fechaPago,
                $nombrePagador,
                $numComprobante,
                $usuario,
            ): void {
                $loteBloqueado = LoteProveedor::query()
                    ->whereKey($lote->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $pagoBloqueado = LotePagoProveedor::query()
                    ->whereKey($pago->id)
                    ->where('id_lote_proveedor', $loteBloqueado->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($pagoBloqueado->estado === LotePagoProveedor::ESTADO_PAGADO) {
                    throw ValidationException::withMessages([
                        'pago' => 'Esta cuota ya fue saldada anteriormente.',
                    ]);
                }

                $pagoBloqueado->update([
                    'estado' => LotePagoProveedor::ESTADO_PAGADO,
                    'fecha_pago' => $fechaPago,
                    'nombre_pagador' => $nombrePagador,
                    'numero_comprobante' => $numComprobante,
                    'ruta_comprobante' => $rutaComprobante,
                    'datos_ocr_json' => $datosOcr,
                    'user_id' => $usuario->id,
                ]);
                $this->sincronizarPagoLoteContable($loteBloqueado, $pagoBloqueado->fresh());

                $loteBloqueado->recalcularTotales();

                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Pago Cuota Lote Proveedor']);
                $ahora = now();

                if ($pagoBloqueado->id_vehiculo !== null) {
                    $veh = Vehiculo::query()->find($pagoBloqueado->id_vehiculo);
                    if ($veh !== null) {
                        $pendientesVeh = LotePagoProveedor::query()
                            ->where('id_lote_proveedor', $loteBloqueado->id)
                            ->where('id_vehiculo', $veh->id_vehiculo)
                            ->where('estado', '!=', LotePagoProveedor::ESTADO_PAGADO)
                            ->exists();
                        $saldoVeh = $this->saldoPendienteVehiculoEnLote($loteBloqueado, $veh);
                        $veh->update([
                            'estado_pago_proveedor' => (! $pendientesVeh && $saldoVeh <= 0)
                                ? LoteProveedor::ESTADO_PAGADO
                                : LoteProveedor::ESTADO_PARCIAL,
                        ]);

                        Movimientos_vehiculo::create([
                            'id_vehiculo' => $veh->id_vehiculo,
                            'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                            'id_usuario' => $usuario->id,
                            'descripcion' => sprintf(
                                'Cuota #%d del lote %s saldada por $%s (%s).',
                                (int) ($pagoBloqueado->numero_cuota ?? 1),
                                $loteBloqueado->numero_lote,
                                number_format((float) $pagoBloqueado->monto, 2),
                                $usuario->name,
                            ),
                            'fecha_movimiento' => $ahora,
                        ]);
                    }
                } elseif ($loteBloqueado->estado === LoteProveedor::ESTADO_PAGADO) {
                    $loteBloqueado->vehiculos()->update(['estado_pago_proveedor' => LoteProveedor::ESTADO_PAGADO]);
                } else {
                    $loteBloqueado->vehiculos()
                        ->where('estado_pago_proveedor', '!=', LoteProveedor::ESTADO_PAGADO)
                        ->update(['estado_pago_proveedor' => LoteProveedor::ESTADO_PARCIAL]);
                }
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($rutaComprobante);
            throw $exception;
        }

        return back()->with('success', "Cuota #{$pago->numero_cuota} del lote {$lote->numero_lote} saldada correctamente.");
    }

    public function descargarComprobanteLote(Request $request, LoteProveedor $lote, LotePagoProveedor $pago): StreamedResponse
    {
        $this->asegurarAcceso($request->user());
        abort_unless((int) $pago->id_lote_proveedor === (int) $lote->id, 404);

        $ruta = $pago->ruta_comprobante;
        abort_unless(
            is_string($ruta) && $ruta !== '' && Storage::disk('local')->exists($ruta),
            404,
        );

        if ($request->boolean('download')) {
            $ext = pathinfo($ruta, PATHINFO_EXTENSION) ?: 'pdf';

            return Storage::disk('local')->download(
                $ruta,
                "comprobante-{$lote->numero_lote}-cuota-{$pago->id}.{$ext}",
                ['X-Content-Type-Options' => 'nosniff'],
            );
        }

        return Storage::disk('local')->response($ruta, null, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return array{0: Collection<int, array<string, mixed>>, 1: array<string, mixed>}
     */
    private function cargarLotesParaListado(): array
    {
        $alertasVacias = [
            'lotes_pendientes' => 0,
            'monto_adeudado' => 0.0,
            'cuotas_pendientes' => 0,
            'cuotas_vencidas' => 0,
            'cuotas_proximas' => 0,
        ];

        if (! Schema::hasTable('lotes_proveedores')) {
            return [collect(), $alertasVacias];
        }

        $hoy = Carbon::today();
        $limiteProximo = $hoy->copy()->addDays(5);

        $lotesModel = LoteProveedor::query()
            ->with([
                'proveedor:id_proveedor,nombre,ruc_cedula',
                'vehiculos:id_vehiculo,id_lote_proveedor,costo_adquisicion',
                'expedientes' => static fn ($q) => $q->where('estado_revision', '!=', 'rechazada')->select(['id', 'placa', 'id_lote_proveedor', 'datos_ingreso']),
                'pagos:id,id_lote_proveedor,monto,fecha_vencimiento,estado',
            ])
            ->orderByRaw("CASE estado WHEN 'pendiente' THEN 1 WHEN 'parcialmente_pagado' THEN 2 WHEN 'pagado' THEN 3 ELSE 4 END")
            ->orderByDesc('fecha_lote')
            ->orderByDesc('id')
            ->get();

        $todasLasPlacas = $lotesModel
            ->flatMap(static fn (LoteProveedor $l) => $l->vehiculos->pluck('id_vehiculo')->merge($l->expedientes->pluck('placa')))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $todosLosExpIds = $lotesModel
            ->flatMap(static fn (LoteProveedor $l) => $l->expedientes->pluck('id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        [$asientosPorExpGlobal, $asientosPorPlacaGlobal] = $this->cargarAsientosFacturasParaLote($todasLasPlacas, $todosLosExpIds);

        $totalCuotasPendientes = 0;
        $totalCuotasVencidas = 0;
        $totalCuotasProximas = 0;

        $lotes = $lotesModel->map(function (LoteProveedor $lote) use (
            $hoy,
            $limiteProximo,
            $asientosPorExpGlobal,
            $asientosPorPlacaGlobal,
            &$totalCuotasPendientes,
            &$totalCuotasVencidas,
            &$totalCuotasProximas,
        ): array {
            $placasUnicas = $lote->vehiculos->pluck('id_vehiculo')
                ->merge($lote->expedientes->pluck('placa'))
                ->filter()
                ->unique()
                ->count();

            $totalSubtotalLote = 0.0;
            $totalIvaLote = 0.0;
            $totalRetencionLote = 0.0;
            $totalFacturaLote = 0.0;
            $totalNetoLote = 0.0;

            $expPorPlaca = $lote->expedientes->keyBy(static fn ($e): string => (string) $e->placa);
            $placasProcesadas = [];

            foreach ($lote->vehiculos as $veh) {
                $placasProcesadas[$veh->id_vehiculo] = true;
                $costo = round((float) ($veh->costo_adquisicion ?? 0), 2);
                $expAsoc = $expPorPlaca->get($veh->id_vehiculo);
                $asiento = ($expAsoc !== null ? ($asientosPorExpGlobal[$expAsoc->id] ?? null) : null)
                    ?? ($asientosPorPlacaGlobal[$veh->id_vehiculo] ?? null);
                $desglose = $this->construirDesgloseFiscalVehiculo($asiento, $costo);

                $totalSubtotalLote += $desglose['subtotal'];
                $totalIvaLote += $desglose['iva'];
                $totalRetencionLote += $desglose['retencion'];
                $totalFacturaLote += $desglose['total_factura'];
                $totalNetoLote += $desglose['total_neto'];
            }

            foreach ($lote->expedientes as $exp) {
                if (isset($placasProcesadas[$exp->placa])) {
                    continue;
                }
                $datos = is_array($exp->datos_ingreso) ? $exp->datos_ingreso : [];
                $costo = round((float) ($datos['costo_adquisicion'] ?? 0), 2);
                $asiento = ($asientosPorExpGlobal[$exp->id] ?? null)
                    ?? ($asientosPorPlacaGlobal[$exp->placa] ?? null);
                $desglose = $this->construirDesgloseFiscalVehiculo($asiento, $costo);

                $totalSubtotalLote += $desglose['subtotal'];
                $totalIvaLote += $desglose['iva'];
                $totalRetencionLote += $desglose['retencion'];
                $totalFacturaLote += $desglose['total_factura'];
                $totalNetoLote += $desglose['total_neto'];
            }

            $pagosPendientes = $lote->pagos->where('estado', '!=', LotePagoProveedor::ESTADO_PAGADO);
            $vencidas = $pagosPendientes->filter(
                static fn (LotePagoProveedor $p): bool => $p->fecha_vencimiento !== null && $p->fecha_vencimiento->lt($hoy),
            )->count();
            $proximas = $pagosPendientes->filter(
                static fn (LotePagoProveedor $p): bool => $p->fecha_vencimiento !== null
                    && $p->fecha_vencimiento->gte($hoy)
                    && $p->fecha_vencimiento->lte($limiteProximo),
            )->count();
            $proximoVencimiento = $pagosPendientes
                ->filter(static fn (LotePagoProveedor $p): bool => $p->fecha_vencimiento !== null)
                ->sortBy('fecha_vencimiento')
                ->first()?->fecha_vencimiento;

            $totalCuotasPendientes += $pagosPendientes->count();
            $totalCuotasVencidas += $vencidas;
            $totalCuotasProximas += $proximas;

            return [
                'id' => $lote->id,
                'numero_lote' => $lote->numero_lote,
                'id_proveedor' => $lote->id_proveedor,
                'proveedor_nombre' => $lote->proveedor?->nombre ?? 'Proveedor',
                'fecha_lote' => $lote->fecha_lote?->format('Y-m-d'),
                'fecha_lote_texto' => $lote->fecha_lote?->format('d/m/Y'),
                'vehiculos_count' => $placasUnicas,
                'monto_total' => round((float) $lote->monto_total, 2),
                'monto_pagado' => round((float) $lote->monto_pagado, 2),
                'saldo_pendiente' => round((float) $lote->saldo_pendiente, 2),
                'total_subtotal_lote' => round($totalSubtotalLote, 2),
                'total_iva_lote' => round($totalIvaLote, 2),
                'total_retencion_lote' => round($totalRetencionLote, 2),
                'total_factura_lote' => round($totalFacturaLote, 2),
                'total_lote' => round($totalNetoLote, 2),
                'estado' => $lote->estado,
                'cuotas_pendientes' => $pagosPendientes->count(),
                'cuotas_vencidas' => $vencidas,
                'cuotas_proximas' => $proximas,
                'proximo_vencimiento' => $proximoVencimiento?->format('d/m/Y'),
                'tiene_vencidos' => $vencidas > 0,
            ];
        })->values();

        $noPagados = $lotes->where('estado', '!=', LoteProveedor::ESTADO_PAGADO);

        return [
            $lotes,
            [
                'lotes_pendientes' => $noPagados->count(),
                'monto_adeudado' => round((float) $noPagados->sum('saldo_pendiente'), 2),
                'cuotas_pendientes' => $totalCuotasPendientes,
                'cuotas_vencidas' => $totalCuotasVencidas,
                'cuotas_proximas' => $totalCuotasProximas,
            ],
        ];
    }

    private function saldoPendienteVehiculoEnLote(LoteProveedor $lote, Vehiculo $vehiculo): float
    {
        $costo = round((float) ($vehiculo->costo_adquisicion ?? 0), 2);
        $pagadoVeh = round((float) LotePagoProveedor::query()
            ->where('id_lote_proveedor', $lote->id)
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->where('estado', LotePagoProveedor::ESTADO_PAGADO)
            ->sum('monto'), 2);

        return max(0.0, round($costo - $pagadoVeh, 2));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parsearDatosOcr(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $dec = json_decode($raw, true);

            return is_array($dec) ? $dec : null;
        }

        return null;
    }

    private function sincronizarPagoLoteContable(LoteProveedor $lote, LotePagoProveedor $pago): void
    {
        $esPagado = $pago->estado === LotePagoProveedor::ESTADO_PAGADO;

        app(ContabilidadService::class)->registrarDesdeModulo([
            'tipo_movimiento' => $esPagado ? 'egreso' : 'cxp',
            'origen_modulo' => 'Lote Proveedor',
            'referencia_tabla' => 'lote_pagos_proveedores',
            'referencia_id' => $pago->id,
            'id_vehiculo' => $pago->id_vehiculo,
            'id_proveedor' => $lote->id_proveedor,
            'user_id' => $pago->user_id,
            'fecha_emision_factura' => $pago->fecha_pago?->toDateString() ?? $lote->fecha_lote?->toDateString() ?? now()->toDateString(),
            'total_factura' => (float) $pago->monto,
            'numero_comprobante' => $pago->numero_comprobante,
            'fecha_hora_comprobante' => $pago->fecha_pago?->toDateString(),
            'nombre_pagador' => $pago->nombre_pagador,
            'ruta_comprobante' => $pago->ruta_comprobante,
            'estado' => $esPagado ? 'pagado' : 'pendiente',
            'datos_ocr_json' => is_array($pago->datos_ocr_json) ? $pago->datos_ocr_json : null,
        ]);
    }

    /**
     * Carga en una sola consulta los asientos contables de facturas de Validación de Documentos para los vehículos/expedientes de un lote.
     *
     * @param  list<string>  $placas
     * @param  list<int>  $expedienteIds
     * @return array{0: array<int, AsientoContable>, 1: array<string, AsientoContable>}
     */
    private function cargarAsientosFacturasParaLote(array $placas, array $expedienteIds): array
    {
        if (! Schema::hasTable('asientos_contables') || ($placas === [] && $expedienteIds === [])) {
            return [[], []];
        }

        $asientos = AsientoContable::query()
            ->where(static function ($q) use ($placas, $expedienteIds): void {
                if ($expedienteIds !== []) {
                    $q->orWhere(static function ($sub) use ($expedienteIds): void {
                        $sub->where('referencia_tabla', 'validacion_documentos')
                            ->whereIn('referencia_id', $expedienteIds);
                    });
                }
                if ($placas !== []) {
                    $q->orWhere(static function ($sub) use ($placas): void {
                        $sub->whereIn('id_vehiculo', $placas)
                            ->where('origen_modulo', 'Validacion Documentos')
                            ->where('tipo_movimiento', AsientoContable::TIPO_CXP);
                    });
                }
            })
            ->where('estado', '!=', AsientoContable::ESTADO_ANULADO)
            ->orderByDesc('id')
            ->get([
                'id',
                'referencia_tabla',
                'referencia_id',
                'id_vehiculo',
                'numero_factura',
                'subtotal_0',
                'subtotal_iva',
                'valor_iva',
                'valor_retencion_ir',
                'valor_retencion_iva',
                'total_factura',
                'total_neto_a_pagar',
            ]);

        $porExpediente = [];
        $porPlaca = [];

        foreach ($asientos as $asiento) {
            if (
                $asiento->referencia_tabla === 'validacion_documentos'
                && $asiento->referencia_id !== null
                && ! isset($porExpediente[(int) $asiento->referencia_id])
            ) {
                $porExpediente[(int) $asiento->referencia_id] = $asiento;
            }
            if (
                is_string($asiento->id_vehiculo)
                && $asiento->id_vehiculo !== ''
                && ! isset($porPlaca[$asiento->id_vehiculo])
            ) {
                $porPlaca[$asiento->id_vehiculo] = $asiento;
            }
        }

        return [$porExpediente, $porPlaca];
    }

    /**
     * Construye el desglose fiscal (subtotal, IVA, retención, total) desde `asientos_contables`, con respaldo en costo_adquisicion.
     *
     * @return array{subtotal: float, iva: float, retencion: float, total_factura: float, total_neto: float, numero_factura: string|null, tiene_factura_asiento: bool}
     */
    private function construirDesgloseFiscalVehiculo(?AsientoContable $asiento, float $costoAdquisicion): array
    {
        if ($asiento === null) {
            $base = round($costoAdquisicion, 2);

            return [
                'subtotal' => $base,
                'iva' => 0.0,
                'retencion' => 0.0,
                'total_factura' => $base,
                'total_neto' => $base,
                'numero_factura' => null,
                'tiene_factura_asiento' => false,
            ];
        }

        $iva = round((float) ($asiento->valor_iva ?? 0), 2);
        $retencion = round(
            (float) ($asiento->valor_retencion_ir ?? 0) + (float) ($asiento->valor_retencion_iva ?? 0),
            2,
        );
        $subtotal = round((float) ($asiento->subtotal_0 ?? 0) + (float) ($asiento->subtotal_iva ?? 0), 2);
        $totalFactura = round(
            (float) ($asiento->total_factura > 0 ? $asiento->total_factura : $costoAdquisicion),
            2,
        );
        if ($subtotal <= 0 && $totalFactura > 0) {
            $subtotal = max(0.0, round($totalFactura - $iva, 2));
        }
        $totalNeto = round(
            (float) ($asiento->total_neto_a_pagar > 0 ? $asiento->total_neto_a_pagar : max(0.0, $totalFactura - $retencion)),
            2,
        );

        return [
            'subtotal' => $subtotal,
            'iva' => $iva,
            'retencion' => $retencion,
            'total_factura' => $totalFactura,
            'total_neto' => $totalNeto,
            'numero_factura' => is_string($asiento->numero_factura) && trim($asiento->numero_factura) !== ''
                ? trim($asiento->numero_factura)
                : null,
            'tiene_factura_asiento' => true,
        ];
    }

    private function asegurarAcceso(?User $user): void
    {
        abort_unless(
            $user !== null && $user->hasAnyRole(self::ROLES_AUTORIZADOS),
            403,
            'No tienes permiso para gestionar pagos a proveedores.',
        );
    }
}

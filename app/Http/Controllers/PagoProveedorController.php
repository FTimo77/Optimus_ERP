<?php

namespace App\Http\Controllers;

use App\Models\AsientoContable;
use App\Models\ConfiguracionRetencion;
use App\Models\LotePagoProveedor;
use App\Models\LoteProveedor;
use App\Models\Movimientos_vehiculo;
use App\Models\Notaria;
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
        $this->normalizarProveedoresOrdenesNotaria();

        $estado = trim((string) $request->query('estado', ''));
        $proveedorId = $request->query('proveedor_id');
        $buscar = trim((string) $request->query('buscar', ''));

        $notariasAnticipos = $this->cargarNotariasConAnticipos();
        $saldoFavorPorNotaria = $notariasAnticipos->keyBy('id');

        $ordenesModel = OrdenPagoProveedor::query()
            ->with([
                'proveedor:id_proveedor,nombre,tipo,ruc_cedula,retencion_ir_id,retencion_iva_id',
                'notaria:id,nombre,numero_notaria,ciudad,proveedor_id',
                'proveedorOrigen:id_proveedor,nombre',
                'expediente:id,placa,categoria_ingreso,ruta_factura',
                'asientoContable:id,numero_factura,fecha_emision_factura,subtotal_0,subtotal_iva,valor_iva,valor_retencion_ir,valor_retencion_iva,total_factura,total_neto_a_pagar,ruta_factura,retencion_ir_id,retencion_iva_id',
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
            ->get();

        $asientosPorOrdenRef = collect();
        if (Schema::hasTable('asientos_contables') && $ordenesModel->isNotEmpty()) {
            $asientosPorOrdenRef = AsientoContable::query()
                ->where('referencia_tabla', 'ordenes_pago_proveedores')
                ->whereIn('referencia_id', $ordenesModel->pluck('id')->all())
                ->get([
                    'id',
                    'referencia_id',
                    'numero_factura',
                    'fecha_emision_factura',
                    'subtotal_0',
                    'subtotal_iva',
                    'valor_iva',
                    'valor_retencion_ir',
                    'valor_retencion_iva',
                    'total_factura',
                    'total_neto_a_pagar',
                    'ruta_factura',
                    'retencion_ir_id',
                    'retencion_iva_id',
                ])
                ->keyBy('referencia_id');
        }

        $ordenes = $ordenesModel
            ->map(static function (OrdenPagoProveedor $orden) use ($saldoFavorPorNotaria, $asientosPorOrdenRef): array {
                $categoriaPago = $orden->categoria_pago
                    ?: ($orden->notaria_id !== null ? OrdenPagoProveedor::CATEGORIA_NOTARIA : OrdenPagoProveedor::CATEGORIA_PROVEEDOR);
                $esImpuestoSri = $categoriaPago === OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI;
                $esMatricula = $categoriaPago === OrdenPagoProveedor::CATEGORIA_MATRICULA;

                /** @var ?AsientoContable $asiento */
                $asiento = $orden->asientoContable ?? $asientosPorOrdenRef->get($orden->id);

                $tieneFacturaAsiento = $asiento !== null
                    && (
                        (is_string($asiento->ruta_factura) && trim($asiento->ruta_factura) !== '')
                        || (is_string($asiento->numero_factura) && trim($asiento->numero_factura) !== '')
                    );
                $tieneFacturaExpediente = ! $orden->notaria_id
                    && $orden->expediente !== null
                    && is_string($orden->expediente->ruta_factura)
                    && trim($orden->expediente->ruta_factura) !== '';
                $tieneFacturaSubida = $tieneFacturaAsiento || $tieneFacturaExpediente;

                if ($tieneFacturaAsiento && ! $esImpuestoSri) {
                    $subtotal0 = round((float) ($asiento->subtotal_0 ?? 0), 2);
                    $subtotalIva = round((float) ($asiento->subtotal_iva ?? 0), 2);
                    $subtotal = round($subtotal0 + $subtotalIva, 2);
                    $iva = round((float) ($asiento->valor_iva ?? 0), 2);
                    $retencion = round(
                        (float) ($asiento->valor_retencion_ir ?? 0) + (float) ($asiento->valor_retencion_iva ?? 0),
                        2,
                    );
                    $totalFactura = round((float) ($asiento->total_factura ?? $orden->monto), 2);
                } else {
                    $subtotal = $orden->subtotal !== null
                        ? round((float) $orden->subtotal, 2)
                        : ($esImpuestoSri ? 0.0 : round((float) $orden->monto, 2));
                    $subtotal0 = $subtotal;
                    $subtotalIva = 0.0;
                    $iva = round((float) ($orden->iva ?? 0), 2);
                    $retencion = round((float) ($orden->retencion ?? 0), 2);
                    $totalFactura = round((float) $orden->monto, 2);
                }

                $infoAnticipo = $orden->notaria_id !== null ? $saldoFavorPorNotaria->get((int) $orden->notaria_id) : null;
                $tieneArchivoFactura = $asiento !== null
                    && is_string($asiento->ruta_factura)
                    && trim($asiento->ruta_factura) !== '';

                return [
                    'id' => $orden->id,
                    'numero_orden' => $orden->numero_orden,
                    'vehiculo_id' => $orden->vehiculo_id,
                    'placa' => $orden->vehiculo_id ?? $orden->expediente?->placa,
                    'expediente_id' => $orden->expediente_id,
                    'asiento_contable_id' => $asiento?->id ?? $orden->asiento_contable_id,
                    'numero_factura' => $asiento?->numero_factura,
                    'tiene_factura_subida' => $tieneFacturaSubida,
                    'factura_url' => $tieneArchivoFactura
                        ? route('contabilidad.archivo.ver', ['asiento' => $asiento->id, 'tipo' => 'factura'])
                        : null,
                    'proveedor_id' => $orden->proveedor_id,
                    'proveedor_retencion_ir_id' => $orden->proveedor?->retencion_ir_id ?? ($infoAnticipo['retencion_ir_id'] ?? null),
                    'proveedor_retencion_iva_id' => $orden->proveedor?->retencion_iva_id ?? ($infoAnticipo['retencion_iva_id'] ?? null),
                    'notaria_id' => $orden->notaria_id,
                    'notaria_proveedor_id' => $orden->notaria?->proveedor_id ?? ($infoAnticipo['proveedor_id'] ?? null),
                    'saldo_favor_notaria' => (float) ($infoAnticipo['saldo_disponible'] ?? 0),
                    'notaria_nombre' => $orden->notaria?->nombre,
                    'proveedor_nombre' => $esImpuestoSri
                        ? 'SRI / Impuestos Mensuales'
                        : ($esMatricula
                            ? ($orden->proveedor?->nombre ?? 'Matrícula Vehicular')
                            : ($orden->notaria?->nombre ?? $orden->proveedor?->nombre ?? 'Proveedor')),
                    'proveedor_tipo' => $esImpuestoSri
                        ? 'Impuestos SRI'
                        : ($esMatricula
                            ? 'Matrícula'
                            : ($orden->notaria !== null ? 'Notaria' : $orden->proveedor?->tipo)),
                    'proveedor_origen_id' => $orden->proveedor_origen_id,
                    'proveedor_origen_nombre' => $orden->proveedorOrigen?->nombre,
                    'tipo_contrato' => $orden->tipo_contrato,
                    'concepto' => $orden->concepto,
                    'categoria_pago' => $categoriaPago,
                    'subtotal_0' => $subtotal0,
                    'subtotal_iva' => $subtotalIva,
                    'subtotal' => $subtotal,
                    'iva' => $iva,
                    'retencion' => $retencion,
                    'total_factura' => $totalFactura,
                    'monto' => (float) $orden->monto,
                    'monto_referencia' => $orden->monto_referencia !== null ? round((float) $orden->monto_referencia, 2) : null,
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
            'notariasAnticipos' => $notariasAnticipos->values(),
            'ivaVigente' => app(ContabilidadService::class)->obtenerIvaVigente(),
            'retencionesIr' => Schema::hasTable('configuracion_retenciones')
                ? ConfiguracionRetencion::query()
                    ->where('tipo', ConfiguracionRetencion::TIPO_IR)
                    ->where('activo', true)
                    ->orderBy('porcentaje')
                    ->get(['id', 'codigo_sri', 'nombre', 'porcentaje'])
                : collect(),
            'retencionesIva' => Schema::hasTable('configuracion_retenciones')
                ? ConfiguracionRetencion::query()
                    ->where('tipo', ConfiguracionRetencion::TIPO_IVA)
                    ->where('activo', true)
                    ->orderBy('porcentaje')
                    ->get(['id', 'codigo_sri', 'nombre', 'porcentaje'])
                : collect(),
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

    public function updateMonto(Request $request, OrdenPagoProveedor $orden): RedirectResponse
    {
        $this->asegurarAcceso($request->user());

        $validated = $request->validate([
            'monto' => ['required', 'numeric', 'min:0.01', 'max:99999999.99'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ], [
            'monto.required' => 'Debes ingresar el monto a pagar.',
            'monto.numeric' => 'El monto a pagar debe ser un valor numérico.',
            'monto.min' => 'El monto a pagar debe ser mayor a $0.00.',
        ]);

        $nuevoMonto = round((float) $validated['monto'], 2);
        $obsNueva = trim((string) ($validated['observaciones'] ?? ''));
        $usuario = $request->user();

        DB::transaction(function () use ($orden, $nuevoMonto, $obsNueva, $usuario): void {
            $bloqueada = OrdenPagoProveedor::query()
                ->whereKey($orden->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($bloqueada->estado !== OrdenPagoProveedor::ESTADO_PENDIENTE) {
                throw ValidationException::withMessages([
                    'monto' => 'Solo se puede editar el monto de órdenes que se encuentren en estado pendiente.',
                ]);
            }

            $montoAnterior = round((float) $bloqueada->monto, 2);
            $montoReferencia = $bloqueada->monto_referencia !== null
                ? round((float) $bloqueada->monto_referencia, 2)
                : $montoAnterior;

            $obsActual = trim((string) ($bloqueada->observaciones ?? ''));
            $notaAjuste = sprintf(
                'Monto ajustado por %s (%s): $%s → $%s%s',
                $usuario->name,
                now()->format('d/m/Y H:i'),
                number_format($montoAnterior, 2),
                number_format($nuevoMonto, 2),
                $obsNueva !== '' ? " ({$obsNueva})" : '',
            );

            $datosActualizar = [
                'monto' => $nuevoMonto,
                'observaciones' => $obsActual !== '' ? $obsActual."\n".$notaAjuste : $notaAjuste,
            ];

            if (Schema::hasColumn('ordenes_pago_proveedores', 'monto_referencia')) {
                $datosActualizar['monto_referencia'] = $montoReferencia;
            }

            // Mantener subtotal consistente cuando la orden no tiene desglose de IVA ni retención (ej. tarifa notarial)
            if (round((float) ($bloqueada->iva ?? 0), 2) <= 0.0 && round((float) ($bloqueada->retencion ?? 0), 2) <= 0.0) {
                $datosActualizar['subtotal'] = $nuevoMonto;
            }

            $idProveedorContable = $this->resolverProveedorContableParaOrden($bloqueada);
            if ($idProveedorContable !== null && (int) ($bloqueada->proveedor_id ?? 0) !== $idProveedorContable) {
                $datosActualizar['proveedor_id'] = $idProveedorContable;
            }

            $bloqueada->update($datosActualizar);

            if ($bloqueada->categoria_pago !== OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI) {
                $asiento = app(ContabilidadService::class)->registrarDesdeModulo([
                    'tipo_movimiento' => 'cxp',
                    'origen_modulo' => 'Pago a Proveedores',
                    'referencia_tabla' => 'ordenes_pago_proveedores',
                    'referencia_id' => $bloqueada->id,
                    'id_vehiculo' => $bloqueada->vehiculo_id,
                    'id_proveedor' => $idProveedorContable,
                    'aplicar_retencion_proveedor_default' => false,
                    'user_id' => $usuario->id,
                    'fecha_emision_factura' => $bloqueada->fecha_emision?->toDateString() ?? now()->toDateString(),
                    'razon_social_emisor' => $bloqueada->notaria?->nombre ?? $bloqueada->proveedor?->nombre,
                    'beneficiario' => $bloqueada->notaria?->nombre ?? $bloqueada->proveedor?->nombre,
                    'total_factura' => $nuevoMonto,
                    'estado' => 'pendiente',
                ]);
                if ($bloqueada->asiento_contable_id !== $asiento->id) {
                    $bloqueada->update(['asiento_contable_id' => $asiento->id]);
                }
            }

            if (
                is_string($bloqueada->vehiculo_id)
                && $bloqueada->vehiculo_id !== ''
                && Vehiculo::query()->whereKey($bloqueada->vehiculo_id)->exists()
            ) {
                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Ajuste Monto Orden de Pago']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $bloqueada->vehiculo_id,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => "Orden {$bloqueada->numero_orden} ({$bloqueada->concepto}): {$notaAjuste}",
                    'fecha_movimiento' => now(),
                ]);
            }
        });

        return back()->with(
            'success',
            sprintf('Monto de la orden %s actualizado correctamente a $%s.', $orden->numero_orden, number_format($nuevoMonto, 2)),
        );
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

                $idProveedorContable = $this->resolverProveedorContableParaOrden($bloqueada);
                $rutaAnterior = $bloqueada->ruta_comprobante_pago;
                $obsActual = trim((string) ($bloqueada->observaciones ?? ''));
                $obsNueva = trim((string) ($validated['observaciones'] ?? ''));
                $ahora = now();

                $datosActualizarOrden = [
                    'proveedor_id' => $idProveedorContable,
                    'estado' => OrdenPagoProveedor::ESTADO_PAGADO,
                    'fecha_pago' => $ahora,
                    'pagado_por' => $usuario->id,
                    'ruta_comprobante_pago' => $rutaNueva ?? $bloqueada->ruta_comprobante_pago,
                    'observaciones' => $obsNueva !== ''
                        ? ($obsActual !== '' ? $obsActual."\n".$obsNueva : $obsNueva)
                        : ($obsActual !== '' ? $obsActual : null),
                ];

                // Sincronizar asiento contable de la orden de pago como pagado (idempotente) con el proveedor independiente de la notaría y desglose IVA.
                // Las órdenes `impuestos_sri` liquidan pasivos de retenciones ya reflejados en la factura original (no duplican gasto facturado).
                if ($bloqueada->categoria_pago !== OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI) {
                    $asientoPrevio = AsientoContable::query()
                        ->where('referencia_tabla', 'ordenes_pago_proveedores')
                        ->where('referencia_id', $bloqueada->id)
                        ->first();

                    $sub0Input = $request->filled('subtotal_0') ? max(0.0, (float) $request->input('subtotal_0')) : 0.0;
                    $subIvaInput = $request->filled('subtotal_iva') ? max(0.0, (float) $request->input('subtotal_iva')) : 0.0;
                    $totalFacInput = $request->filled('total_factura') ? max(0.0, (float) $request->input('total_factura')) : 0.0;
                    $tieneDesgloseFactura = $sub0Input > 0 || $subIvaInput > 0 || $totalFacInput > 0 || $rutaFacturaNueva !== null;

                    $totalFacturaBase = $totalFacInput > 0 ? $totalFacInput : (float) $bloqueada->monto;
                    $nombreEmisor = $request->input('razon_social_emisor')
                        ?: ($bloqueada->notaria?->nombre ?? $bloqueada->proveedor?->nombre);
                    $datosOcrFactura = $this->parsearDatosOcr($request->input('datos_ocr_json'));
                    $datosOcrComprobante = $this->parsearDatosOcr($request->input('datos_ocr_comprobante'));

                    $asiento = app(ContabilidadService::class)->registrarDesdeModulo([
                        'tipo_movimiento' => 'egreso',
                        'origen_modulo' => 'Pago a Proveedores',
                        'referencia_tabla' => 'ordenes_pago_proveedores',
                        'referencia_id' => $bloqueada->id,
                        'id_vehiculo' => $bloqueada->vehiculo_id,
                        'id_proveedor' => $idProveedorContable,
                        'aplicar_retencion_proveedor_default' => $tieneDesgloseFactura,
                        'user_id' => $usuario->id,
                        'numero_factura' => $request->input('numero_factura') ?: $asientoPrevio?->numero_factura,
                        'clave_acceso_sri' => $request->input('clave_acceso_sri') ?: $asientoPrevio?->clave_acceso_sri,
                        'fecha_emision_factura' => $request->input('fecha_emision_factura')
                            ?: ($asientoPrevio?->fecha_emision_factura?->toDateString() ?? $ahora->toDateString()),
                        'ruc_emisor' => $request->input('ruc_emisor') ?: $asientoPrevio?->ruc_emisor,
                        'razon_social_emisor' => $nombreEmisor,
                        'subtotal_0' => $tieneDesgloseFactura ? $sub0Input : null,
                        'subtotal_iva' => $tieneDesgloseFactura ? $subIvaInput : null,
                        'porcentaje_iva' => $request->filled('porcentaje_iva') ? (float) $request->input('porcentaje_iva') : null,
                        'valor_iva' => $request->filled('valor_iva') ? (float) $request->input('valor_iva') : null,
                        'total_factura' => $totalFacturaBase,
                        'retencion_ir_id' => $request->filled('retencion_ir_id') ? (int) $request->input('retencion_ir_id') : null,
                        'retencion_iva_id' => $request->filled('retencion_iva_id') ? (int) $request->input('retencion_iva_id') : null,
                        'numero_comprobante' => $request->input('numero_comprobante') ?: null,
                        'fecha_hora_comprobante' => $request->input('fecha_comprobante') ?: $ahora->toDateTimeString(),
                        'nombre_pagador' => $request->input('nombre_pagador') ?: null,
                        'beneficiario' => $request->input('beneficiario') ?: $nombreEmisor,
                        'ruta_factura' => $rutaFacturaNueva ?? $asientoPrevio?->ruta_factura,
                        'ruta_comprobante' => $rutaNueva ?? $bloqueada->ruta_comprobante_pago,
                        'estado' => 'pagado',
                        'datos_ocr_json' => $datosOcrFactura ?? $datosOcrComprobante,
                    ]);

                    $datosActualizarOrden['asiento_contable_id'] = $asiento->id;
                    $datosActualizarOrden['subtotal'] = round((float) $asiento->subtotal_0 + (float) $asiento->subtotal_iva, 2);
                    $datosActualizarOrden['iva'] = round((float) $asiento->valor_iva, 2);
                    $datosActualizarOrden['retencion'] = round(
                        (float) $asiento->valor_retencion_ir + (float) $asiento->valor_retencion_iva,
                        2,
                    );
                    if ($tieneDesgloseFactura && (float) $asiento->total_neto_a_pagar > 0) {
                        if (Schema::hasColumn('ordenes_pago_proveedores', 'monto_referencia') && $bloqueada->monto_referencia === null) {
                            $datosActualizarOrden['monto_referencia'] = round((float) $bloqueada->monto, 2);
                        }
                        $datosActualizarOrden['monto'] = round((float) $asiento->total_neto_a_pagar, 2);
                    }

                    if ($request->boolean('actualizar_retencion_proveedor') && $idProveedorContable !== null) {
                        Proveedor::query()
                            ->where('id_proveedor', $idProveedorContable)
                            ->update([
                                'retencion_ir_id' => $request->filled('retencion_ir_id') ? (int) $request->input('retencion_ir_id') : null,
                                'retencion_iva_id' => $request->filled('retencion_iva_id') ? (int) $request->input('retencion_iva_id') : null,
                            ]);
                    }
                }

                $bloqueada->update($datosActualizarOrden);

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

        DB::transaction(function () use ($orden, $motivo, $usuario): void {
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

            $idProveedorContable = $this->resolverProveedorContableParaOrden($bloqueada);
            $obsActual = trim((string) ($bloqueada->observaciones ?? ''));
            $nota = sprintf('Anulada por %s (%s): %s', $usuario->name, now()->format('d/m/Y H:i'), $motivo);

            $bloqueada->update([
                'proveedor_id' => $idProveedorContable,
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
                'id_proveedor' => $idProveedorContable,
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

        $pagosIdsLote = $lote->pagos->pluck('id')->all();
        $asignacionesRaw = (Schema::hasTable('lote_pago_asignaciones') && $pagosIdsLote !== [])
            ? DB::table('lote_pago_asignaciones')
                ->whereIn('lote_pago_id', $pagosIdsLote)
                ->orderBy('id')
                ->get(['id', 'lote_pago_id', 'vehiculo_id', 'monto', 'created_at'])
            : collect();

        $asignacionesPorPago = $asignacionesRaw->groupBy('lote_pago_id');
        $pagosPorId = $lote->pagos->keyBy('id');

        $pagosPorVehiculo = [];
        $tieneCreditoPendientePorVehiculo = [];
        $historialPorVehiculo = [];

        foreach ($asignacionesRaw as $asig) {
            /** @var ?LotePagoProveedor $pagoAsig */
            $pagoAsig = $pagosPorId->get($asig->lote_pago_id);
            if ($pagoAsig === null) {
                continue;
            }
            $placa = (string) $asig->vehiculo_id;
            $montoAsig = round((float) $asig->monto, 2);

            if ($pagoAsig->estado === LotePagoProveedor::ESTADO_PAGADO) {
                $pagosPorVehiculo[$placa] = round(($pagosPorVehiculo[$placa] ?? 0.0) + $montoAsig, 2);
            } elseif ($pagoAsig->modalidad === 'credito_total') {
                $tieneCreditoPendientePorVehiculo[$placa] = true;
            }

            $historialPorVehiculo[$placa][] = [
                'pago_id' => $pagoAsig->id,
                'numero_cuota' => $pagoAsig->numero_cuota,
                'modalidad' => $pagoAsig->modalidad,
                'monto_asignado' => $montoAsig,
                'monto_pago_total' => round((float) $pagoAsig->monto, 2),
                'estado' => $pagoAsig->estado,
                'es_cuota_abierta' => (bool) ($pagoAsig->es_cuota_abierta ?? false),
                'fecha_vencimiento_texto' => $pagoAsig->fecha_vencimiento?->format('d/m/Y'),
                'fecha_pago_texto' => $pagoAsig->fecha_pago?->format('d/m/Y'),
                'numero_comprobante' => $pagoAsig->numero_comprobante,
                'comprobante_url' => (is_string($pagoAsig->ruta_comprobante) && $pagoAsig->ruta_comprobante !== '')
                    ? route('pagos-proveedores.lotes.cuotas.comprobante', [$lote->id, $pagoAsig->id])
                    : null,
                'registrado_por' => $pagoAsig->usuario?->name,
            ];
        }

        // Compatibilidad con pagos directos heredados sin filas en lote_pago_asignaciones
        $tienePagoLoteCompletoHeredadoSinAsignaciones = false;
        foreach ($lote->pagos as $pagoLote) {
            if ($asignacionesPorPago->has($pagoLote->id)) {
                continue;
            }
            if ($pagoLote->id_vehiculo !== null && $pagoLote->id_vehiculo !== '') {
                $placa = (string) $pagoLote->id_vehiculo;
                $montoPago = round((float) $pagoLote->monto, 2);
                if ($pagoLote->estado === LotePagoProveedor::ESTADO_PAGADO) {
                    $pagosPorVehiculo[$placa] = round(($pagosPorVehiculo[$placa] ?? 0.0) + $montoPago, 2);
                } elseif ($pagoLote->modalidad === 'credito_total') {
                    $tieneCreditoPendientePorVehiculo[$placa] = true;
                }

                $historialPorVehiculo[$placa][] = [
                    'pago_id' => $pagoLote->id,
                    'numero_cuota' => $pagoLote->numero_cuota,
                    'modalidad' => $pagoLote->modalidad,
                    'monto_asignado' => $montoPago,
                    'monto_pago_total' => $montoPago,
                    'estado' => $pagoLote->estado,
                    'es_cuota_abierta' => (bool) ($pagoLote->es_cuota_abierta ?? false),
                    'fecha_vencimiento_texto' => $pagoLote->fecha_vencimiento?->format('d/m/Y'),
                    'fecha_pago_texto' => $pagoLote->fecha_pago?->format('d/m/Y'),
                    'numero_comprobante' => $pagoLote->numero_comprobante,
                    'comprobante_url' => (is_string($pagoLote->ruta_comprobante) && $pagoLote->ruta_comprobante !== '')
                        ? route('pagos-proveedores.lotes.cuotas.comprobante', [$lote->id, $pagoLote->id])
                        : null,
                    'registrado_por' => $pagoLote->usuario?->name,
                ];
            } elseif ($pagoLote->estado === LotePagoProveedor::ESTADO_PAGADO) {
                $tienePagoLoteCompletoHeredadoSinAsignaciones = true;
            }
        }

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
        $totalCostoAdqLote = 0.0;
        $totalSubtotalLote = 0.0;
        $totalIvaLote = 0.0;
        $totalRetencionLote = 0.0;
        $totalFacturaLote = 0.0;
        $totalNetoLote = 0.0;
        $vehiculosConFactura = 0;

        $montoPagadoLote = $lote->pagos->isNotEmpty()
            ? round((float) $lote->pagos->where('estado', LotePagoProveedor::ESTADO_PAGADO)->sum('monto'), 2)
            : round((float) $lote->monto_pagado, 2);

        foreach ($lote->vehiculos as $veh) {
            $placasEnVehiculos[$veh->id_vehiculo] = true;
            $costo = round((float) ($veh->costo_adquisicion ?? 0), 2);
            $expAsociado = $expedientePorPlaca->get($veh->id_vehiculo);
            $asiento = ($expAsociado !== null ? ($asientosPorExp[$expAsociado->id] ?? null) : null)
                ?? ($asientosPorPlaca[$veh->id_vehiculo] ?? null);
            $desglose = $this->construirDesgloseFiscalVehiculo($asiento, $costo);
            $tieneFacturaSubida = (bool) ($desglose['tiene_factura_subida'] ?? false)
                || ($expAsociado !== null && is_string($expAsociado->ruta_factura) && trim($expAsociado->ruta_factura) !== '');
            if ($tieneFacturaSubida) {
                $vehiculosConFactura++;
            }

            $totalVehiculo = $desglose['total_neto'];
            $pagadoIndiv = round((float) ($pagosPorVehiculo[$veh->id_vehiculo] ?? 0), 2);

            $totalCostoAdqLote += $costo;
            $totalSubtotalLote += $desglose['subtotal'];
            $totalIvaLote += $desglose['iva'];
            $totalRetencionLote += $desglose['retencion'];
            $totalFacturaLote += $desglose['total_factura'];
            $totalNetoLote += $totalVehiculo;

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
                'total_neto' => $totalVehiculo,
                'numero_factura' => $desglose['numero_factura'],
                'tiene_factura_asiento' => $desglose['tiene_factura_asiento'],
                'tiene_factura_subida' => $tieneFacturaSubida,
                'monto_pagado' => $pagadoIndiv,
                'saldo_pendiente' => max(0.0, round($totalVehiculo - $pagadoIndiv, 2)),
                'estado_pago_proveedor' => $veh->estado_pago_proveedor ?: LoteProveedor::ESTADO_PENDIENTE,
                'tiene_credito_pendiente' => ! empty($tieneCreditoPendientePorVehiculo[$veh->id_vehiculo]),
                'historial_pagos' => array_values($historialPorVehiculo[$veh->id_vehiculo] ?? []),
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
            $tieneFacturaSubida = (bool) ($desglose['tiene_factura_subida'] ?? false)
                || (is_string($exp->ruta_factura) && trim($exp->ruta_factura) !== '');
            if ($tieneFacturaSubida) {
                $vehiculosConFactura++;
            }
            $totalVehiculo = $desglose['total_neto'];

            $totalCostoAdqLote += $costo;
            $totalSubtotalLote += $desglose['subtotal'];
            $totalIvaLote += $desglose['iva'];
            $totalRetencionLote += $desglose['retencion'];
            $totalFacturaLote += $desglose['total_factura'];
            $totalNetoLote += $totalVehiculo;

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
                'total_neto' => $totalVehiculo,
                'numero_factura' => $desglose['numero_factura'],
                'tiene_factura_asiento' => $desglose['tiene_factura_asiento'],
                'tiene_factura_subida' => $tieneFacturaSubida,
                'monto_pagado' => 0.0,
                'saldo_pendiente' => $totalVehiculo,
                'estado_pago_proveedor' => LoteProveedor::ESTADO_PENDIENTE,
                'tiene_credito_pendiente' => false,
                'historial_pagos' => [],
                'en_inventario' => false,
            ];
        }

        $totalLoteRedondeado = round($totalNetoLote, 2);
        $totalSaldoLote = max(0.0, round($totalLoteRedondeado - $montoPagadoLote, 2));
        if ($totalLoteRedondeado > 0 && $totalSaldoLote <= 0.01) {
            $totalSaldoLote = 0.0;
        }

        $estadoLoteDinamico = match (true) {
            $totalLoteRedondeado > 0 && $totalSaldoLote <= 0.01 => LoteProveedor::ESTADO_PAGADO,
            $montoPagadoLote > 0.009 => LoteProveedor::ESTADO_PARCIAL,
            default => LoteProveedor::ESTADO_PENDIENTE,
        };

        $loteTotalmentePagado = $estadoLoteDinamico === LoteProveedor::ESTADO_PAGADO;

        $vehiculosLote = array_map(static function (array $fila) use ($loteTotalmentePagado, $tienePagoLoteCompletoHeredadoSinAsignaciones): array {
            $totalVeh = round((float) $fila['total_neto'], 2);
            $pagado = round((float) $fila['monto_pagado'], 2);

            if ($pagado <= 0.0 && $loteTotalmentePagado && $tienePagoLoteCompletoHeredadoSinAsignaciones) {
                $pagado = $totalVeh;
            }
            if ($totalVeh > 0 && $pagado > $totalVeh) {
                $pagado = $totalVeh;
            }

            $saldo = max(0.0, round($totalVeh - $pagado, 2));
            if ($totalVeh > 0 && $saldo <= 0.01) {
                $saldo = 0.0;
            }

            $estadoPrevio = (string) ($fila['estado_pago_proveedor'] ?? LoteProveedor::ESTADO_PENDIENTE);
            if ($totalVeh > 0 && $saldo <= 0.01) {
                $estadoPago = LoteProveedor::ESTADO_PAGADO;
            } elseif ($pagado > 0.009) {
                $estadoPago = LoteProveedor::ESTADO_PARCIAL;
            } elseif (! empty($fila['tiene_credito_pendiente']) || $estadoPrevio === 'credito') {
                $estadoPago = 'credito';
            } else {
                $estadoPago = LoteProveedor::ESTADO_PENDIENTE;
            }

            $fila['monto_pagado'] = $pagado;
            $fila['saldo_pendiente'] = $saldo;
            $fila['estado_pago_proveedor'] = $estadoPago;

            return $fila;
        }, $vehiculosLote);

        $cuotasVencidas = 0;
        $cuotasProximas = 0;
        $cuotasPendientes = 0;

        $pagosFormateados = $lote->pagos->map(static function (LotePagoProveedor $p) use (
            $lote,
            $hoy,
            $limiteProximo,
            $asignacionesPorPago,
            &$cuotasVencidas,
            &$cuotasProximas,
            &$cuotasPendientes,
        ): array {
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

            $esCuotaAbierta = (bool) ($p->es_cuota_abierta ?? false)
                || ($p->estado !== LotePagoProveedor::ESTADO_PAGADO && $p->fecha_vencimiento === null);

            $estadoVisual = match (true) {
                $p->estado === LotePagoProveedor::ESTADO_PAGADO => 'pagado',
                $esVencido => 'vencido',
                $esProximo => 'proximo',
                $p->estado === LotePagoProveedor::ESTADO_PENDIENTE_SOLICITUD || $esCuotaAbierta => 'pendiente_solicitud',
                $p->estado === LotePagoProveedor::ESTADO_PARCIAL => 'parcial',
                default => 'pendiente',
            };

            $asigs = ($asignacionesPorPago->get($p->id) ?? collect())
                ->map(static fn (object $a): array => [
                    'vehiculo_id' => (string) $a->vehiculo_id,
                    'monto' => round((float) $a->monto, 2),
                ])
                ->values()
                ->all();
            $montoAsignado = round(array_sum(array_column($asigs, 'monto')), 2);
            $montoPago = round((float) $p->monto, 2);

            return [
                'id' => $p->id,
                'id_vehiculo' => $p->id_vehiculo,
                'modalidad' => $p->modalidad,
                'numero_cuota' => $p->numero_cuota,
                'monto' => $montoPago,
                'monto_asignado' => $montoAsignado,
                'monto_sin_asignar' => max(0.0, round($montoPago - $montoAsignado, 2)),
                'asignaciones' => $asigs,
                'es_cuota_abierta' => $esCuotaAbierta,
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

        $cuotasPendientesMonto = round(
            (float) $lote->pagos->where('estado', '!=', LotePagoProveedor::ESTADO_PAGADO)->sum('monto'),
            2,
        );

        $payload = [
            'lote' => [
                'id' => $lote->id,
                'numero_lote' => $lote->numero_lote,
                'id_proveedor' => $lote->id_proveedor,
                'proveedor_nombre' => $lote->proveedor?->nombre ?? 'Proveedor',
                'proveedor_ruc' => $lote->proveedor?->ruc_cedula ?? '',
                'fecha_lote' => $lote->fecha_lote?->format('Y-m-d'),
                'fecha_lote_texto' => $lote->fecha_lote?->format('d/m/Y'),
                'monto_total' => $totalLoteRedondeado,
                'total_costo_adq_lote' => round($totalCostoAdqLote, 2),
                'monto_pagado' => $montoPagadoLote,
                'saldo_pendiente' => $totalSaldoLote,
                'total_saldo_lote' => $totalSaldoLote,
                'cuotas_pendientes_monto' => $cuotasPendientesMonto,
                'saldo_sin_programar' => max(0.0, round($totalSaldoLote - $cuotasPendientesMonto, 2)),
                'total_subtotal_lote' => round($totalSubtotalLote, 2),
                'total_iva_lote' => round($totalIvaLote, 2),
                'total_retencion_lote' => round($totalRetencionLote, 2),
                'total_factura_lote' => round($totalFacturaLote, 2),
                'total_lote' => $totalLoteRedondeado,
                'vehiculos_con_factura' => $vehiculosConFactura,
                'tiene_alguna_factura' => $vehiculosConFactura > 0,
                'tiene_facturas_completas' => count($vehiculosLote) > 0 && $vehiculosConFactura === count($vehiculosLote),
                'estado' => $estadoLoteDinamico,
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

        // Flujo único: soporta 'pago' (abono/pago con comprobante y asignación manual) o 'cuota' (cuotas abiertas/con fecha)
        $tipoRegistroInput = strtolower(trim((string) $request->input('tipo_registro', '')));
        $modalidadRaw = strtolower(trim((string) $request->input('modalidad', LotePagoProveedor::MODALIDAD_UNIFICADO)));

        if ($tipoRegistroInput === '') {
            $tipoRegistro = ($modalidadRaw === 'credito_total' || (! $request->hasFile('comprobante') && is_array($request->input('cuotas'))))
                ? 'cuota'
                : 'pago';
        } else {
            $tipoRegistro = in_array($tipoRegistroInput, ['pago', 'cuota'], true) ? $tipoRegistroInput : 'pago';
        }

        $reglas = [
            'tipo_registro' => ['nullable', 'string', Rule::in(['pago', 'cuota'])],
            'modalidad' => ['nullable', 'string', Rule::in(LotePagoProveedor::MODALIDADES)],
            'id_vehiculo' => ['nullable', 'string', 'max:20'],
            'monto' => ['nullable', 'numeric', 'gt:0'],
            'fecha_comprobante' => ['nullable', 'date'],
            'nombre_pagador' => ['nullable', 'string', 'max:150'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'datos_ocr_comprobante' => ['nullable'],
            'asignaciones' => ['nullable', 'array'],
            'asignaciones.*.vehiculo_id' => ['required_with:asignaciones', 'string', 'max:20'],
            'asignaciones.*.monto' => ['required_with:asignaciones', 'numeric', 'gt:0'],
        ];

        if ($tipoRegistro === 'pago') {
            $reglas['comprobante'] = ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'];
            $reglas['monto'] = ['required', 'numeric', 'gt:0'];
        } else {
            $reglas['cuotas'] = ['required', 'array', 'min:1', 'max:60'];
            $reglas['cuotas.*.monto'] = ['required', 'numeric', 'min:0.01'];
            $reglas['cuotas.*.fecha_vencimiento'] = ['nullable', 'date'];
            $reglas['cuotas.*.es_cuota_abierta'] = ['nullable', 'boolean'];
        }

        $validated = $request->validate($reglas, [
            'comprobante.required' => 'Debes adjuntar el comprobante de pago en almacenamiento privado.',
            'monto.required' => 'Ingresa el monto real pagado.',
            'monto.gt' => 'El monto pagado debe ser mayor a $0.00.',
            'cuotas.required' => 'Define al menos una cuota o saldo pendiente con monto válido.',
            'asignaciones.*.monto.gt' => 'Cada monto asignado a un vehículo debe ser mayor a $0.00.',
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
        $mensajeExito = "Movimiento registrado correctamente en el lote {$lote->numero_lote}.";

        try {
            DB::transaction(function () use (
                $lote,
                $tipoRegistro,
                $validated,
                $rutaComprobante,
                $datosOcr,
                $fechaPago,
                $nombrePagador,
                $numComprobante,
                $usuario,
                &$mensajeExito,
            ): void {
                $loteBloqueado = LoteProveedor::query()
                    ->whereKey($lote->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $loteBloqueado->recalcularTotales();

                $saldoLoteDisponible = round((float) $loteBloqueado->saldo_pendiente, 2);
                if ($saldoLoteDisponible <= 0.01) {
                    throw ValidationException::withMessages([
                        'monto' => 'Este lote ya se encuentra pagado en su totalidad.',
                    ]);
                }

                $vehiculoObjetivo = null;
                if (! empty($validated['id_vehiculo'])) {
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

                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Pago Lote Proveedor']);
                $ahora = now();

                if ($tipoRegistro === 'pago') {
                    $montoPagado = round((float) $validated['monto'], 2);
                    if ($montoPagado > $saldoLoteDisponible + 0.01) {
                        throw ValidationException::withMessages([
                            'monto' => sprintf(
                                'El monto pagado ($%s) supera el saldo pendiente real del lote ($%s).',
                                number_format($montoPagado, 2),
                                number_format($saldoLoteDisponible, 2),
                            ),
                        ]);
                    }

                    $montoRegistrar = $montoPagado > $saldoLoteDisponible ? $saldoLoteDisponible : $montoPagado;
                    $asignacionesInput = is_array($validated['asignaciones'] ?? null) ? $validated['asignaciones'] : [];
                    if ($asignacionesInput === [] && $vehiculoObjetivo !== null) {
                        $asignacionesInput = [['vehiculo_id' => $vehiculoObjetivo->id_vehiculo, 'monto' => $montoRegistrar]];
                    }

                    $asignacionesValidadas = $this->validarYNormalizarAsignacionesLote(
                        $loteBloqueado,
                        $asignacionesInput,
                        $montoRegistrar,
                    );

                    $pagoCreado = LotePagoProveedor::query()->create([
                        'id_lote_proveedor' => $loteBloqueado->id,
                        'id_vehiculo' => null,
                        'modalidad' => LotePagoProveedor::MODALIDAD_UNIFICADO,
                        'numero_cuota' => (int) ($loteBloqueado->pagos()->max('numero_cuota') ?? 0) + 1,
                        'monto' => $montoRegistrar,
                        'es_cuota_abierta' => false,
                        'fecha_pago' => $fechaPago,
                        'nombre_pagador' => $nombrePagador,
                        'numero_comprobante' => $numComprobante,
                        'ruta_comprobante' => $rutaComprobante,
                        'estado' => LotePagoProveedor::ESTADO_PAGADO,
                        'user_id' => $usuario->id,
                        'datos_ocr_json' => $datosOcr,
                    ]);

                    $this->persistirAsignacionesPagoLote($pagoCreado, $asignacionesValidadas);
                    $loteBloqueado->recalcularTotales();
                    $this->sincronizarPagoLoteContable($loteBloqueado, $pagoCreado, $asignacionesValidadas);
                    $this->registrarKardexAsignacionesPago(
                        $loteBloqueado,
                        $pagoCreado,
                        $asignacionesValidadas,
                        $tipoMov,
                        $usuario,
                        $ahora,
                    );

                    $mensajeExito = sprintf(
                        'Pago de $%s registrado correctamente en el lote %s (%d vehículo(s) asignado(s)).',
                        number_format($montoRegistrar, 2),
                        $loteBloqueado->numero_lote,
                        count($asignacionesValidadas),
                    );
                } else {
                    $cuotasInput = $validated['cuotas'];
                    $sumaCuotas = round(
                        array_sum(array_map(static fn (array $c): float => (float) $c['monto'], $cuotasInput)),
                        2,
                    );
                    if ($sumaCuotas > $saldoLoteDisponible + 0.01) {
                        throw ValidationException::withMessages([
                            'cuotas' => sprintf(
                                'La suma de las cuotas ($%s) supera el saldo pendiente del lote ($%s).',
                                number_format($sumaCuotas, 2),
                                number_format($saldoLoteDisponible, 2),
                            ),
                        ]);
                    }

                    $cuotaBaseNum = (int) ($loteBloqueado->pagos()->max('numero_cuota') ?? 0);

                    foreach (array_values($cuotasInput) as $idx => $filaCuota) {
                        $esAbierta = ! empty($filaCuota['es_cuota_abierta'])
                            || empty($filaCuota['fecha_vencimiento']);
                        $fechaVencCuota = $esAbierta ? null : (string) $filaCuota['fecha_vencimiento'];
                        $estadoCuota = $esAbierta
                            ? LotePagoProveedor::ESTADO_PENDIENTE_SOLICITUD
                            : LotePagoProveedor::ESTADO_PENDIENTE;
                        $montoCuota = round((float) $filaCuota['monto'], 2);

                        $cuotaCreada = LotePagoProveedor::query()->create([
                            'id_lote_proveedor' => $loteBloqueado->id,
                            'id_vehiculo' => $vehiculoObjetivo?->id_vehiculo,
                            'modalidad' => LotePagoProveedor::MODALIDAD_UNIFICADO,
                            'numero_cuota' => $cuotaBaseNum + $idx + 1,
                            'monto' => $montoCuota,
                            'fecha_vencimiento' => $fechaVencCuota,
                            'es_cuota_abierta' => $esAbierta,
                            'estado' => $estadoCuota,
                            'user_id' => $usuario->id,
                        ]);

                        if ($vehiculoObjetivo !== null && Schema::hasTable('lote_pago_asignaciones')) {
                            DB::table('lote_pago_asignaciones')->insert([
                                'lote_pago_id' => $cuotaCreada->id,
                                'vehiculo_id' => $vehiculoObjetivo->id_vehiculo,
                                'monto' => $montoCuota,
                                'created_at' => $ahora,
                                'updated_at' => $ahora,
                            ]);
                        }

                        $this->sincronizarPagoLoteContable($loteBloqueado, $cuotaCreada, []);
                    }

                    if ($vehiculoObjetivo !== null) {
                        Movimientos_vehiculo::create([
                            'id_vehiculo' => $vehiculoObjetivo->id_vehiculo,
                            'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                            'id_usuario' => $usuario->id,
                            'descripcion' => sprintf(
                                'Cuota / saldo pendiente registrado en lote %s (%d cuota(s) por $%s).',
                                $loteBloqueado->numero_lote,
                                count($cuotasInput),
                                number_format($sumaCuotas, 2),
                            ),
                            'fecha_movimiento' => $ahora,
                        ]);
                    }

                    $loteBloqueado->recalcularTotales();

                    $mensajeExito = sprintf(
                        'Se registraron %d cuota(s) pendiente(s) por $%s en el lote %s.',
                        count($cuotasInput),
                        number_format($sumaCuotas, 2),
                        $loteBloqueado->numero_lote,
                    );
                }
            });
        } catch (Throwable $exception) {
            if ($rutaComprobante !== null) {
                Storage::disk('local')->delete($rutaComprobante);
            }
            throw $exception;
        }

        return back()->with('success', $mensajeExito);
    }

    public function saldarCuotaLote(Request $request, LoteProveedor $lote, LotePagoProveedor $pago): RedirectResponse
    {
        $this->asegurarAcceso($request->user());
        abort_unless((int) $pago->id_lote_proveedor === (int) $lote->id, 404);

        $validated = $request->validate([
            'monto' => ['nullable', 'numeric', 'gt:0'],
            'comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'fecha_comprobante' => ['nullable', 'date'],
            'nombre_pagador' => ['nullable', 'string', 'max:150'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'datos_ocr_comprobante' => ['nullable'],
            'asignaciones' => ['nullable', 'array'],
            'asignaciones.*.vehiculo_id' => ['required_with:asignaciones', 'string', 'max:20'],
            'asignaciones.*.monto' => ['required_with:asignaciones', 'numeric', 'gt:0'],
        ], [
            'comprobante.required' => 'Debes adjuntar el comprobante de pago para saldar la cuota.',
            'monto.gt' => 'El monto pagado debe ser mayor a $0.00.',
            'asignaciones.*.monto.gt' => 'Cada monto asignado a un vehículo debe ser mayor a $0.00.',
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

                $saldoCuota = round((float) $pagoBloqueado->monto, 2);
                $saldoLoteReal = round((float) $loteBloqueado->saldo_pendiente, 2);
                $saldoMaximoPermitido = $saldoLoteReal > 0 ? min($saldoCuota, $saldoLoteReal) : $saldoCuota;
                $tieneMonto = array_key_exists('monto', $validated) && $validated['monto'] !== null && $validated['monto'] !== '';
                $montoPagado = $tieneMonto ? round((float) $validated['monto'], 2) : $saldoCuota;

                if ($montoPagado <= 0) {
                    throw ValidationException::withMessages([
                        'monto' => 'El monto pagado debe ser mayor a $0.00.',
                    ]);
                }
                if ($montoPagado > $saldoMaximoPermitido + 0.01) {
                    throw ValidationException::withMessages([
                        'monto' => sprintf(
                            'El monto pagado ($%s) supera el saldo pendiente real a pagar ($%s).',
                            number_format($montoPagado, 2),
                            number_format($saldoMaximoPermitido, 2),
                        ),
                    ]);
                }

                $montoRegistrar = $montoPagado > $saldoMaximoPermitido ? $saldoMaximoPermitido : $montoPagado;
                $remanenteCuota = max(0.0, round($saldoCuota - $montoRegistrar, 2));

                $asignacionesOrigenCuota = $pagoBloqueado->id_vehiculo !== null
                    ? [['vehiculo_id' => $pagoBloqueado->id_vehiculo, 'monto' => $montoRegistrar]]
                    : (is_array($validated['asignaciones'] ?? null) ? $validated['asignaciones'] : []);

                $asignacionesValidadas = $this->validarYNormalizarAsignacionesLote(
                    $loteBloqueado,
                    $asignacionesOrigenCuota,
                    $montoRegistrar,
                );

                $pagoBloqueado->update([
                    'monto' => $montoRegistrar,
                    'estado' => LotePagoProveedor::ESTADO_PAGADO,
                    'fecha_pago' => $fechaPago,
                    'nombre_pagador' => $nombrePagador,
                    'numero_comprobante' => $numComprobante,
                    'ruta_comprobante' => $rutaComprobante,
                    'datos_ocr_json' => $datosOcr,
                    'user_id' => $usuario->id,
                ]);

                if (Schema::hasTable('lote_pago_asignaciones')) {
                    DB::table('lote_pago_asignaciones')
                        ->where('lote_pago_id', $pagoBloqueado->id)
                        ->delete();
                }
                $this->persistirAsignacionesPagoLote($pagoBloqueado, $asignacionesValidadas);

                if ($remanenteCuota > 0.01) {
                    $esCuotaAbiertaRem = (bool) ($pagoBloqueado->es_cuota_abierta ?? false)
                        || $pagoBloqueado->fecha_vencimiento === null;
                    $cuotaRemanente = LotePagoProveedor::query()->create([
                        'id_lote_proveedor' => $loteBloqueado->id,
                        'id_vehiculo' => $pagoBloqueado->id_vehiculo,
                        'modalidad' => $pagoBloqueado->modalidad,
                        'numero_cuota' => $pagoBloqueado->numero_cuota,
                        'monto' => $remanenteCuota,
                        'fecha_vencimiento' => $pagoBloqueado->fecha_vencimiento,
                        'es_cuota_abierta' => $esCuotaAbiertaRem,
                        'estado' => $esCuotaAbiertaRem
                            ? LotePagoProveedor::ESTADO_PENDIENTE_SOLICITUD
                            : LotePagoProveedor::ESTADO_PARCIAL,
                        'user_id' => $usuario->id,
                    ]);

                    if ($pagoBloqueado->id_vehiculo !== null && Schema::hasTable('lote_pago_asignaciones')) {
                        DB::table('lote_pago_asignaciones')->insert([
                            'lote_pago_id' => $cuotaRemanente->id,
                            'vehiculo_id' => $pagoBloqueado->id_vehiculo,
                            'monto' => $remanenteCuota,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }

                $loteBloqueado->recalcularTotales();
                $this->sincronizarPagoLoteContable($loteBloqueado, $pagoBloqueado->fresh(), $asignacionesValidadas);

                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Pago Cuota Lote Proveedor']);
                $this->registrarKardexAsignacionesPago(
                    $loteBloqueado,
                    $pagoBloqueado,
                    $asignacionesValidadas,
                    $tipoMov,
                    $usuario,
                    now(),
                );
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
                'expedientes' => static fn ($q) => $q->where('estado_revision', '!=', 'rechazada')->select(['id', 'placa', 'id_lote_proveedor', 'datos_ingreso', 'ruta_factura']),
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
            $vehiculosConFactura = 0;

            $expPorPlaca = $lote->expedientes->keyBy(static fn ($e): string => (string) $e->placa);
            $placasProcesadas = [];

            foreach ($lote->vehiculos as $veh) {
                $placasProcesadas[$veh->id_vehiculo] = true;
                $costo = round((float) ($veh->costo_adquisicion ?? 0), 2);
                $expAsoc = $expPorPlaca->get($veh->id_vehiculo);
                $asiento = ($expAsoc !== null ? ($asientosPorExpGlobal[$expAsoc->id] ?? null) : null)
                    ?? ($asientosPorPlacaGlobal[$veh->id_vehiculo] ?? null);
                $desglose = $this->construirDesgloseFiscalVehiculo($asiento, $costo);
                $tieneFacturaSubida = (bool) ($desglose['tiene_factura_subida'] ?? false)
                    || ($expAsoc !== null && is_string($expAsoc->ruta_factura) && trim($expAsoc->ruta_factura) !== '');
                if ($tieneFacturaSubida) {
                    $vehiculosConFactura++;
                }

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
                $tieneFacturaSubida = (bool) ($desglose['tiene_factura_subida'] ?? false)
                    || (is_string($exp->ruta_factura) && trim($exp->ruta_factura) !== '');
                if ($tieneFacturaSubida) {
                    $vehiculosConFactura++;
                }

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

            $totalLoteRedondeado = round($totalNetoLote, 2);
            $montoPagadoLote = $lote->pagos->isNotEmpty()
                ? round((float) $lote->pagos->where('estado', LotePagoProveedor::ESTADO_PAGADO)->sum('monto'), 2)
                : round((float) $lote->monto_pagado, 2);
            $saldoPendienteDinamico = max(0.0, round($totalLoteRedondeado - $montoPagadoLote, 2));
            if ($totalLoteRedondeado > 0 && $saldoPendienteDinamico <= 0.01) {
                $saldoPendienteDinamico = 0.0;
            }
            $estadoDinamico = match (true) {
                $totalLoteRedondeado > 0 && $saldoPendienteDinamico <= 0.01 => LoteProveedor::ESTADO_PAGADO,
                $montoPagadoLote > 0.009 => LoteProveedor::ESTADO_PARCIAL,
                default => LoteProveedor::ESTADO_PENDIENTE,
            };

            return [
                'id' => $lote->id,
                'numero_lote' => $lote->numero_lote,
                'id_proveedor' => $lote->id_proveedor,
                'proveedor_nombre' => $lote->proveedor?->nombre ?? 'Proveedor',
                'fecha_lote' => $lote->fecha_lote?->format('Y-m-d'),
                'fecha_lote_texto' => $lote->fecha_lote?->format('d/m/Y'),
                'vehiculos_count' => $placasUnicas,
                'monto_total' => $totalLoteRedondeado,
                'monto_pagado' => $montoPagadoLote,
                'saldo_pendiente' => $saldoPendienteDinamico,
                'total_saldo_lote' => $saldoPendienteDinamico,
                'total_subtotal_lote' => round($totalSubtotalLote, 2),
                'total_iva_lote' => round($totalIvaLote, 2),
                'total_retencion_lote' => round($totalRetencionLote, 2),
                'total_factura_lote' => round($totalFacturaLote, 2),
                'total_lote' => $totalLoteRedondeado,
                'vehiculos_con_factura' => $vehiculosConFactura,
                'tiene_alguna_factura' => $vehiculosConFactura > 0,
                'tiene_facturas_completas' => $placasUnicas > 0 && $vehiculosConFactura === $placasUnicas,
                'estado' => $estadoDinamico,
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
        $expId = ValidacionDocumento::query()
            ->where('id_lote_proveedor', $lote->id)
            ->where('placa', $vehiculo->id_vehiculo)
            ->where('estado_revision', '!=', 'rechazada')
            ->value('id');

        [$asientosPorExp, $asientosPorPlaca] = $this->cargarAsientosFacturasParaLote(
            [$vehiculo->id_vehiculo],
            $expId !== null ? [(int) $expId] : [],
        );

        $asiento = ($expId !== null ? ($asientosPorExp[(int) $expId] ?? null) : null)
            ?? ($asientosPorPlaca[$vehiculo->id_vehiculo] ?? null);

        $desglose = $this->construirDesgloseFiscalVehiculo($asiento, $costo);
        $totalVehiculo = $desglose['total_neto'];

        $pagadoAsignaciones = 0.0;
        $pagosIdsConAsignacion = [];
        if (Schema::hasTable('lote_pago_asignaciones')) {
            $filasAsig = DB::table('lote_pago_asignaciones as lpa')
                ->join('lote_pagos_proveedores as lpp', 'lpp.id', '=', 'lpa.lote_pago_id')
                ->where('lpp.id_lote_proveedor', $lote->id)
                ->where('lpp.estado', LotePagoProveedor::ESTADO_PAGADO)
                ->where('lpa.vehiculo_id', $vehiculo->id_vehiculo)
                ->get(['lpa.lote_pago_id', 'lpa.monto']);

            foreach ($filasAsig as $fila) {
                $pagadoAsignaciones = round($pagadoAsignaciones + (float) $fila->monto, 2);
                $pagosIdsConAsignacion[] = (int) $fila->lote_pago_id;
            }
        }

        $pagadoDirectoHeredado = round((float) LotePagoProveedor::query()
            ->where('id_lote_proveedor', $lote->id)
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->where('estado', LotePagoProveedor::ESTADO_PAGADO)
            ->when($pagosIdsConAsignacion !== [], static fn ($q) => $q->whereNotIn('id', $pagosIdsConAsignacion))
            ->sum('monto'), 2);

        $pagadoVeh = round($pagadoAsignaciones + $pagadoDirectoHeredado, 2);
        $saldo = max(0.0, round($totalVehiculo - $pagadoVeh, 2));

        return $totalVehiculo > 0 && $saldo <= 0.01 ? 0.0 : $saldo;
    }

    /**
     * Valida y normaliza asignaciones manuales por vehículo para un pago de lote.
     * Exige monto > 0, monto <= saldo_pendiente_vehiculo y sum(asignaciones) <= monto_pago (tolerancia 0.01).
     *
     * @param  array<int, array<string, mixed>>  $asignacionesRaw
     * @return list<array{vehiculo: Vehiculo, vehiculo_id: string, monto: float, saldo_previo: float}>
     */
    private function validarYNormalizarAsignacionesLote(
        LoteProveedor $lote,
        array $asignacionesRaw,
        float $montoPago,
    ): array {
        if ($asignacionesRaw === []) {
            return [];
        }

        $montosPorPlaca = [];
        foreach ($asignacionesRaw as $fila) {
            $placa = strtoupper(trim((string) ($fila['vehiculo_id'] ?? '')));
            $monto = round((float) ($fila['monto'] ?? 0), 2);
            if ($placa === '') {
                continue;
            }
            if ($monto <= 0) {
                throw ValidationException::withMessages([
                    'asignaciones' => "El monto asignado a {$placa} debe ser mayor a \$0.00.",
                ]);
            }
            $montosPorPlaca[$placa] = round(($montosPorPlaca[$placa] ?? 0.0) + $monto, 2);
        }

        if ($montosPorPlaca === []) {
            return [];
        }

        $vehiculos = Vehiculo::query()
            ->where('id_lote_proveedor', $lote->id)
            ->whereIn('id_vehiculo', array_keys($montosPorPlaca))
            ->lockForUpdate()
            ->get()
            ->keyBy('id_vehiculo');

        $sumaAsignada = 0.0;
        $validadas = [];

        foreach ($montosPorPlaca as $placa => $monto) {
            /** @var ?Vehiculo $veh */
            $veh = $vehiculos->get($placa);
            if ($veh === null) {
                throw ValidationException::withMessages([
                    'asignaciones' => "El vehículo {$placa} no pertenece a este lote o aún no ingresa a inventario.",
                ]);
            }

            $saldoVeh = $this->saldoPendienteVehiculoEnLote($lote, $veh);
            if ($saldoVeh <= 0.01) {
                throw ValidationException::withMessages([
                    'asignaciones' => "El vehículo {$placa} ya no tiene saldo pendiente por asignar.",
                ]);
            }
            if ($monto > $saldoVeh + 0.01) {
                throw ValidationException::withMessages([
                    'asignaciones' => sprintf(
                        'El monto asignado a %s ($%s) supera su saldo pendiente ($%s).',
                        $placa,
                        number_format($monto, 2),
                        number_format($saldoVeh, 2),
                    ),
                ]);
            }

            $montoAjustado = $monto > $saldoVeh ? $saldoVeh : $monto;
            $sumaAsignada = round($sumaAsignada + $montoAjustado, 2);

            $validadas[] = [
                'vehiculo' => $veh,
                'vehiculo_id' => $veh->id_vehiculo,
                'monto' => $montoAjustado,
                'saldo_previo' => $saldoVeh,
            ];
        }

        if ($sumaAsignada > $montoPago + 0.01) {
            throw ValidationException::withMessages([
                'asignaciones' => sprintf(
                    'La suma asignada ($%s) supera el monto del pago ($%s).',
                    number_format($sumaAsignada, 2),
                    number_format($montoPago, 2),
                ),
            ]);
        }

        return $validadas;
    }

    /**
     * @param  list<array{vehiculo: Vehiculo, vehiculo_id: string, monto: float, saldo_previo: float}>  $asignaciones
     */
    private function persistirAsignacionesPagoLote(LotePagoProveedor $pago, array $asignaciones): void
    {
        if (! Schema::hasTable('lote_pago_asignaciones') || $asignaciones === []) {
            return;
        }

        $ahora = now();
        $filas = [];
        foreach ($asignaciones as $item) {
            $filas[] = [
                'lote_pago_id' => $pago->id,
                'vehiculo_id' => $item['vehiculo_id'],
                'monto' => round((float) $item['monto'], 2),
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ];
        }

        DB::table('lote_pago_asignaciones')->insert($filas);
    }

    /**
     * Registra en `movimientos_vehiculos` (Kardex) únicamente los vehículos asignados manualmente en el pago.
     *
     * @param  list<array{vehiculo: Vehiculo, vehiculo_id: string, monto: float, saldo_previo: float}>  $asignaciones
     */
    private function registrarKardexAsignacionesPago(
        LoteProveedor $lote,
        LotePagoProveedor $pago,
        array $asignaciones,
        Tipo_movimiento $tipoMov,
        User $usuario,
        Carbon $ahora,
    ): void {
        if ($asignaciones === []) {
            return;
        }

        foreach ($asignaciones as $item) {
            $placa = $item['vehiculo_id'];
            $montoAsignado = round((float) $item['monto'], 2);
            $saldoRestante = max(0.0, round((float) $item['saldo_previo'] - $montoAsignado, 2));
            if ($saldoRestante <= 0.01) {
                $saldoRestante = 0.0;
            }
            $estadoTexto = $saldoRestante <= 0.01 ? 'Saldado' : 'Parcial';

            Movimientos_vehiculo::create([
                'id_vehiculo' => $placa,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => sprintf(
                    'Pago lote %s (Pago #%d): asignación manual de $%s por %s · Saldo unidad: $%s (%s).',
                    $lote->numero_lote,
                    $pago->id,
                    number_format($montoAsignado, 2),
                    $usuario->name,
                    number_format($saldoRestante, 2),
                    $estadoTexto,
                ),
                'fecha_movimiento' => $ahora,
            ]);
        }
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

    /**
     * @param  list<array{vehiculo: Vehiculo, vehiculo_id: string, monto: float, saldo_previo: float}>  $asignaciones
     */
    private function sincronizarPagoLoteContable(
        LoteProveedor $lote,
        LotePagoProveedor $pago,
        array $asignaciones = [],
    ): void {
        if (! Schema::hasTable('asientos_contables')) {
            return;
        }

        $esPagado = $pago->estado === LotePagoProveedor::ESTADO_PAGADO;
        $loteActualizado = $lote->fresh(['vehiculos:id_vehiculo,id_lote_proveedor,estado_pago_proveedor', 'expedientes:id,placa,id_lote_proveedor']) ?? $lote;
        $vehiculosPorPlaca = $loteActualizado->vehiculos->keyBy('id_vehiculo');

        // Actualizar únicamente los asientos de factura (`validacion_documentos`) de los vehículos explícitamente asignados (o del lote completo si quedó 100% pagado sin asignaciones)
        $placasAsignadas = array_values(array_unique(array_filter(array_map(
            static fn (array $a): string => (string) ($a['vehiculo_id'] ?? ''),
            $asignaciones,
        ))));

        if ($placasAsignadas !== []) {
            $placasObjetivo = $placasAsignadas;
        } elseif ($pago->id_vehiculo !== null && $pago->id_vehiculo !== '') {
            $placasObjetivo = [$pago->id_vehiculo];
        } elseif ($loteActualizado->estado === LoteProveedor::ESTADO_PAGADO) {
            $placasObjetivo = $loteActualizado->vehiculos->pluck('id_vehiculo')
                ->merge($loteActualizado->expedientes->pluck('placa'))
                ->filter()
                ->unique()
                ->values()
                ->all();
        } else {
            $placasObjetivo = [];
        }

        $asientosFacturaActualizados = 0;
        if ($placasObjetivo !== []) {
            $asientosFactura = AsientoContable::query()
                ->where('referencia_tabla', 'validacion_documentos')
                ->whereIn('id_vehiculo', $placasObjetivo)
                ->where('estado', '!=', AsientoContable::ESTADO_ANULADO)
                ->get();

            foreach ($asientosFactura as $asientoFactura) {
                $asientosFacturaActualizados++;
                $vehEstado = $vehiculosPorPlaca->get($asientoFactura->id_vehiculo)?->estado_pago_proveedor;
                $estadoDestino = match (true) {
                    $loteActualizado->estado === LoteProveedor::ESTADO_PAGADO || $vehEstado === LoteProveedor::ESTADO_PAGADO => AsientoContable::ESTADO_PAGADO,
                    $esPagado || $vehEstado === LoteProveedor::ESTADO_PARCIAL => AsientoContable::ESTADO_PARCIAL,
                    default => $asientoFactura->estado,
                };

                $cambios = ['estado' => $estadoDestino];
                if ($esPagado) {
                    if ($pago->numero_comprobante) {
                        $cambios['numero_comprobante'] = $pago->numero_comprobante;
                    }
                    if ($pago->fecha_pago) {
                        $cambios['fecha_hora_comprobante'] = $pago->fecha_pago->toDateString();
                    }
                    if ($pago->nombre_pagador) {
                        $cambios['nombre_pagador'] = $pago->nombre_pagador;
                    }
                    if ($pago->ruta_comprobante) {
                        $cambios['ruta_comprobante'] = $pago->ruta_comprobante;
                    }
                }
                $asientoFactura->update($cambios);
            }
        }

        // Solo si no existía asiento previo de factura (vehículos ingresados sin factura), registrar el asiento del pago de lote sin duplicar órdenes en ordenes_pago_proveedores
        if ($asientosFacturaActualizados === 0) {
            app(ContabilidadService::class)->registrarDesdeModulo([
                'tipo_movimiento' => $esPagado ? 'egreso' : 'cxp',
                'origen_modulo' => 'Lote Proveedor',
                'referencia_tabla' => 'lote_pagos_proveedores',
                'referencia_id' => $pago->id,
                'id_vehiculo' => $pago->id_vehiculo,
                'id_proveedor' => $lote->id_proveedor,
                'aplicar_retencion_proveedor_default' => false,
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
        return LoteProveedor::cargarAsientosFacturasPorPlacasYExpedientes($placas, $expedienteIds);
    }

    /**
     * Paga en un solo lote múltiples órdenes pendientes pertenecientes a la misma notaría,
     * permitiendo aplicar el saldo a favor (anticipos) registrado para esa notaría.
     */
    public function pagarLoteNotaria(Request $request): RedirectResponse
    {
        $this->asegurarAcceso($request->user());

        $validated = $request->validate([
            'orden_ids' => ['required', 'array', 'min:1'],
            'orden_ids.*' => ['integer', 'distinct', 'exists:ordenes_pago_proveedores,id'],
            'aplicar_anticipo' => ['nullable', 'boolean'],
            'comprobante_pago' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'archivo_factura' => ['nullable', 'file', 'extensions:pdf,jpg,jpeg,png,webp', 'max:10240'],
            'fecha_comprobante' => ['nullable', 'date'],
            'nombre_pagador' => ['nullable', 'string', 'max:150'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'datos_ocr_comprobante' => ['nullable'],
            'datos_ocr_json' => ['nullable'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ], [
            'orden_ids.required' => 'Selecciona al menos una orden pendiente de la notaría.',
            'orden_ids.min' => 'Selecciona al menos una orden pendiente de la notaría.',
        ]);

        $ordenIds = array_values(array_unique(array_map('intval', $validated['orden_ids'])));
        $aplicarAnticipo = $request->boolean('aplicar_anticipo');
        $usuario = $request->user();
        $rutaNueva = null;
        $rutaFacturaNueva = null;
        $resumenResultado = '';

        try {
            DB::transaction(function () use (
                $request,
                $ordenIds,
                $aplicarAnticipo,
                $validated,
                $usuario,
                &$rutaNueva,
                &$rutaFacturaNueva,
                &$resumenResultado,
            ): void {
                $ordenes = OrdenPagoProveedor::query()
                    ->with('notaria')
                    ->whereIn('id', $ordenIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($ordenes->count() !== count($ordenIds)) {
                    throw ValidationException::withMessages([
                        'orden_ids' => 'Algunas órdenes seleccionadas ya no existen.',
                    ]);
                }

                $notariaIds = $ordenes->pluck('notaria_id')->filter()->unique()->values();
                if ($notariaIds->count() !== 1 || $ordenes->contains(static fn (OrdenPagoProveedor $o): bool => $o->notaria_id === null)) {
                    throw ValidationException::withMessages([
                        'orden_ids' => 'Todas las órdenes seleccionadas deben pertenecer a la misma notaría.',
                    ]);
                }

                if ($ordenes->contains(static fn (OrdenPagoProveedor $o): bool => $o->estado !== OrdenPagoProveedor::ESTADO_PENDIENTE)) {
                    throw ValidationException::withMessages([
                        'orden_ids' => 'Solo se pueden agrupar y pagar órdenes en estado pendiente.',
                    ]);
                }

                $notariaId = (int) $notariaIds->first();
                $notaria = $ordenes->first()?->notaria ?? Notaria::query()->find($notariaId);
                $proveedorNotariaId = $notaria?->asegurarProveedorIndependiente();
                $sumaOrdenesOriginal = round((float) $ordenes->sum('monto'), 2);

                $archivoFactura = $request->file('archivo_factura');
                if ($archivoFactura !== null) {
                    $rutaFacturaNueva = $archivoFactura->store("pagos-proveedores/lotes-notaria/{$notariaId}/facturas", 'local');
                    if (! is_string($rutaFacturaNueva)) {
                        throw new RuntimeException('No se pudo almacenar la factura del lote de notaría en almacenamiento privado.');
                    }
                }

                $sub0Input = $request->filled('subtotal_0') ? max(0.0, (float) $request->input('subtotal_0')) : 0.0;
                $subIvaInput = $request->filled('subtotal_iva') ? max(0.0, (float) $request->input('subtotal_iva')) : 0.0;
                $totalFacInput = $request->filled('total_factura') ? max(0.0, (float) $request->input('total_factura')) : 0.0;
                $tieneDesgloseFactura = $sub0Input > 0 || $subIvaInput > 0 || $totalFacInput > 0 || $rutaFacturaNueva !== null;

                $retIrId = $request->filled('retencion_ir_id') ? (int) $request->input('retencion_ir_id') : null;
                $retIvaId = $request->filled('retencion_iva_id') ? (int) $request->input('retencion_iva_id') : null;
                if ($tieneDesgloseFactura && $proveedorNotariaId !== null && ($retIrId === null || $retIvaId === null)) {
                    $provNot = Proveedor::query()->find($proveedorNotariaId, ['id_proveedor', 'retencion_ir_id', 'retencion_iva_id']);
                    if ($provNot !== null) {
                        if ($retIrId === null && $provNot->retencion_ir_id !== null) {
                            $retIrId = (int) $provNot->retencion_ir_id;
                        }
                        if ($retIvaId === null && $provNot->retencion_iva_id !== null) {
                            $retIvaId = (int) $provNot->retencion_iva_id;
                        }
                    }
                }

                $contabilidadSvc = app(ContabilidadService::class);
                $calculoGlobal = $contabilidadSvc->calcularTotalesYRetenciones([
                    'subtotal_0' => $tieneDesgloseFactura ? $sub0Input : $sumaOrdenesOriginal,
                    'subtotal_iva' => $tieneDesgloseFactura ? $subIvaInput : 0.0,
                    'porcentaje_iva' => $request->filled('porcentaje_iva')
                        ? (float) $request->input('porcentaje_iva')
                        : $contabilidadSvc->obtenerIvaVigente(),
                    'valor_iva' => $request->filled('valor_iva') ? (float) $request->input('valor_iva') : null,
                    'total_factura' => $totalFacInput > 0 ? $totalFacInput : $sumaOrdenesOriginal,
                    'retencion_ir_id' => $tieneDesgloseFactura ? $retIrId : null,
                    'retencion_iva_id' => $tieneDesgloseFactura ? $retIvaId : null,
                ]);

                $totalLoteNotaria = $tieneDesgloseFactura && $calculoGlobal['total_neto_a_pagar'] > 0
                    ? $calculoGlobal['total_neto_a_pagar']
                    : $sumaOrdenesOriginal;

                $anticipoAplicado = 0.0;

                if ($aplicarAnticipo && $proveedorNotariaId !== null && Schema::hasTable('proveedor_anticipos_favor')) {
                    $restantePorCubrir = $totalLoteNotaria;
                    $anticiposDisponibles = DB::table('proveedor_anticipos_favor')
                        ->where('proveedor_id', $proveedorNotariaId)
                        ->where('saldo_disponible', '>', 0)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    foreach ($anticiposDisponibles as $ant) {
                        if ($restantePorCubrir <= 0.009) {
                            break;
                        }
                        $disp = round((float) $ant->saldo_disponible, 2);
                        $usar = min($disp, $restantePorCubrir);
                        $nuevoSaldo = max(0.0, round($disp - $usar, 2));

                        DB::table('proveedor_anticipos_favor')
                            ->where('id', $ant->id)
                            ->update([
                                'saldo_disponible' => $nuevoSaldo,
                                'updated_at' => now(),
                            ]);

                        $anticipoAplicado = round($anticipoAplicado + $usar, 2);
                        $restantePorCubrir = max(0.0, round($restantePorCubrir - $usar, 2));
                    }
                }

                $netoTransferido = max(0.0, round($totalLoteNotaria - $anticipoAplicado, 2));
                $archivo = $request->file('comprobante_pago');

                if ($netoTransferido > 0.009 && $archivo === null) {
                    throw ValidationException::withMessages([
                        'comprobante_pago' => sprintf(
                            'Debes adjuntar el comprobante de pago para cubrir el saldo pendiente ($%s).',
                            number_format($netoTransferido, 2),
                        ),
                    ]);
                }

                if ($archivo !== null) {
                    $rutaNueva = $archivo->store("pagos-proveedores/lotes-notaria/{$notariaId}/comprobantes", 'local');
                    if (! is_string($rutaNueva)) {
                        throw new RuntimeException('No se pudo almacenar el comprobante del lote de notaría en almacenamiento privado.');
                    }
                }

                $ahora = now();
                $fechaComprobante = ! empty($validated['fecha_comprobante'])
                    ? (string) $validated['fecha_comprobante']
                    : $ahora->toDateTimeString();
                $obsBase = trim((string) ($validated['observaciones'] ?? ''));
                $datosOcr = $this->parsearDatosOcr($request->input('datos_ocr_json'))
                    ?? $this->parsearDatosOcr($validated['datos_ocr_comprobante'] ?? null);
                $nombreNotaria = $notaria?->nombre ?? "Notaría #{$notariaId}";
                $nombreEmisor = $request->input('razon_social_emisor') ?: $nombreNotaria;
                $notaLote = sprintf(
                    'Pagado en lote de notaría (%d órdenes · Total lote: $%s%s%s)',
                    $ordenes->count(),
                    number_format($totalLoteNotaria, 2),
                    $anticipoAplicado > 0 ? ' · Anticipo aplicado: $'.number_format($anticipoAplicado, 2) : '',
                    $obsBase !== '' ? " · {$obsBase}" : '',
                );

                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Pago a Proveedor']);
                $cantidadOrdenes = $ordenes->count();
                $acumSub0 = 0.0;
                $acumSubIva = 0.0;
                $acumValIva = 0.0;
                $acumTotalFac = 0.0;

                foreach ($ordenes->values() as $idx => $orden) {
                    $esUltima = $idx === ($cantidadOrdenes - 1);
                    $proporcion = $sumaOrdenesOriginal > 0
                        ? ((float) $orden->monto / $sumaOrdenesOriginal)
                        : (1 / max(1, $cantidadOrdenes));

                    if ($esUltima) {
                        $sub0Parte = max(0.0, round($calculoGlobal['subtotal_0'] - $acumSub0, 2));
                        $subIvaParte = max(0.0, round($calculoGlobal['subtotal_iva'] - $acumSubIva, 2));
                        $valIvaParte = max(0.0, round($calculoGlobal['valor_iva'] - $acumValIva, 2));
                        $totalFacParte = max(0.0, round($calculoGlobal['total_factura'] - $acumTotalFac, 2));
                    } else {
                        $sub0Parte = round($calculoGlobal['subtotal_0'] * $proporcion, 2);
                        $subIvaParte = round($calculoGlobal['subtotal_iva'] * $proporcion, 2);
                        $valIvaParte = round($calculoGlobal['valor_iva'] * $proporcion, 2);
                        $totalFacParte = round($sub0Parte + $subIvaParte + $valIvaParte, 2);
                        $acumSub0 = round($acumSub0 + $sub0Parte, 2);
                        $acumSubIva = round($acumSubIva + $subIvaParte, 2);
                        $acumValIva = round($acumValIva + $valIvaParte, 2);
                        $acumTotalFac = round($acumTotalFac + $totalFacParte, 2);
                    }

                    $asiento = $contabilidadSvc->registrarDesdeModulo([
                        'tipo_movimiento' => 'egreso',
                        'origen_modulo' => 'Pago a Proveedores',
                        'referencia_tabla' => 'ordenes_pago_proveedores',
                        'referencia_id' => $orden->id,
                        'id_vehiculo' => $orden->vehiculo_id,
                        'id_proveedor' => $proveedorNotariaId,
                        'aplicar_retencion_proveedor_default' => false,
                        'user_id' => $usuario->id,
                        'numero_factura' => $request->input('numero_factura') ?: null,
                        'clave_acceso_sri' => $request->input('clave_acceso_sri') ?: null,
                        'fecha_emision_factura' => $request->input('fecha_emision_factura')
                            ?: ($orden->fecha_emision?->toDateString() ?? $ahora->toDateString()),
                        'ruc_emisor' => $request->input('ruc_emisor') ?: null,
                        'razon_social_emisor' => $nombreEmisor,
                        'subtotal_0' => $sub0Parte,
                        'subtotal_iva' => $subIvaParte,
                        'porcentaje_iva' => $calculoGlobal['porcentaje_iva'],
                        'valor_iva' => $valIvaParte,
                        'total_factura' => $totalFacParte,
                        'retencion_ir_id' => $calculoGlobal['retencion_ir_id'],
                        'retencion_iva_id' => $calculoGlobal['retencion_iva_id'],
                        'numero_comprobante' => $request->input('numero_comprobante') ?: null,
                        'fecha_hora_comprobante' => $fechaComprobante,
                        'nombre_pagador' => $request->input('nombre_pagador') ?: null,
                        'beneficiario' => $request->input('beneficiario') ?: $nombreEmisor,
                        'ruta_factura' => $rutaFacturaNueva,
                        'ruta_comprobante' => $rutaNueva ?? $orden->ruta_comprobante_pago,
                        'estado' => 'pagado',
                        'datos_ocr_json' => $datosOcr,
                    ]);

                    $obsActual = trim((string) ($orden->observaciones ?? ''));
                    $datosOrden = [
                        'proveedor_id' => $proveedorNotariaId,
                        'asiento_contable_id' => $asiento->id,
                        'subtotal' => round((float) $asiento->subtotal_0 + (float) $asiento->subtotal_iva, 2),
                        'iva' => round((float) $asiento->valor_iva, 2),
                        'retencion' => round((float) $asiento->valor_retencion_ir + (float) $asiento->valor_retencion_iva, 2),
                        'estado' => OrdenPagoProveedor::ESTADO_PAGADO,
                        'fecha_pago' => $ahora,
                        'pagado_por' => $usuario->id,
                        'ruta_comprobante_pago' => $rutaNueva ?? $orden->ruta_comprobante_pago,
                        'observaciones' => $obsActual !== '' ? $obsActual."\n".$notaLote : $notaLote,
                    ];

                    if ($tieneDesgloseFactura && (float) $asiento->total_neto_a_pagar > 0) {
                        if (Schema::hasColumn('ordenes_pago_proveedores', 'monto_referencia') && $orden->monto_referencia === null) {
                            $datosOrden['monto_referencia'] = round((float) $orden->monto, 2);
                        }
                        $datosOrden['monto'] = round((float) $asiento->total_neto_a_pagar, 2);
                    }

                    $orden->update($datosOrden);

                    if (
                        is_string($orden->vehiculo_id)
                        && $orden->vehiculo_id !== ''
                        && Vehiculo::query()->whereKey($orden->vehiculo_id)->exists()
                    ) {
                        Movimientos_vehiculo::create([
                            'id_vehiculo' => $orden->vehiculo_id,
                            'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                            'id_usuario' => $usuario->id,
                            'descripcion' => sprintf(
                                'Orden %s (%s) por $%s saldada en lote de notaría por %s.',
                                $orden->numero_orden,
                                $orden->concepto,
                                number_format((float) $orden->monto, 2),
                                $usuario->name,
                            ),
                            'fecha_movimiento' => $ahora,
                        ]);
                    }
                }

                if ($request->boolean('actualizar_retencion_proveedor') && $proveedorNotariaId !== null) {
                    Proveedor::query()
                        ->where('id_proveedor', $proveedorNotariaId)
                        ->update([
                            'retencion_ir_id' => $calculoGlobal['retencion_ir_id'],
                            'retencion_iva_id' => $calculoGlobal['retencion_iva_id'],
                        ]);
                }

                $resumenResultado = sprintf(
                    'Se pagaron %d órdenes de %s por un total de $%s%s.',
                    $ordenes->count(),
                    $nombreNotaria,
                    number_format($totalLoteNotaria, 2),
                    $anticipoAplicado > 0 ? ' (se aplicó saldo a favor de $'.number_format($anticipoAplicado, 2).')' : '',
                );
            });
        } catch (Throwable $exception) {
            if ($rutaNueva !== null) {
                Storage::disk('local')->delete($rutaNueva);
            }
            if ($rutaFacturaNueva !== null) {
                Storage::disk('local')->delete($rutaFacturaNueva);
            }
            throw $exception;
        }

        return back()->with('success', $resumenResultado);
    }

    /**
     * Registra un valor a favor (anticipo) para el proveedor independiente de una notaría.
     */
    public function registrarAnticipoNotaria(Request $request): RedirectResponse
    {
        $this->asegurarAcceso($request->user());

        if (! Schema::hasTable('proveedor_anticipos_favor')) {
            throw ValidationException::withMessages([
                'notaria_id' => 'La tabla de anticipos a favor no está disponible. Ejecuta las migraciones pendientes.',
            ]);
        }

        $validated = $request->validate([
            'notaria_id' => ['required', 'integer', 'exists:notarias,id'],
            'monto' => ['required', 'numeric', 'min:0.01', 'max:99999999.99'],
            'descripcion' => ['nullable', 'string', 'max:255'],
            'comprobante' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ], [
            'notaria_id.required' => 'Selecciona la notaría.',
            'monto.required' => 'Ingresa el monto del anticipo a favor.',
            'monto.min' => 'El monto debe ser mayor a $0.00.',
        ]);

        $notaria = Notaria::query()->findOrFail((int) $validated['notaria_id']);
        $proveedorId = $notaria->asegurarProveedorIndependiente();
        if ($proveedorId === null) {
            throw ValidationException::withMessages([
                'notaria_id' => 'No se pudo vincular el proveedor independiente de la notaría.',
            ]);
        }

        $rutaComprobante = null;
        if ($request->hasFile('comprobante')) {
            $rutaComprobante = $request->file('comprobante')->store(
                "pagos-proveedores/anticipos/{$proveedorId}",
                'local',
            );
            if (! is_string($rutaComprobante)) {
                throw new RuntimeException('No se pudo almacenar el comprobante del anticipo en almacenamiento privado.');
            }
        }

        $monto = round((float) $validated['monto'], 2);

        try {
            DB::transaction(static function () use ($proveedorId, $monto, $validated, $rutaComprobante, $request): void {
                DB::table('proveedor_anticipos_favor')->insert([
                    'proveedor_id' => $proveedorId,
                    'monto' => $monto,
                    'saldo_disponible' => $monto,
                    'descripcion' => trim((string) ($validated['descripcion'] ?? '')) ?: null,
                    'ruta_comprobante' => $rutaComprobante,
                    'user_id' => $request->user()->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        } catch (Throwable $exception) {
            if ($rutaComprobante !== null) {
                Storage::disk('local')->delete($rutaComprobante);
            }
            throw $exception;
        }

        return back()->with(
            'success',
            sprintf('Saldo a favor de $%s registrado correctamente para %s.', number_format($monto, 2), $notaria->nombre),
        );
    }

    public function descargarComprobanteAnticipo(Request $request, int $anticipo): StreamedResponse
    {
        $this->asegurarAcceso($request->user());
        abort_unless(Schema::hasTable('proveedor_anticipos_favor'), 404);

        $fila = DB::table('proveedor_anticipos_favor')->where('id', $anticipo)->first();
        abort_unless($fila !== null, 404);

        $ruta = $fila->ruta_comprobante;
        abort_unless(
            is_string($ruta) && $ruta !== '' && Storage::disk('local')->exists($ruta),
            404,
        );

        if ($request->boolean('download')) {
            $ext = pathinfo($ruta, PATHINFO_EXTENSION) ?: 'pdf';

            return Storage::disk('local')->download(
                $ruta,
                "anticipo-notaria-{$anticipo}.{$ext}",
                ['X-Content-Type-Options' => 'nosniff'],
            );
        }

        return Storage::disk('local')->response($ruta, null, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Consulta notarías activas con su proveedor independiente vinculado y saldo a favor disponible.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function cargarNotariasConAnticipos(): Collection
    {
        if (! Schema::hasTable('notarias')) {
            return collect();
        }

        $notarias = Notaria::query()
            ->where('activo', true)
            ->orderBy('nombre')
            ->get();

        foreach ($notarias as $notaria) {
            if ($notaria->proveedor_id === null) {
                $notaria->asegurarProveedorIndependiente();
            }
        }

        $proveedorIds = $notarias->pluck('proveedor_id')->filter()->map(static fn ($v): int => (int) $v)->unique()->values()->all();
        $proveedoresPorId = $proveedorIds !== []
            ? Proveedor::query()
                ->whereIn('id_proveedor', $proveedorIds)
                ->get(['id_proveedor', 'retencion_ir_id', 'retencion_iva_id'])
                ->keyBy('id_proveedor')
            : collect();

        $anticiposPorProveedor = collect();
        if (Schema::hasTable('proveedor_anticipos_favor') && $proveedorIds !== []) {
            $anticiposPorProveedor = DB::table('proveedor_anticipos_favor')
                ->whereIn('proveedor_id', $proveedorIds)
                ->orderByDesc('id')
                ->get()
                ->groupBy('proveedor_id');
        }

        return $notarias->map(static function (Notaria $n) use ($anticiposPorProveedor, $proveedoresPorId): array {
            $provId = $n->proveedor_id !== null ? (int) $n->proveedor_id : null;
            $prov = $provId !== null ? $proveedoresPorId->get($provId) : null;
            $movs = $provId !== null ? ($anticiposPorProveedor->get($provId) ?? collect()) : collect();
            $saldo = round((float) $movs->sum('saldo_disponible'), 2);

            return [
                'id' => (int) $n->id,
                'nombre' => (string) $n->nombre,
                'numero_notaria' => $n->numero_notaria,
                'ciudad' => $n->ciudad,
                'proveedor_id' => $provId,
                'retencion_ir_id' => $prov?->retencion_ir_id !== null ? (int) $prov->retencion_ir_id : null,
                'retencion_iva_id' => $prov?->retencion_iva_id !== null ? (int) $prov->retencion_iva_id : null,
                'saldo_disponible' => $saldo,
                'anticipos' => $movs->take(5)->map(static fn (object $a): array => [
                    'id' => (int) $a->id,
                    'monto' => round((float) $a->monto, 2),
                    'saldo_disponible' => round((float) $a->saldo_disponible, 2),
                    'descripcion' => $a->descripcion,
                    'comprobante_url' => (is_string($a->ruta_comprobante) && $a->ruta_comprobante !== '')
                        ? route('pagos-proveedores.notarias.anticipos.comprobante', $a->id)
                        : null,
                    'fecha' => $a->created_at ? Carbon::parse($a->created_at)->format('d/m/Y') : null,
                ])->values()->all(),
            ];
        })->values();
    }

    /**
     * Construye el desglose fiscal (subtotal, IVA, retención, total) desde `asientos_contables`, con respaldo en costo_adquisicion.
     *
     * @return array{subtotal: float, iva: float, retencion: float, total_factura: float, total_neto: float, numero_factura: string|null, tiene_factura_asiento: bool, tiene_factura_subida: bool}
     */
    private function construirDesgloseFiscalVehiculo(?AsientoContable $asiento, float $costoAdquisicion): array
    {
        return LoteProveedor::calcularDesgloseFiscalVehiculo($asiento, $costoAdquisicion);
    }

    /**
     * Resuelve el `id_proveedor` contable correcto para una orden:
     * si es orden de notaría, usa siempre el proveedor independiente de la notaría (nunca el proveedor del vehículo).
     */
    private function resolverProveedorContableParaOrden(OrdenPagoProveedor $orden): ?int
    {
        if ($orden->categoria_pago === OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI) {
            return null;
        }

        if ($orden->notaria_id !== null) {
            $notaria = $orden->relationLoaded('notaria')
                ? $orden->notaria
                : Notaria::query()->find((int) $orden->notaria_id);

            return $notaria?->asegurarProveedorIndependiente();
        }

        return $orden->proveedor_id !== null ? (int) $orden->proveedor_id : null;
    }

    /**
     * Normaliza idempotentemente órdenes de notaría existentes y sus asientos contables
     * para que apunten al proveedor independiente de la notaría en lugar del proveedor del vehículo.
     */
    private function normalizarProveedoresOrdenesNotaria(): void
    {
        if (! Schema::hasTable('ordenes_pago_proveedores') || ! Schema::hasTable('notarias') || ! Schema::hasTable('proveedores')) {
            return;
        }

        $notarias = Notaria::query()->get();
        foreach ($notarias as $notaria) {
            $provNotariaId = $notaria->asegurarProveedorIndependiente();
            if ($provNotariaId === null) {
                continue;
            }

            $ordenIdsDesalineadas = OrdenPagoProveedor::query()
                ->where('notaria_id', $notaria->id)
                ->where(static function ($q) use ($provNotariaId): void {
                    $q->whereNull('proveedor_id')
                        ->orWhere('proveedor_id', '!=', $provNotariaId);
                })
                ->pluck('id')
                ->all();

            if ($ordenIdsDesalineadas !== []) {
                OrdenPagoProveedor::query()
                    ->whereIn('id', $ordenIdsDesalineadas)
                    ->update(['proveedor_id' => $provNotariaId]);
            }

            if (Schema::hasTable('asientos_contables')) {
                $todasOrdenIdsNotaria = OrdenPagoProveedor::query()
                    ->where('notaria_id', $notaria->id)
                    ->pluck('id')
                    ->all();

                if ($todasOrdenIdsNotaria !== []) {
                    AsientoContable::query()
                        ->where('referencia_tabla', 'ordenes_pago_proveedores')
                        ->whereIn('referencia_id', $todasOrdenIdsNotaria)
                        ->where(static function ($q) use ($provNotariaId): void {
                            $q->whereNull('id_proveedor')
                                ->orWhere('id_proveedor', '!=', $provNotariaId);
                        })
                        ->update(['id_proveedor' => $provNotariaId]);
                }
            }
        }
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

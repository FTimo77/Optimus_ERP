<?php

namespace App\Http\Controllers;

use App\Models\AsientoContable;
use App\Models\ConfiguracionFiscal;
use App\Models\ConfiguracionRetencion;
use App\Models\Notaria;
use App\Models\OrdenPagoProveedor;
use App\Models\Proveedor;
use App\Models\Vehiculo;
use App\Services\ContabilidadService;
use App\Services\FacturaOcrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ContabilidadController extends Controller
{
    public function __construct(
        private readonly ContabilidadService $contabilidadService,
    ) {}

    public function index(Request $request): Response
    {
        $this->sincronizarProveedoresNotariasEnLibroCentral();

        $origen = trim((string) $request->query('origen_modulo', ''));
        $estado = trim((string) $request->query('estado', ''));
        $buscar = trim((string) $request->query('buscar', ''));

        $baseQuery = AsientoContable::query()
            ->with([
                'proveedor:id_proveedor,nombre,ruc_cedula,tipo',
                'vehiculo:id_vehiculo,modelo,anio',
                'retencionIr:id,codigo_sri,nombre,porcentaje',
                'retencionIva:id,codigo_sri,nombre,porcentaje',
                'usuario:id,name',
            ])
            ->when($origen !== '', fn ($q) => $q->where('origen_modulo', $origen))
            ->when($estado !== '', fn ($q) => $q->where('estado', $estado))
            ->when($buscar !== '', function ($q) use ($buscar): void {
                $like = '%'.$buscar.'%';
                $q->where(function ($sub) use ($like): void {
                    $sub->where('numero_factura', 'like', $like)
                        ->orWhere('clave_acceso_sri', 'like', $like)
                        ->orWhere('id_vehiculo', 'like', $like)
                        ->orWhere('razon_social_emisor', 'like', $like)
                        ->orWhere('ruc_emisor', 'like', $like)
                        ->orWhere('numero_comprobante', 'like', $like)
                        ->orWhereHas('proveedor', fn ($p) => $p->where('nombre', 'like', $like));
                });
            });

        $kpisQuery = (clone $baseQuery)->where('estado', '!=', AsientoContable::ESTADO_ANULADO);
        $egresosQuery = (clone $kpisQuery)->whereIn('tipo_movimiento', [
            AsientoContable::TIPO_EGRESO,
            AsientoContable::TIPO_CXP,
        ]);
        $ingresosQuery = (clone $kpisQuery)->where('tipo_movimiento', AsientoContable::TIPO_INGRESO);

        $kpis = [
            'total_facturado' => round((float) (clone $egresosQuery)->sum('total_factura'), 2),
            'total_iva' => round((float) (clone $egresosQuery)->sum('valor_iva'), 2),
            'total_retenciones' => round(
                (float) (clone $egresosQuery)->sum('valor_retencion_ir')
                + (float) (clone $egresosQuery)->sum('valor_retencion_iva'),
                2,
            ),
            'total_neto_pagado' => round(
                (float) (clone $egresosQuery)->where('estado', AsientoContable::ESTADO_PAGADO)->sum('total_neto_a_pagar'),
                2,
            ),
            'pendiente_por_pagar' => round(
                (float) (clone $egresosQuery)
                    ->whereIn('estado', [AsientoContable::ESTADO_PENDIENTE, AsientoContable::ESTADO_PARCIAL])
                    ->sum('total_neto_a_pagar'),
                2,
            ),
            'total_ingresos_cobrados' => round(
                (float) (clone $ingresosQuery)->where('estado', AsientoContable::ESTADO_PAGADO)->sum('total_neto_a_pagar'),
                2,
            ),
            'pendiente_por_cobrar' => round(
                (float) (clone $ingresosQuery)
                    ->whereIn('estado', [AsientoContable::ESTADO_PENDIENTE, AsientoContable::ESTADO_PARCIAL])
                    ->sum('total_neto_a_pagar'),
                2,
            ),
        ];

        $asientos = (clone $baseQuery)
            ->orderByDesc('fecha_emision_factura')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(function (AsientoContable $a): array {
                return [
                    'id' => $a->id,
                    'tipo_movimiento' => $a->tipo_movimiento,
                    'origen_modulo' => $a->origen_modulo,
                    'id_vehiculo' => $a->id_vehiculo,
                    'vehiculo_resumen' => $a->vehiculo
                        ? trim("{$a->vehiculo->modelo} {$a->vehiculo->anio}")
                        : null,
                    'id_proveedor' => $a->id_proveedor,
                    'proveedor_nombre' => $a->proveedor?->nombre ?? $a->razon_social_emisor,
                    'proveedor_tipo' => $a->proveedor?->tipo,
                    'numero_factura' => $a->numero_factura,
                    'clave_acceso_sri' => $a->clave_acceso_sri,
                    'fecha_emision_factura' => $a->fecha_emision_factura?->format('Y-m-d'),
                    'created_at' => $a->created_at?->format('Y-m-d H:i'),
                    'ruc_emisor' => $a->ruc_emisor,
                    'razon_social_emisor' => $a->razon_social_emisor,
                    'subtotal_0' => (float) $a->subtotal_0,
                    'subtotal_iva' => (float) $a->subtotal_iva,
                    'porcentaje_iva' => (float) $a->porcentaje_iva,
                    'valor_iva' => (float) $a->valor_iva,
                    'total_factura' => (float) $a->total_factura,
                    'retencion_ir_nombre' => $a->retencionIr?->nombre,
                    'valor_retencion_ir' => (float) $a->valor_retencion_ir,
                    'retencion_iva_nombre' => $a->retencionIva?->nombre,
                    'valor_retencion_iva' => (float) $a->valor_retencion_iva,
                    'total_retenciones' => round((float) $a->valor_retencion_ir + (float) $a->valor_retencion_iva, 2),
                    'numero_comprobante_retencion' => $a->numero_comprobante_retencion,
                    'total_neto_a_pagar' => (float) $a->total_neto_a_pagar,
                    'numero_comprobante' => $a->numero_comprobante,
                    'estado' => $a->estado,
                    'url_factura' => $a->ruta_factura
                        ? route('contabilidad.archivo.ver', ['asiento' => $a->id, 'tipo' => 'factura'])
                        : null,
                    'url_comprobante' => $a->ruta_comprobante
                        ? route('contabilidad.archivo.ver', ['asiento' => $a->id, 'tipo' => 'comprobante'])
                        : null,
                ];
            });

        $retencionesIr = ConfiguracionRetencion::query()
            ->where('tipo', ConfiguracionRetencion::TIPO_IR)
            ->where('activo', true)
            ->orderBy('porcentaje')
            ->get(['id', 'codigo_sri', 'nombre', 'porcentaje']);

        $retencionesIva = ConfiguracionRetencion::query()
            ->where('tipo', ConfiguracionRetencion::TIPO_IVA)
            ->where('activo', true)
            ->orderBy('porcentaje')
            ->get(['id', 'codigo_sri', 'nombre', 'porcentaje']);

        $proveedores = Proveedor::query()
            ->orderBy('nombre')
            ->get(['id_proveedor', 'nombre', 'ruc_cedula', 'tipo']);

        $vehiculos = Vehiculo::query()
            ->orderBy('id_vehiculo')
            ->limit(400)
            ->get(['id_vehiculo', 'modelo', 'anio']);

        return Inertia::render('Contabilidad/Index', [
            'asientos' => $asientos,
            'kpis' => $kpis,
            'filtros' => [
                'origen_modulo' => $origen,
                'estado' => $estado,
                'buscar' => $buscar,
            ],
            'ivaVigente' => $this->contabilidadService->obtenerIvaVigente(),
            'retencionesIr' => $retencionesIr,
            'retencionesIva' => $retencionesIva,
            'proveedores' => $proveedores,
            'vehiculos' => $vehiculos,
            'origenesDisponibles' => [
                'Compras',
                'Costos',
                'Pago a Proveedores',
                'Lote Proveedor',
                'Validacion Documentos',
                'Manual',
            ],
        ]);
    }

    private function sincronizarProveedoresNotariasEnLibroCentral(): void
    {
        if (
            ! Schema::hasTable('asientos_contables')
            || ! Schema::hasTable('ordenes_pago_proveedores')
            || ! Schema::hasTable('notarias')
            || ! Schema::hasTable('proveedores')
        ) {
            return;
        }

        foreach (Notaria::query()->get() as $notaria) {
            $provNotariaId = $notaria->asegurarProveedorIndependiente();
            if ($provNotariaId === null) {
                continue;
            }

            $ordenIds = OrdenPagoProveedor::query()
                ->where('notaria_id', $notaria->id)
                ->pluck('id')
                ->all();

            if ($ordenIds === []) {
                continue;
            }

            OrdenPagoProveedor::query()
                ->whereIn('id', $ordenIds)
                ->where(static function ($q) use ($provNotariaId): void {
                    $q->whereNull('proveedor_id')
                        ->orWhere('proveedor_id', '!=', $provNotariaId);
                })
                ->update(['proveedor_id' => $provNotariaId]);

            AsientoContable::query()
                ->where('referencia_tabla', 'ordenes_pago_proveedores')
                ->whereIn('referencia_id', $ordenIds)
                ->where(static function ($q) use ($provNotariaId): void {
                    $q->whereNull('id_proveedor')
                        ->orWhere('id_proveedor', '!=', $provNotariaId);
                })
                ->update(['id_proveedor' => $provNotariaId]);
        }
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'tipo_movimiento' => ['required', 'in:egreso,ingreso,cxp'],
            'origen_modulo' => ['nullable', 'string', 'max:60'],
            'id_vehiculo' => ['nullable', 'string', 'max:20'],
            'id_proveedor' => ['nullable', 'integer', 'exists:proveedores,id_proveedor'],
            'numero_factura' => ['nullable', 'string', 'max:20'],
            'clave_acceso_sri' => ['nullable', 'string', 'max:49'],
            'fecha_emision_factura' => ['nullable', 'date'],
            'ruc_emisor' => ['nullable', 'string', 'max:13'],
            'razon_social_emisor' => ['nullable', 'string', 'max:255'],
            'subtotal_0' => ['nullable', 'numeric', 'min:0'],
            'subtotal_iva' => ['nullable', 'numeric', 'min:0'],
            'porcentaje_iva' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'valor_iva' => ['nullable', 'numeric', 'min:0'],
            'total_factura' => ['nullable', 'numeric', 'min:0'],
            'retencion_ir_id' => ['nullable', 'integer', 'exists:configuracion_retenciones,id'],
            'retencion_iva_id' => ['nullable', 'integer', 'exists:configuracion_retenciones,id'],
            'actualizar_retencion_proveedor' => ['nullable', 'boolean'],
            'numero_comprobante_retencion' => ['nullable', 'string', 'max:20'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'fecha_hora_comprobante' => ['nullable', 'date'],
            'nombre_pagador' => ['nullable', 'string', 'max:180'],
            'beneficiario' => ['nullable', 'string', 'max:180'],
            'estado' => ['required', 'in:pendiente,parcial,pagado,anulado'],
            'datos_ocr_json' => ['nullable', 'string'],
            'archivo_factura' => [
                'nullable',
                'file',
                'extensions:pdf,jpg,jpeg,png,webp',
                'max:10240',
            ],
            'archivo_comprobante' => [
                'nullable',
                'file',
                'extensions:pdf,jpg,jpeg,png,webp',
                'max:10240',
            ],
        ]);

        $archivosGuardados = [];

        try {
            $rutaFactura = null;
            if ($request->hasFile('archivo_factura')) {
                $rutaFactura = $request->file('archivo_factura')->store('contabilidad/facturas', 'local');
                $archivosGuardados[] = $rutaFactura;
            }

            $rutaComprobante = null;
            if ($request->hasFile('archivo_comprobante')) {
                $rutaComprobante = $request->file('archivo_comprobante')->store('contabilidad/comprobantes', 'local');
                $archivosGuardados[] = $rutaComprobante;
            }

            $datosOcr = null;
            if (! empty($validated['datos_ocr_json'])) {
                $decoded = json_decode((string) $validated['datos_ocr_json'], true);
                if (is_array($decoded)) {
                    $datosOcr = $decoded;
                }
            }

            $this->contabilidadService->registrarDesdeModulo([
                'tipo_movimiento' => $validated['tipo_movimiento'],
                'origen_modulo' => $validated['origen_modulo'] ?: 'Manual',
                'id_vehiculo' => $validated['id_vehiculo'] ?? null,
                'id_proveedor' => $validated['id_proveedor'] ?? null,
                'user_id' => $request->user()?->id,
                'numero_factura' => $validated['numero_factura'] ?? null,
                'clave_acceso_sri' => $validated['clave_acceso_sri'] ?? null,
                'fecha_emision_factura' => $validated['fecha_emision_factura'] ?? null,
                'ruc_emisor' => $validated['ruc_emisor'] ?? null,
                'razon_social_emisor' => $validated['razon_social_emisor'] ?? null,
                'subtotal_0' => $validated['subtotal_0'] ?? 0,
                'subtotal_iva' => $validated['subtotal_iva'] ?? 0,
                'porcentaje_iva' => $validated['porcentaje_iva'] ?? $this->contabilidadService->obtenerIvaVigente(),
                'valor_iva' => $validated['valor_iva'] ?? null,
                'total_factura' => $validated['total_factura'] ?? 0,
                'retencion_ir_id' => $validated['retencion_ir_id'] ?? null,
                'retencion_iva_id' => $validated['retencion_iva_id'] ?? null,
                'numero_comprobante_retencion' => $validated['numero_comprobante_retencion'] ?? null,
                'numero_comprobante' => $validated['numero_comprobante'] ?? null,
                'fecha_hora_comprobante' => $validated['fecha_hora_comprobante'] ?? null,
                'nombre_pagador' => $validated['nombre_pagador'] ?? null,
                'beneficiario' => $validated['beneficiario'] ?? null,
                'ruta_factura' => $rutaFactura,
                'ruta_comprobante' => $rutaComprobante,
                'estado' => $validated['estado'],
                'datos_ocr_json' => $datosOcr,
            ]);

            if (! empty($validated['actualizar_retencion_proveedor']) && ! empty($validated['id_proveedor'])) {
                Proveedor::query()
                    ->where('id_proveedor', (int) $validated['id_proveedor'])
                    ->update([
                        'retencion_ir_id' => $validated['retencion_ir_id'] ?? null,
                        'retencion_iva_id' => $validated['retencion_iva_id'] ?? null,
                    ]);
            }
        } catch (Throwable $e) {
            foreach ($archivosGuardados as $ruta) {
                Storage::disk('local')->delete($ruta);
            }
            throw $e;
        }

        return back()->with('success', 'Asiento contable registrado correctamente en el Libro Central.');
    }

    public function verArchivo(AsientoContable $asiento, string $tipo): StreamedResponse
    {
        $ruta = $tipo === 'factura' ? $asiento->ruta_factura : $asiento->ruta_comprobante;

        abort_unless(
            is_string($ruta) && $ruta !== '' && Storage::disk('local')->exists($ruta),
            404,
            'El archivo solicitado no existe.',
        );

        return Storage::disk('local')->response($ruta, null, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function analizarFacturaOcr(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'factura' => [
                'required',
                'file',
                'extensions:pdf,jpg,jpeg,png,webp',
                'max:10240',
            ],
            'modulo' => ['nullable', 'string', 'max:60'],
        ], [
            'factura.required' => 'Debes seleccionar un archivo de factura (PDF, JPG, PNG o WEBP).',
            'factura.extensions' => 'La factura debe estar en formato PDF o imagen (JPG, PNG, WEBP).',
        ]);

        try {
            $resultado = FacturaOcrService::analizar(
                $request->file('factura'),
                (string) ($validated['modulo'] ?? 'contabilidad'),
            );

            $rucRaw = (string) ($resultado['datos']['ruc_emisor'] ?? '');
            $rucLimpio = preg_replace('/[^0-9A-Za-z]/', '', $rucRaw) ?? '';

            if ($rucLimpio !== '') {
                $proveedor = Proveedor::query()
                    ->whereRaw("REPLACE(REPLACE(COALESCE(ruc_cedula, ''), '-', ''), ' ', '') = ?", [$rucLimpio])
                    ->orWhereRaw("REPLACE(REPLACE(COALESCE(cedula, ''), '-', ''), ' ', '') = ?", [$rucLimpio])
                    ->first(['id_proveedor', 'nombre', 'retencion_ir_id', 'retencion_iva_id']);

                if ($proveedor !== null) {
                    $resultado['proveedor_id'] = (int) $proveedor->id_proveedor;
                    $resultado['proveedor_nombre'] = $proveedor->nombre;
                    $resultado['retencion_ir_id'] = $proveedor->retencion_ir_id !== null
                        ? (int) $proveedor->retencion_ir_id
                        : null;
                    $resultado['retencion_iva_id'] = $proveedor->retencion_iva_id !== null
                        ? (int) $proveedor->retencion_iva_id
                        : null;
                }
            }

            return response()->json($resultado);
        } catch (Throwable) {
            return response()->json([
                'success' => false,
                'ocr_fallido' => true,
                'datos' => array_fill_keys(FacturaOcrService::CAMPOS_CLAVE, null),
                'confianza' => array_fill_keys(FacturaOcrService::CAMPOS_CLAVE, 'ilegible'),
                'requiere_revision_manual' => true,
                'campos_dudosos' => FacturaOcrService::CAMPOS_CLAVE,
                'mensaje_alerta' => '⚠ La IA no respondió o falló la lectura. Puedes continuar subiendo la factura manualmente.',
            ]);
        }
    }

    public function configuracion(): Response
    {
        $ivaConfig = ConfiguracionFiscal::query()
            ->where('clave', ConfiguracionFiscal::CLAVE_IVA_GENERAL)
            ->first();

        $retenciones = ConfiguracionRetencion::query()
            ->orderBy('tipo')
            ->orderBy('porcentaje')
            ->orderBy('codigo_sri')
            ->get();

        return Inertia::render('Contabilidad/Configuracion', [
            'ivaConfig' => [
                'clave' => ConfiguracionFiscal::CLAVE_IVA_GENERAL,
                'nombre' => $ivaConfig?->nombre ?? 'IVA General Ecuador (%)',
                'valor' => $ivaConfig !== null ? round((float) $ivaConfig->valor, 2) : ContabilidadService::IVA_FALLBACK,
                'updated_at' => $ivaConfig?->updated_at?->format('Y-m-d H:i'),
            ],
            'retenciones' => $retenciones,
        ]);
    }

    public function actualizarIva(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'valor' => ['required', 'numeric', 'min:0', 'max:100'],
            'nombre' => ['nullable', 'string', 'max:120'],
        ], [
            'valor.required' => 'Ingresa el porcentaje de IVA vigente.',
        ]);

        DB::transaction(function () use ($validated): void {
            ConfiguracionFiscal::query()->updateOrCreate(
                ['clave' => ConfiguracionFiscal::CLAVE_IVA_GENERAL],
                [
                    'nombre' => trim((string) ($validated['nombre'] ?? '')) ?: 'IVA General Ecuador (%)',
                    'valor' => round((float) $validated['valor'], 4),
                    'activo' => true,
                ],
            );
        });

        return back()->with('success', 'Porcentaje de IVA vigente actualizado a '.number_format((float) $validated['valor'], 2).'%.');
    }

    public function storeRetencion(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'codigo_sri' => ['nullable', 'string', 'max:20'],
            'tipo' => ['required', 'in:IR,IVA'],
            'nombre' => ['required', 'string', 'max:160'],
            'porcentaje' => ['required', 'numeric', 'min:0', 'max:100'],
            'activo' => ['nullable', 'boolean'],
        ]);

        ConfiguracionRetencion::query()->create([
            'codigo_sri' => trim((string) ($validated['codigo_sri'] ?? '')) ?: null,
            'tipo' => $validated['tipo'],
            'nombre' => trim($validated['nombre']),
            'porcentaje' => round((float) $validated['porcentaje'], 2),
            'activo' => (bool) ($validated['activo'] ?? true),
        ]);

        return back()->with('success', 'Retención creada correctamente.');
    }

    public function updateRetencion(Request $request, ConfiguracionRetencion $retencion): RedirectResponse
    {
        $validated = $request->validate([
            'codigo_sri' => ['nullable', 'string', 'max:20'],
            'tipo' => ['required', 'in:IR,IVA'],
            'nombre' => ['required', 'string', 'max:160'],
            'porcentaje' => ['required', 'numeric', 'min:0', 'max:100'],
            'activo' => ['nullable', 'boolean'],
        ]);

        $retencion->update([
            'codigo_sri' => trim((string) ($validated['codigo_sri'] ?? '')) ?: null,
            'tipo' => $validated['tipo'],
            'nombre' => trim($validated['nombre']),
            'porcentaje' => round((float) $validated['porcentaje'], 2),
            'activo' => array_key_exists('activo', $validated) ? (bool) $validated['activo'] : $retencion->activo,
        ]);

        return back()->with('success', 'Retención actualizada correctamente.');
    }

    public function toggleRetencion(ConfiguracionRetencion $retencion): RedirectResponse
    {
        $retencion->update(['activo' => ! $retencion->activo]);

        return back()->with(
            'success',
            $retencion->activo ? 'Retención activada.' : 'Retención desactivada.',
        );
    }
}

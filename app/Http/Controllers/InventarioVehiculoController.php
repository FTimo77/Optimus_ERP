<?php

namespace App\Http\Controllers;

use App\Models\AsientoContable;
use App\Models\BodegaElemento;
use App\Models\BodegaKardex;
use App\Models\CustodiaDocumentoVehiculo;
use App\Models\CustodiaHerramientaVehiculo;
use App\Models\Documentos_vehiculo;
use App\Models\Estado_vehiculo as EstadoVehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\MultaVehiculo;
use App\Models\OrdenPagoProveedor;
use App\Models\PagoVehiculo;
use App\Models\SolicitudAnulacionVehiculo;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_movimiento;
use App\Models\TipoContrato;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use App\Models\Venta;
use App\Services\ContabilidadService;
use App\Services\Costos\CostoVehiculoService;
use App\Services\Inventario\CompletarFichaMatriculaNuevoService;
use App\Services\Inventario\CustodiaDocumentosService;
use App\Services\Inventario\InventarioConsultaService;
use App\Services\Inventario\InventarioExcelExportService;
use App\Services\Inventario\MultasPagosVehiculoService;
use App\Services\NotificacionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class InventarioVehiculoController extends Controller
{
    /**
     * @var list<string>
     */
    private const ROLES_ADMINISTRATIVOS = [
        'Administrador',
        'Administracion',
        'Administración',
        'Administrativo',
    ];

    /**
     * @var list<string>
     */
    private const ROLES_ACCESO_INVENTARIO = [
        'Administrador',
        'Administracion',
        'Administración',
        'Administrativo',
        'Contabilidad',
        'Vendedor',
        'Jefe de Patio',
        'Alistamiento',
        'Jefe de Alistamiento',
        'Alistamiento Interno',
        'Alistamiento Externo',
        'Compras',
        'Bodega',
    ];

    /**
     * @var list<string>
     */
    private const ROLES_GESTION_CUSTODIA = [
        'Administrador',
        'Administracion',
        'Administración',
        'Administrativo',
        'Jefe de Patio',
        'Vendedor',
        'Alistamiento',
        'Jefe de Alistamiento',
    ];

    public function __construct(
        private readonly InventarioConsultaService $consultaService,
        private readonly MultasPagosVehiculoService $multasPagosService,
        private readonly CustodiaDocumentosService $custodiaDocumentosService,
        private readonly CompletarFichaMatriculaNuevoService $completarFichaMatriculaNuevoService,
        private readonly InventarioExcelExportService $excelExportService,
    ) {}

    private function asegurarAccesoInventario(?User $usuario): void
    {
        abort_unless(
            $usuario !== null && $usuario->hasAnyRole(self::ROLES_ACCESO_INVENTARIO),
            403,
            'No tienes permiso para acceder al módulo de Inventario.',
        );
    }

    private function asegurarGestionAdministrativa(?User $usuario, string $mensaje = 'Solo Administración o Administrador puede realizar esta acción.'): void
    {
        abort_unless(
            $usuario !== null && $usuario->hasAnyRole(self::ROLES_ADMINISTRATIVOS),
            403,
            $mensaje,
        );
    }

    public function index(Request $request): Response
    {
        $this->asegurarAccesoInventario($request->user());

        return Inertia::render('Vehiculos/Inventario', [
            ...$this->consultaService->obtenerDatosDashboard($request->user()),
            'success' => session('success'),
        ]);
    }

    public function exportarExcel(Request $request): StreamedResponse
    {
        $usuario = $request->user();
        abort_unless(
            $usuario !== null && $usuario->hasAnyRole(array_merge(self::ROLES_ADMINISTRATIVOS, ['Contabilidad'])),
            403,
            'Solo Administración, Contabilidad o Administrador puede exportar el inventario a Excel.',
        );

        return $this->excelExportService->exportar($usuario);
    }

    public function confirmarDuplicadoLlave(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $usuario = $request->user();
        abort_unless(
            $usuario !== null && $usuario->hasAnyRole(self::ROLES_GESTION_CUSTODIA),
            403,
            'No tienes permiso para confirmar la recepción del duplicado de llave.',
        );

        DB::transaction(function () use ($vehiculo, $usuario): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $nuevaCantidad = max(
                2,
                (int) ($vehiculoBloqueado->cantidad_llaves_fisicas ?? 0),
                (int) ($vehiculoBloqueado->cantidad_llaves_confirmadas ?? 0),
            );

            $vehiculoBloqueado->update([
                'recibio_duplicado' => true,
                'tiene_segunda_llave' => true,
                'estado_duplicado_llave' => 'recibido',
                'llaves_en_posesion' => true,
                'cantidad_llaves_fisicas' => $nuevaCantidad,
                'cantidad_llaves_confirmadas' => $nuevaCantidad,
                'fecha_recepcion_llaves' => now(),
            ]);

            ValidacionDocumento::query()
                ->where('placa', $vehiculoBloqueado->id_vehiculo)
                ->update([
                    'recibio_duplicado' => true,
                    'tiene_segunda_llave' => true,
                    'estado_duplicado_llave' => 'recibido',
                    'cantidad_llaves_confirmadas' => $nuevaCantidad,
                ]);

            $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Recepción de Llaves']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => "Duplicado de llave (2da llave) recibido y confirmado por {$usuario->name}. Total actualizado a {$nuevaCantidad} llaves; alerta de seguimiento cerrada.",
                'fecha_movimiento' => now(),
            ]);
        });

        return back()->with('success', "Duplicado de llave confirmado para {$vehiculo->id_vehiculo}. Total actualizado a 2 llaves.");
    }

    public function pagarMulta(Request $request, Vehiculo $vehiculo, MultaVehiculo $multa): RedirectResponse
    {
        abort_unless(
            $this->consultaService->puedeVerDatosFinancieros($request->user()),
            403,
            'No tienes permiso para gestionar multas.',
        );

        $request->validate([
            'comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);

        $this->multasPagosService->pagarMulta(
            $vehiculo,
            $multa,
            $request->file('comprobante'),
            $request->user(),
        );

        return back()->with('success', 'Comprobante registrado y multa marcada como saldada.');
    }

    public function marcarMatriculaPagada(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        abort_unless(
            $this->consultaService->puedeVerDatosFinancieros($request->user()),
            403,
            'Solo Administración o Administrador puede registrar el pago de matrícula anual.',
        );

        $validated = $request->validate([
            'costo_matricula' => ['nullable', 'numeric', 'min:0'],
            'anio' => ['nullable', 'integer', 'min:2020', 'max:2100'],
            'observacion' => ['nullable', 'string', 'max:500'],
        ]);

        $anio = (int) ($validated['anio'] ?? now()->year);
        $costo = isset($validated['costo_matricula']) && $validated['costo_matricula'] !== ''
            ? round((float) $validated['costo_matricula'], 2)
            : 0.0;
        $observacion = isset($validated['observacion']) && trim((string) $validated['observacion']) !== ''
            ? trim((string) $validated['observacion'])
            : null;

        DB::transaction(function () use ($request, $vehiculo, $anio, $costo, $observacion): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $updates = [
                'ultimo_anio_matricula_pagada' => $anio,
                'matricula_pagada_en' => now(),
            ];

            $vehiculoBloqueado->update($updates);

            if ($costo > 0) {
                CostoVehiculoService::registrarDesdeOrigenExterno(
                    $vehiculoBloqueado,
                    'Inventario',
                    $anio,
                    [
                        'user_id' => $request->user()->id,
                        'categoria' => 'Trámites / Matrícula / Multas',
                        'concepto' => "Pago de matrícula anual {$anio}",
                        'monto' => $costo,
                        'fecha_pago' => now()->format('Y-m-d'),
                        'observaciones' => $observacion,
                    ],
                );
            }

            $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Pago de Matrícula Anual']);
            $detalleCosto = $costo > 0
                ? sprintf(' · Costo cargado al vehículo: $%s', number_format($costo, 2, '.', ','))
                : '';
            $detalleObs = $observacion !== null ? " · Obs.: {$observacion}" : '';

            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                'id_usuario' => $request->user()->id,
                'descripcion' => "Matrícula anual {$anio} marcada como pagada por {$request->user()->name}{$detalleCosto}{$detalleObs}.",
                'fecha_movimiento' => now(),
            ]);
        });

        return back()->with(
            'success',
            $costo > 0
                ? "Matrícula {$anio} de {$vehiculo->id_vehiculo} marcada como pagada y costo ($".number_format($costo, 2).') sumado al costo del vehículo.'
                : "Matrícula {$anio} de {$vehiculo->id_vehiculo} marcada como pagada.",
        );
    }

    public function consultarPropietarioPostventa(Request $request, Vehiculo $vehiculo): JsonResponse
    {
        abort_unless(
            $this->consultaService->puedeSubirContrato($request->user()),
            403,
            'Solo Administración o Administrador puede verificar el traspaso de propietario post-venta.',
        );

        $placaRaw = trim((string) ($vehiculo->placa ?: $vehiculo->id_vehiculo));
        $placa = strtoupper(preg_replace('/[^A-Z0-9]/', '', $placaRaw) ?? '');
        $resultado = $this->ejecutarConsultaPropietarioCli($placa);

        $ventaReciente = Venta::query()
            ->with('cliente:id_cliente,nombre,apellido')
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->where('estado', '!=', 'cancelada')
            ->orderByDesc('id_venta')
            ->first();

        $compradorNombre = $ventaReciente?->cliente
            ? trim(($ventaReciente->cliente->nombre ?? '').' '.($ventaReciente->cliente->apellido ?? ''))
            : null;

        $vehiculo->loadMissing(['clienteVendedor:id_cliente,nombre,apellido', 'proveedor:id_proveedor,nombre']);
        $propietarioAnterior = $vehiculo->clienteVendedor?->nombre_completo
            ?? $vehiculo->proveedor?->nombre
            ?? null;

        $payload = [
            'ok' => (bool) ($resultado['ok'] ?? false),
            'placa' => $placa,
            'propietario_oficial' => trim((string) ($resultado['nombre'] ?? '')),
            'error' => $resultado['error'] ?? null,
            'comprador_registrado' => $compradorNombre ?: null,
            'propietario_anterior_ingreso' => $propietarioAnterior,
        ];

        if (! $payload['ok'] && config('app.debug') && ! empty($resultado['debug_stdout'])) {
            $payload['debug_stdout'] = $resultado['debug_stdout'];
        }

        return response()->json($payload);
    }

    public function confirmarTraspasoPropietario(Request $request, Vehiculo $vehiculo): JsonResponse
    {
        abort_unless(
            $this->consultaService->puedeSubirContrato($request->user()),
            403,
            'Solo Administración o Administrador puede confirmar la verificación de traspaso post-venta.',
        );

        $validated = $request->validate([
            'propietario_oficial' => ['nullable', 'string', 'max:180'],
        ]);

        $propietarioOficial = trim((string) ($validated['propietario_oficial'] ?? ''));

        DB::transaction(function () use ($request, $vehiculo, $propietarioOficial): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $vehiculoBloqueado->update([
                'traspaso_propietario_verificado' => true,
                'traspaso_verificado_at' => now(),
                'traspaso_verificado_por_user_id' => $request->user()->id,
                'ultimo_propietario_consultado' => $propietarioOficial !== '' ? $propietarioOficial : $vehiculoBloqueado->ultimo_propietario_consultado,
            ]);

            $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Verificación Post-Venta Traspaso']);
            $nombreDetalle = $propietarioOficial !== '' ? $propietarioOficial : 'Confirmado manualmente';

            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                'id_usuario' => $request->user()->id,
                'descripcion' => "Verificación post-venta (30+ días): Traspaso de dominio confirmado. Nuevo propietario registrado: {$nombreDetalle}.",
                'fecha_movimiento' => now(),
            ]);
        });

        return response()->json([
            'success' => true,
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'traspaso_propietario_verificado' => true,
            'ultimo_propietario_consultado' => $propietarioOficial !== '' ? $propietarioOficial : null,
            'message' => "Traspaso de dominio de {$vehiculo->id_vehiculo} confirmado y registrado en el Kardex.",
        ]);
    }

    /**
     * Ejecuta `scripts/auditoria/propietario.cjs` vía `exec()` heredando el entorno completo de Windows.
     *
     * @return array{ok: bool, nombre: string, error: ?string, debug_stdout?: string}
     */
    protected function ejecutarConsultaPropietarioCli(string $placa): array
    {
        $nodeConfig = (string) env('NODE_BINARY_PATH', '');
        if ($nodeConfig !== '') {
            $nodeBin = str_contains($nodeConfig, ' ') && ! str_starts_with($nodeConfig, '"')
                ? "\"{$nodeConfig}\""
                : $nodeConfig;
        } else {
            // Sin comillas externas cuando no hay espacios para evitar que cmd.exe recorte comillas en Windows
            $nodeBin = file_exists('C:\laragon\bin\nodejs\node-v22\node.exe')
                ? 'C:\laragon\bin\nodejs\node-v22\node.exe'
                : 'node';
        }

        $script = base_path('scripts/auditoria/propietario.cjs');

        if (! file_exists($script)) {
            return [
                'ok' => false,
                'nombre' => '',
                'error' => 'No se encontró el script scripts/auditoria/propietario.cjs.',
            ];
        }

        // $placa ya está sanitizada a [A-Z0-9]; pasarla sin comillas evita que cmd.exe elimine comillas externas
        $placaLimpia = strtoupper(preg_replace('/[^A-Z0-9]/', '', $placa) ?? '');
        $comando = "{$nodeBin} \"{$script}\" {$placaLimpia} 2>&1";
        $output = [];
        $codigoSalida = 0;

        exec($comando, $output, $codigoSalida);

        $salidaTexto = trim(implode("\n", $output));
        $inicioJson = strpos($salidaTexto, '{');
        $finJson = strrpos($salidaTexto, '}');
        $datos = ($inicioJson !== false && $finJson !== false && $finJson >= $inicioJson)
            ? json_decode(substr($salidaTexto, $inicioJson, $finJson - $inicioJson + 1), true)
            : null;

        if (is_array($datos)) {
            $propietarioOficial = trim((string) (
                $datos['nombre']
                ?? (is_string($datos['propietario'] ?? null) ? $datos['propietario'] : ($datos['propietario']['nombre'] ?? null))
                ?? ($datos['data']['nombre'] ?? $datos['data']['name'] ?? null)
                ?? ($datos['owner'] ?? '')
            ));

            $estadoExitoso = (bool) ($datos['ok'] ?? (($datos['status'] ?? '') === 'success'));

            if ($propietarioOficial !== '' && ($estadoExitoso || ! array_key_exists('ok', $datos))) {
                return [
                    'ok' => true,
                    'nombre' => $propietarioOficial,
                    'error' => null,
                ];
            }

            $detalleError = trim((string) ($datos['motivo'] ?? $datos['error'] ?? $datos['message'] ?? ''));

            return [
                'ok' => false,
                'nombre' => '',
                'error' => $detalleError !== ''
                    ? $detalleError
                    : 'No se encontró un nombre de propietario registrado para esta placa.',
                'debug_stdout' => $salidaTexto,
            ];
        }

        return [
            'ok' => false,
            'nombre' => '',
            'error' => $salidaTexto !== ''
                ? "Error al consultar el propietario (código {$codigoSalida}): ".mb_substr($salidaTexto, 0, 220)
                : 'No se obtuvo respuesta del servicio de consulta de propietario.',
            'debug_stdout' => $salidaTexto,
        ];
    }

    public function subirMatriculaActualizada(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $this->asegurarGestionAdministrativa($request->user(), 'Solo Administración o Administrador puede cargar la matrícula actualizada.');

        $request->validate([
            'archivo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ], [
            'archivo.required' => 'Debes seleccionar el PDF o imagen de la matrícula actualizada.',
        ]);

        // Almacenamiento estrictamente privado en disco 'local' (storage/app/private/documentos/matriculas)
        $rutaNueva = $request->file('archivo')->store(
            "documentos/matriculas/{$vehiculo->id_vehiculo}",
            'local',
        );

        if (! is_string($rutaNueva)) {
            throw new RuntimeException('No se pudo almacenar la matrícula actualizada en almacenamiento privado.');
        }

        $rutaAnterior = null;

        try {
            DB::transaction(function () use ($request, $vehiculo, $rutaNueva, &$rutaAnterior): void {
                $docExistente = Documentos_vehiculo::query()
                    ->where('id_vehiculo', $vehiculo->id_vehiculo)
                    ->lockForUpdate()
                    ->first();

                $rutaAnterior = $docExistente?->ruta_matricula_actualizada_pdf;

                Documentos_vehiculo::updateOrCreate(
                    ['id_vehiculo' => $vehiculo->id_vehiculo],
                    ['ruta_matricula_actualizada_pdf' => $rutaNueva],
                );

                $vehiculo->update([
                    'ruta_matricula_actualizada' => $rutaNueva,
                    'matricula_actualizada_at' => now(),
                ]);

                $tipoMovimiento = Tipo_movimiento::firstOrCreate([
                    'nombre' => 'Matrícula Actualizada Cargada',
                ]);

                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                    'id_usuario' => $request->user()->id,
                    'descripcion' => "Matrícula actualizada (generada) cargada en almacenamiento privado por {$request->user()->name}.",
                    'fecha_movimiento' => now(),
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($rutaNueva);
            throw $exception;
        }

        if (is_string($rutaAnterior) && $rutaAnterior !== '' && $rutaAnterior !== $rutaNueva) {
            Storage::disk('local')->delete($rutaAnterior);
        }

        return back()->with('success', "Matrícula actualizada de {$vehiculo->id_vehiculo} guardada correctamente.");
    }

    public function descargarMatriculaActualizada(Request $request, Vehiculo $vehiculo): StreamedResponse
    {
        $this->asegurarAccesoInventario($request->user());

        $ruta = $vehiculo->ruta_matricula_actualizada
            ?: Documentos_vehiculo::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->value('ruta_matricula_actualizada_pdf');

        abort_unless(
            is_string($ruta) && $ruta !== '' && Storage::disk('local')->exists($ruta),
            404,
            'No se encontró la matrícula actualizada para este vehículo.',
        );

        $headers = ['X-Content-Type-Options' => 'nosniff'];

        if ($request->boolean('inline')) {
            return Storage::disk('local')->response($ruta, null, $headers);
        }

        $extension = pathinfo($ruta, PATHINFO_EXTENSION) ?: 'pdf';

        return Storage::disk('local')->download(
            $ruta,
            "matricula-actualizada-{$vehiculo->id_vehiculo}.{$extension}",
            $headers,
        );
    }

    public function generarOrdenPagoMatricula(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        abort_unless(
            $this->consultaService->puedeSubirContrato($request->user()),
            403,
            'Solo Administración o Administrador puede generar órdenes de pago de matrícula.',
        );

        $metodo = strtolower(trim((string) ($vehiculo->metodo_ingreso ?? '')));
        if (! in_array($metodo, ['nuevos', 'nuevo', 'empresa_nuevos', 'empresa_nuevo'], true)) {
            throw ValidationException::withMessages([
                'monto' => 'La generación directa de orden de pago de matrícula aplica únicamente a vehículos de categoría Nuevos.',
            ]);
        }

        $validated = $request->validate([
            'monto' => ['required', 'numeric', 'min:0.01', 'max:99999999.99'],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ], [
            'monto.required' => 'Debes ingresar el valor a pagar de la matrícula.',
            'monto.numeric' => 'El valor de la matrícula debe ser numérico.',
            'monto.min' => 'El valor de la matrícula debe ser mayor a $0.00.',
        ]);

        $monto = round((float) $validated['monto'], 2);
        $observaciones = trim((string) ($validated['observaciones'] ?? ''));
        $usuario = $request->user();
        $ordenCreada = null;

        DB::transaction(function () use ($vehiculo, $monto, $observaciones, $usuario, &$ordenCreada): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $yaExisteActiva = OrdenPagoProveedor::query()
                ->where('vehiculo_id', $vehiculoBloqueado->id_vehiculo)
                ->where('categoria_pago', OrdenPagoProveedor::CATEGORIA_MATRICULA)
                ->whereIn('estado', [OrdenPagoProveedor::ESTADO_PENDIENTE, OrdenPagoProveedor::ESTADO_PAGADO])
                ->lockForUpdate()
                ->exists();

            if ($yaExisteActiva) {
                throw ValidationException::withMessages([
                    'monto' => 'Ya existe una orden de pago de matrícula activa para este vehículo.',
                ]);
            }

            $ahora = now();
            $ordenCreada = OrdenPagoProveedor::query()->create([
                'numero_orden' => OrdenPagoProveedor::generarNumeroOrden(),
                'vehiculo_id' => $vehiculoBloqueado->id_vehiculo,
                'proveedor_id' => null,
                'notaria_id' => null,
                'proveedor_origen_id' => $vehiculoBloqueado->id_proveedor,
                'concepto' => "Pago de Matrícula — {$vehiculoBloqueado->id_vehiculo}",
                'categoria_pago' => OrdenPagoProveedor::CATEGORIA_MATRICULA,
                'subtotal' => $monto,
                'iva' => 0,
                'retencion' => 0,
                'monto' => $monto,
                'monto_referencia' => $monto,
                'estado' => OrdenPagoProveedor::ESTADO_PENDIENTE,
                'fecha_emision' => $ahora,
                'observaciones' => $observaciones !== '' ? $observaciones : null,
                'creado_por' => $usuario->id,
            ]);

            app(ContabilidadService::class)->registrarDesdeModulo([
                'tipo_movimiento' => 'cxp',
                'origen_modulo' => 'Pago a Proveedores',
                'referencia_tabla' => 'ordenes_pago_proveedores',
                'referencia_id' => $ordenCreada->id,
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_proveedor' => null,
                'aplicar_retencion_proveedor_default' => false,
                'user_id' => $usuario->id,
                'fecha_emision_factura' => $ahora->toDateString(),
                'razon_social_emisor' => 'Matrícula Vehicular',
                'total_factura' => $monto,
                'beneficiario' => 'Matrícula Vehicular',
                'estado' => 'pendiente',
                'observaciones' => $observaciones !== '' ? $observaciones : "Orden {$ordenCreada->numero_orden} de pago de matrícula.",
            ]);

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Orden de Pago de Matrícula']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => sprintf(
                    'Orden de pago de matrícula %s generada por %s ($%s) y enviada a Pago a Proveedores.%s',
                    $ordenCreada->numero_orden,
                    $usuario->name,
                    number_format($monto, 2),
                    $observaciones !== '' ? " Detalle: {$observaciones}" : '',
                ),
                'fecha_movimiento' => $ahora,
            ]);
        });

        return back()->with(
            'success',
            sprintf(
                'Orden de pago de matrícula %s generada ($%s) y enviada al módulo Pago a Proveedores.',
                $ordenCreada->numero_orden,
                number_format($monto, 2),
            ),
        );
    }

    public function configurarTramitesAdmin(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        abort_unless(
            $this->consultaService->puedeSubirContrato($request->user()),
            403,
            'Solo Administración o Administrador puede gestionar trámites de matrícula y transferencia.',
        );

        $validated = $request->validate([
            'solicitar_matricula' => ['required', 'boolean'],
            'solicitar_transferencia' => ['required', 'boolean'],
        ]);

        $vehiculo->update([
            'solicitar_matricula' => (bool) $validated['solicitar_matricula'],
            'solicitar_transferencia' => (bool) $validated['solicitar_transferencia'],
        ]);

        return back()->with('success', "Trámites administrativos actualizados para {$vehiculo->id_vehiculo}.");
    }

    public function saldarTramiteAdmin(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        abort_unless(
            $this->consultaService->puedeSubirContrato($request->user()),
            403,
            'Solo Administración o Administrador puede saldar trámites administrativos.',
        );

        $validated = $request->validate([
            'tipo' => ['required', Rule::in(['matricula', 'transferencia'])],
            'monto' => ['required', 'numeric', 'min:0.01'],
            'comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'fecha_comprobante' => ['nullable', 'date'],
            'nombre_pagador' => ['nullable', 'string', 'max:180'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'banco_comprobante' => ['nullable', 'string', 'max:120'],
            'lectura_manual_forzada' => ['nullable', 'boolean'],
            'datos_ocr_comprobante' => ['nullable', 'string', 'max:4000'],
        ]);

        $tipo = (string) $validated['tipo'];
        $monto = round((float) $validated['monto'], 2);

        $rutaComprobante = $request->file('comprobante')->store(
            "vehiculos/{$vehiculo->id_vehiculo}/tramites/{$tipo}",
            'local',
        );

        if (! is_string($rutaComprobante)) {
            throw new RuntimeException('No se pudo almacenar el comprobante del trámite en disco privado.');
        }

        $datosOcr = null;
        if (is_string($validated['datos_ocr_comprobante'] ?? null) && trim($validated['datos_ocr_comprobante']) !== '') {
            $dec = json_decode($validated['datos_ocr_comprobante'], true);
            if (is_array($dec)) {
                $datosOcr = $dec;
            }
        }

        $rutaAnterior = null;

        try {
            DB::transaction(function () use ($request, $vehiculo, $tipo, $monto, $validated, $rutaComprobante, $datosOcr, &$rutaAnterior): void {
                $bloqueado = Vehiculo::query()
                    ->whereKey($vehiculo->id_vehiculo)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($tipo === 'matricula') {
                    $rutaAnterior = $bloqueado->ruta_comprobante_tramite_matricula;
                    $tipoPropio = TipoContrato::firstOrCreate(
                        ['nombre' => 'Propio'],
                        ['requiere_documento' => false, 'cantidad_documentos' => 0],
                    );

                    $bloqueado->update([
                        'solicitar_matricula' => true,
                        'matricula_tramite_saldada' => true,
                        'monto_tramite_matricula' => $monto,
                        'ruta_comprobante_tramite_matricula' => $rutaComprobante,
                        'id_tipo_contrato' => $tipoPropio->id_tipo_contrato,
                        'matricula_pagada_en' => now(),
                    ]);

                    Documentos_vehiculo::query()
                        ->where('id_vehiculo', $bloqueado->id_vehiculo)
                        ->update(['id_tipo_contrato' => $tipoPropio->id_tipo_contrato]);

                    $concepto = 'Generación de matrícula (Inventario)';
                    $refCosto = 400000001;
                    $tipoMovNombre = 'Trámite Generación de Matrícula';
                } else {
                    $rutaAnterior = $bloqueado->ruta_comprobante_tramite_transferencia;

                    $bloqueado->update([
                        'solicitar_transferencia' => true,
                        'transferencia_tramite_saldada' => true,
                        'monto_tramite_transferencia' => $monto,
                        'ruta_comprobante_tramite_transferencia' => $rutaComprobante,
                    ]);

                    $concepto = 'Transferencia de dominio (Inventario)';
                    $refCosto = 400000002;
                    $tipoMovNombre = 'Trámite Transferencia de Dominio';
                }

                CostoVehiculoService::registrarDesdeOrigenExterno(
                    $bloqueado,
                    'Inventario',
                    $refCosto,
                    [
                        'user_id' => $request->user()->id,
                        'categoria' => 'Trámites / Matrícula / Multas',
                        'concepto' => $concepto,
                        'monto' => $monto,
                        'fecha_pago' => ! empty($validated['fecha_comprobante']) ? (string) $validated['fecha_comprobante'] : now()->format('Y-m-d'),
                        'nombre_pagador' => trim((string) ($validated['nombre_pagador'] ?? '')) ?: null,
                        'numero_comprobante' => trim((string) ($validated['numero_comprobante'] ?? '')) ?: null,
                        'banco_comprobante' => trim((string) ($validated['banco_comprobante'] ?? '')) ?: null,
                        'ruta_comprobante' => $rutaComprobante,
                        'lectura_manual_forzada' => (bool) ($validated['lectura_manual_forzada'] ?? false),
                        'datos_ocr_json' => $datosOcr,
                    ],
                );

                $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => $tipoMovNombre]);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $bloqueado->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                    'id_usuario' => $request->user()->id,
                    'descripcion' => sprintf(
                        '%s saldada por $%s (registrado en Costos)%s.',
                        $concepto,
                        number_format($monto, 2, '.', ','),
                        $tipo === 'matricula' ? ' · Tipo de contrato actualizado automáticamente a Propio' : '',
                    ),
                    'fecha_movimiento' => now(),
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($rutaComprobante);
            throw $exception;
        }

        if (is_string($rutaAnterior) && $rutaAnterior !== '' && $rutaAnterior !== $rutaComprobante) {
            Storage::disk('local')->delete($rutaAnterior);
        }

        $etiqueta = $tipo === 'matricula' ? 'Generación de matrícula' : 'Transferencia de dominio';

        return back()->with('success', "{$etiqueta} saldada ($".number_format($monto, 2).") y sumada a Costos de {$vehiculo->id_vehiculo}.");
    }

    public function descargarComprobanteTramiteAdmin(Request $request, Vehiculo $vehiculo, string $tipo): StreamedResponse
    {
        abort_unless(
            $this->consultaService->puedeSubirContrato($request->user()),
            403,
        );
        abort_unless(in_array($tipo, ['matricula', 'transferencia'], true), 404);

        $ruta = $tipo === 'matricula'
            ? $vehiculo->ruta_comprobante_tramite_matricula
            : $vehiculo->ruta_comprobante_tramite_transferencia;

        $diskName = 'local';
        if (! is_string($ruta) || $ruta === '' || ! Storage::disk('local')->exists($ruta)) {
            $validacion = ValidacionDocumento::query()
                ->where('placa', $vehiculo->id_vehiculo)
                ->latest('id')
                ->first();
            $rutaFallback = $tipo === 'matricula'
                ? $validacion?->ruta_comprobante_generar_matricula
                : $validacion?->ruta_comprobante_transferencia_dominio;
            $defaultDisk = (string) config('filesystems.default', 'local');
            if (is_string($rutaFallback) && $rutaFallback !== '' && $defaultDisk !== 'public' && Storage::disk($defaultDisk)->exists($rutaFallback)) {
                $ruta = $rutaFallback;
                $diskName = $defaultDisk;
            } elseif (is_string($rutaFallback) && $rutaFallback !== '' && Storage::disk('local')->exists($rutaFallback)) {
                $ruta = $rutaFallback;
                $diskName = 'local';
            } else {
                abort(404, 'Comprobante del trámite no encontrado.');
            }
        }

        $ext = pathinfo($ruta, PATHINFO_EXTENSION) ?: 'pdf';

        return Storage::disk($diskName)->download(
            $ruta,
            "comprobante-{$tipo}-{$vehiculo->id_vehiculo}.{$ext}",
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }

    public function confirmarPropietarioEmpresa(Request $request, Vehiculo $vehiculo): JsonResponse
    {
        abort_unless(
            $this->consultaService->puedeSubirContrato($request->user()),
            403,
            'Solo Administración o Administrador puede confirmar el traspaso a nombre del concesionario.',
        );

        $validated = $request->validate([
            'propietario_oficial' => ['nullable', 'string', 'max:180'],
        ]);

        $propietarioOficial = trim((string) ($validated['propietario_oficial'] ?? ''));

        DB::transaction(function () use ($request, $vehiculo, $propietarioOficial): void {
            $bloqueado = Vehiculo::query()
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $bloqueado->update([
                'transferencia_empresa_verificada' => true,
                'transferencia_empresa_verificada_at' => now(),
                'propietario_empresa_confirmado' => $propietarioOficial !== '' ? $propietarioOficial : ($bloqueado->propietario_empresa_confirmado ?: 'Concesionario confirmado'),
            ]);

            $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Traspaso a Nombre del Concesionario']);
            $nombreDetalle = $propietarioOficial !== '' ? $propietarioOficial : 'Confirmado manualmente';

            Movimientos_vehiculo::create([
                'id_vehiculo' => $bloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                'id_usuario' => $request->user()->id,
                'descripcion' => "Verificación de transferencia de dominio: Confirmado que el vehículo ya figura a nuestro nombre ({$nombreDetalle}).",
                'fecha_movimiento' => now(),
            ]);
        });

        return response()->json([
            'success' => true,
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'transferencia_empresa_verificada' => true,
            'propietario_empresa_confirmado' => $propietarioOficial !== '' ? $propietarioOficial : 'Concesionario confirmado',
            'message' => "Transferencia de dominio a nombre del concesionario confirmada para {$vehiculo->id_vehiculo}.",
        ]);
    }

    public function comprobanteMulta(Request $request, Vehiculo $vehiculo, MultaVehiculo $multa): StreamedResponse
    {
        abort_unless(
            $this->consultaService->puedeVerDatosFinancieros($request->user()),
            403,
            'No tienes permiso para acceder a comprobantes de multas.',
        );

        return $this->multasPagosService->descargarComprobanteMulta($vehiculo, $multa);
    }

    public function solicitarEntregaCustodia(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $usuario = $request->user();
        abort_unless(
            $usuario !== null && $usuario->hasAnyRole(self::ROLES_GESTION_CUSTODIA),
            403,
            'No tienes permiso para solicitar entregas de custodia.',
        );

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*' => ['required', 'string', Rule::in(array_keys(CustodiaDocumentoVehiculo::ITEMS))],
            'usuario_recepcion_id' => ['nullable', 'integer', 'exists:users,id'],
            'patio_destino_id' => ['required', 'integer', 'exists:patios,id_patio'],
            'observacion' => ['nullable', 'string', 'max:500'],
            'es_autosolicitud' => ['nullable', 'boolean'],
        ]);

        $esAutosolicitud = (bool) ($validated['es_autosolicitud'] ?? false);
        if ($esAutosolicitud) {
            abort_unless(
                $usuario->hasAnyRole(self::ROLES_ADMINISTRATIVOS)
                    || $this->consultaService->puedeTransferirPatio($usuario),
                403,
                'Solo Administración, Jefe de Patio o Administrador puede registrar una autosolicitud directa.',
            );
        }

        $this->custodiaDocumentosService->solicitarEntrega(
            $vehiculo,
            $validated['items'],
            (int) $validated['patio_destino_id'],
            $esAutosolicitud
                ? $request->user()->id
                : (isset($validated['usuario_recepcion_id']) ? (int) $validated['usuario_recepcion_id'] : null),
            $validated['observacion'] ?? null,
            $request->user(),
            $esAutosolicitud,
        );

        return back()->with(
            'success',
            $esAutosolicitud
                ? 'Autosolicitud registrada y recibida correctamente por el mismo usuario.'
                : 'Solicitud de entrega-recepción enviada correctamente.',
        );
    }

    public function confirmarRecepcionCustodia(
        Request $request,
        Vehiculo $vehiculo,
        CustodiaDocumentoVehiculo $custodia,
    ): RedirectResponse {
        $this->custodiaDocumentosService->confirmarRecepcion($vehiculo, $custodia, $request->user());

        return back()->with('success', 'Recepción confirmada y custodia asignada al patio destino de la solicitud.');
    }

    public function transferirPatio(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        abort_unless(
            $this->consultaService->puedeTransferirPatio($request->user()),
            403,
            'Solo los roles Vendedor (Jefe de Patio) o Administrador pueden transferir vehículos de patio.',
        );

        $validated = $request->validate([
            'patio_destino_id' => ['required', 'integer', 'exists:patios,id_patio'],
            'usuario_recepcion_id' => ['required', 'integer', 'exists:users,id'],
            'items' => ['required', 'array', 'min:1'],
            'items.*' => ['required', 'string', Rule::in(array_keys(CustodiaDocumentoVehiculo::ITEMS))],
            'observacion' => ['nullable', 'string', 'max:500'],
        ]);

        $this->custodiaDocumentosService->solicitarTransferenciaPatio(
            $vehiculo,
            $validated['items'],
            (int) $validated['patio_destino_id'],
            (int) $validated['usuario_recepcion_id'],
            $validated['observacion'] ?? null,
            $request->user(),
        );

        return back()->with('success', 'Transferencia de patio registrada y solicitud de recepción enviada al usuario destino.');
    }

    public function registrarAbonoPago(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        abort_unless(
            $this->consultaService->puedeVerDatosFinancieros($request->user()),
            403,
            'No tienes permiso para registrar pagos o abonos.',
        );

        $validated = $request->validate([
            'comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'monto' => ['required', 'numeric', 'gt:0'],
            'fecha_pago' => ['nullable', 'date'],
        ]);

        $this->multasPagosService->registrarAbono(
            $vehiculo,
            $request->file('comprobante'),
            (float) $validated['monto'],
            $validated['fecha_pago'] ?? null,
            $request->user(),
        );

        return back()->with('success', 'Comprobante y abono registrados correctamente.');
    }

    public function comprobantePago(Request $request, Vehiculo $vehiculo, PagoVehiculo $pago): StreamedResponse
    {
        abort_unless(
            $this->consultaService->puedeVerDatosFinancieros($request->user()),
            403,
            'No tienes permiso para acceder a comprobantes de pago.',
        );

        return $this->multasPagosService->descargarComprobantePago($vehiculo, $pago);
    }

    public function subirContrato(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        abort_unless(
            $this->consultaService->puedeSubirContrato($request->user()),
            403,
            'Solo el área Administrativa o el Administrador puede subir contratos.',
        );

        $vehiculo->loadMissing('tipoContrato');

        if (strtolower(trim((string) ($vehiculo->metodo_ingreso ?? ''))) === 'empresa' && $vehiculo->id_tipo_contrato === null) {
            $tipoCompraVenta = TipoContrato::firstOrCreate(
                ['nombre' => 'Contrato de compra y venta'],
                ['requiere_documento' => true, 'cantidad_documentos' => 1],
            );
            $vehiculo->update(['id_tipo_contrato' => $tipoCompraVenta->id_tipo_contrato]);
            $vehiculo->setRelation('tipoContrato', $tipoCompraVenta);
        }

        if ($vehiculo->tipoContrato !== null && ! $vehiculo->tipoContrato->requiere_documento) {
            throw ValidationException::withMessages([
                'contrato' => "El tipo de contrato «{$vehiculo->tipoContrato->nombre}» no requiere ni habilita la carga de documentos.",
            ]);
        }

        $esDobleContrato = ($vehiculo->tipoContrato?->cantidadDocumentosRequeridos() ?? 1) >= 2;

        $reglas = [
            'contrato' => [$esDobleContrato ? 'nullable' : 'required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'contrato_2' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ];

        $request->validate($reglas);

        $archivo1 = $request->file('contrato');
        $archivo2 = $esDobleContrato ? $request->file('contrato_2') : null;

        if ($archivo1 === null && $archivo2 === null) {
            throw ValidationException::withMessages([
                'contrato' => 'Debes seleccionar al menos un archivo de contrato para subir.',
            ]);
        }

        $this->custodiaDocumentosService->subirContratosPrivados($vehiculo, $archivo1, $archivo2);

        $mensaje = ($archivo1 !== null && $archivo2 !== null)
            ? 'Los 2 documentos del Doble Contrato fueron guardados correctamente en almacenamiento privado.'
            : 'Contrato guardado correctamente en almacenamiento privado.';

        return back()->with('success', $mensaje);
    }

    public function descargarContrato(Request $request, Vehiculo $vehiculo): StreamedResponse
    {
        abort_unless(
            $this->consultaService->puedeDescargarContratoEnInventario($request->user()),
            403,
            'El rol Vendedor solo puede descargar el contrato de compra desde el módulo Mis Ventas.',
        );

        $numero = (int) $request->query('numero', 1) === 2 ? 2 : 1;

        return $this->custodiaDocumentosService->descargarContrato($vehiculo, $numero);
    }

    public function descargarDocumento(Request $request, Vehiculo $vehiculo, string $tipo): StreamedResponse
    {
        $usuario = $request->user();
        $this->asegurarAccesoInventario($usuario);

        if (
            in_array($tipo, ['cedula', 'factura', 'comprobante_pago', 'constancia', 'acta_entrega', 'cuv'], true)
            && ! $usuario->hasAnyRole([...self::ROLES_ADMINISTRATIVOS, 'Contabilidad', 'Vendedor'])
        ) {
            abort(403, 'No tienes permiso para descargar este documento confidencial.');
        }

        if (
            in_array($tipo, ['matricula', 'revision'], true)
            && ! $usuario->hasAnyRole([...self::ROLES_GESTION_CUSTODIA, 'Contabilidad'])
        ) {
            abort(403, 'No tienes permiso para descargar este documento vehicular.');
        }

        if ($this->consultaService->esSoloVendedor($usuario)) {
            $vehiculo->loadMissing('estado:id_estado,nombre');
            abort_if(
                ! (bool) $vehiculo->facturado
                || in_array($vehiculo->estado?->nombre, InventarioConsultaService::ESTADOS_OCULTOS_VENDEDOR, true),
                403,
                'Este vehículo aún no está disponible para el equipo de ventas.',
            );
        }

        if (in_array($tipo, ['contrato', 'contrato_2'], true)) {
            abort_unless(
                $this->consultaService->puedeDescargarContratoEnInventario($request->user()),
                403,
                'El rol Vendedor solo puede descargar el contrato de compra desde el módulo Mis Ventas.',
            );
        }

        $inline = $request->boolean('inline');
        $puedeVerFinancieros = $this->consultaService->puedeVerDatosFinancieros($request->user());

        return $this->custodiaDocumentosService->servirDocumentoExpediente(
            $vehiculo,
            $tipo,
            $inline,
            $puedeVerFinancieros,
        );
    }

    public function subirDocumentoVehiculoNuevo(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $this->asegurarGestionAdministrativa($request->user(), 'Solo Administración o Administrador puede cargar documentos de vehículos nuevos.');

        $validated = $request->validate([
            'tipo' => ['required', 'string', 'in:matricula,revision,factura'],
            'archivo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ]);

        $this->custodiaDocumentosService->subirDocumentoVehiculoNuevo(
            $vehiculo,
            $validated['tipo'],
            $request->file('archivo'),
        );

        $etiquetas = [
            'matricula' => 'Matrícula',
            'revision' => 'Revisión (RTV / Inspección)',
            'factura' => 'Factura',
        ];
        $etiqueta = $etiquetas[$validated['tipo']] ?? 'Documento';

        return back()->with('success', "{$etiqueta} guardada correctamente en almacenamiento privado.");
    }

    public function subirMatriculaNuevo(Request $request, Vehiculo $vehiculo): JsonResponse|RedirectResponse
    {
        $this->asegurarGestionAdministrativa($request->user(), 'Solo Administración o Administrador puede cargar la matrícula de vehículos nuevos.');

        $validated = $request->validate([
            'archivo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'autocompletar_ia' => ['nullable', 'boolean'],
        ], [
            'archivo.required' => 'Debes seleccionar la foto o PDF de la matrícula.',
        ]);

        $autocompletar = array_key_exists('autocompletar_ia', $validated)
            ? (bool) $validated['autocompletar_ia']
            : true;

        $resultado = $this->completarFichaMatriculaNuevoService->procesarMatriculaNuevo(
            $vehiculo,
            $request->file('archivo'),
            $request->user(),
            $autocompletar,
        );

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                ...$resultado,
            ]);
        }

        return back()->with('success', $resultado['mensaje']);
    }

    public function actualizarPrecioVenta(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        abort_unless(
            $request->user()?->hasRole('Administrador'),
            403,
            'Solo el Administrador puede fijar o modificar los precios de venta.',
        );

        $validated = $request->validate([
            'precio_venta' => ['required', 'numeric', 'min:0', 'max:999999999999.99'],
            'precio_final' => ['nullable', 'numeric', 'min:0', 'lte:precio_venta', 'max:999999999999.99'],
        ], [
            'precio_final.lte' => 'El Precio Final (mínimo) no puede ser mayor al Precio de Lista.',
        ]);

        DB::transaction(function () use ($vehiculo, $validated): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($vehiculo->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $precioFinal = isset($validated['precio_final']) && $validated['precio_final'] !== ''
                ? round((float) $validated['precio_final'], 2)
                : null;

            $vehiculoBloqueado->update([
                'precio_venta' => round((float) $validated['precio_venta'], 2),
                'precio_final' => $precioFinal,
            ]);
        });

        return back()->with('success', 'Precios de venta actualizados correctamente.');
    }

    public function confirmarRecepcionLlaves(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        abort_unless(
            $request->user() !== null && $request->user()->hasAnyRole(self::ROLES_GESTION_CUSTODIA),
            403,
            'No tienes permiso para confirmar la recepción física de llaves.',
        );

        $validated = $request->validate([
            'cantidad_llaves_fisicas' => ['nullable', 'integer', 'min:1', 'max:10'],
            'observacion_llaves' => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $vehiculo, $validated): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($vehiculo->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $cantidadFisicas = isset($validated['cantidad_llaves_fisicas'])
                ? (int) $validated['cantidad_llaves_fisicas']
                : max(1, (int) ($vehiculoBloqueado->cantidad_llaves_confirmadas ?? 1));
            $cantidadConfirmadas = max((int) ($vehiculoBloqueado->cantidad_llaves_confirmadas ?? 0), $cantidadFisicas);
            $observacion = isset($validated['observacion_llaves']) && trim((string) $validated['observacion_llaves']) !== ''
                ? trim((string) $validated['observacion_llaves'])
                : $vehiculoBloqueado->observacion_llaves;

            $vehiculoBloqueado->update([
                'llaves_en_posesion' => true,
                'cantidad_llaves_fisicas' => $cantidadFisicas,
                'cantidad_llaves_confirmadas' => $cantidadConfirmadas,
                'fecha_recepcion_llaves' => now(),
                'observacion_llaves' => $observacion,
            ]);

            $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Recepción Física de Llaves']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                'id_usuario' => $request->user()->id,
                'descripcion' => sprintf(
                    'Recepción física confirmada por %s (ID: %d): %d llave(s) en posesión de la empresa.%s',
                    $request->user()->name,
                    $request->user()->id,
                    $cantidadFisicas,
                    $observacion ? " Observación: {$observacion}" : '',
                ),
                'fecha_movimiento' => now(),
            ]);
        });

        return back()->with('success', 'Recepción física de llaves confirmada. La unidad ya figura con llaves en posesión de la empresa.');
    }

    public function confirmarRecepcionDocumentacionVenta(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        abort_unless(
            $this->consultaService->puedeSubirContrato($request->user()),
            403,
            'Solo Administración o Administrador puede confirmar la recepción física de documentación de venta.',
        );

        $venta = Venta::query()
            ->with('credito:id_credito,id_venta,estado')
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->whereNotIn('estado', ['cancelada', 'anulada'])
            ->orderByDesc('id_venta')
            ->first();

        abort_unless($venta !== null, 404, 'No existe una venta activa asociada a este vehículo.');

        $esCredito = $venta->esVentaCredito();
        $documentosRequeridos = $venta->documentosRequeridosEntrega($esCredito);

        $validated = $request->validate([
            'items_recibidos' => ['required', 'array', 'min:1'],
            'items_recibidos.*' => ['required', 'string', Rule::in(array_keys($documentosRequeridos))],
            'codigo_carpeta' => ['nullable', 'string', 'max:80'],
            'observaciones_administrativo' => ['nullable', 'string', 'max:1000'],
        ], [
            'items_recibidos.required' => 'Selecciona al menos un documento físico recibido.',
            'items_recibidos.min' => 'Selecciona al menos un documento físico recibido.',
        ]);

        $todosRecibidos = false;

        DB::transaction(function () use ($request, $vehiculo, $venta, $esCredito, $documentosRequeridos, $validated, &$todosRecibidos): void {
            $ventaBloqueada = Venta::query()
                ->whereKey($venta->id_venta)
                ->lockForUpdate()
                ->firstOrFail();

            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $entregaActual = is_array($ventaBloqueada->entrega_documentacion_fisica)
                ? $ventaBloqueada->entrega_documentacion_fisica
                : [];
            $documentosActuales = is_array($entregaActual['documentos'] ?? null)
                ? $entregaActual['documentos']
                : [];

            $itemsRecibidos = array_values(array_unique($validated['items_recibidos']));
            $ahora = now()->toDateTimeString();
            $documentosActualizados = [];

            foreach ($documentosRequeridos as $clave => $etiqueta) {
                $previo = is_array($documentosActuales[$clave] ?? null) ? $documentosActuales[$clave] : [];
                $recibido = in_array($clave, $itemsRecibidos, true);

                $documentosActualizados[$clave] = [
                    'clave' => $clave,
                    'etiqueta' => $etiqueta,
                    'entregado_vendedor' => (bool) ($previo['entregado_vendedor'] ?? false),
                    'fecha_entrega' => $previo['fecha_entrega'] ?? null,
                    'recibido_administrativo' => $recibido,
                    'fecha_recepcion' => $recibido ? ($previo['fecha_recepcion'] ?? $ahora) : null,
                ];
            }

            $todosRecibidos = count($documentosRequeridos) > 0
                && collect($documentosActualizados)->every(
                    static fn (array $doc): bool => (bool) ($doc['recibido_administrativo'] ?? false),
                );

            $codigoCarpeta = isset($validated['codigo_carpeta']) && trim((string) $validated['codigo_carpeta']) !== ''
                ? trim((string) $validated['codigo_carpeta'])
                : ($entregaActual['codigo_carpeta'] ?? null);
            $observacionesAdmin = isset($validated['observaciones_administrativo']) && trim((string) $validated['observaciones_administrativo']) !== ''
                ? trim((string) $validated['observaciones_administrativo'])
                : ($entregaActual['observaciones_administrativo'] ?? null);

            $ventaBloqueada->entrega_documentacion_fisica = array_merge($entregaActual, [
                'modalidad' => $esCredito ? 'credito' : 'contado',
                'estado' => $todosRecibidos
                    ? 'recibido_administracion'
                    : ($entregaActual['estado'] ?? 'enviado_vendedor'),
                'documentos' => $documentosActualizados,
                'receptor_id' => $request->user()->id,
                'receptor_nombre' => $request->user()->name,
                'fecha_recepcion' => $todosRecibidos ? $ahora : ($entregaActual['fecha_recepcion'] ?? null),
                'codigo_carpeta' => $codigoCarpeta,
                'observaciones_administrativo' => $observacionesAdmin,
            ]);

            if ($todosRecibidos) {
                $ventaBloqueada->estado = 'aprobada';
                $estadoVendido = EstadoVehiculo::firstOrCreate(['nombre' => 'Vendido']);
                $vehiculoBloqueado->update([
                    'id_estado' => $estadoVendido->id_estado,
                ]);
                SolicitudCompraAlistamiento::liberarRepuestosPorVenta($vehiculoBloqueado, $request->user());
            }

            $ventaBloqueada->save();

            $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Recepción Física Documentación Venta']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                'id_usuario' => $request->user()->id,
                'descripcion' => sprintf(
                    'Recepción física de documentación de venta #%d (%s) confirmada por %s (ID: %d): %d/%d documentos recibidos.%s%s%s',
                    $ventaBloqueada->id_venta,
                    $esCredito ? 'Crédito' : 'Contado',
                    $request->user()->name,
                    $request->user()->id,
                    count($itemsRecibidos),
                    count($documentosRequeridos),
                    $codigoCarpeta ? " Carpeta: {$codigoCarpeta}." : '',
                    $observacionesAdmin ? " Observaciones: {$observacionesAdmin}." : '',
                    $todosRecibidos ? ' Venta cerrada y vehículo marcado como Vendido.' : ' Recepción parcial registrada.',
                ),
                'fecha_movimiento' => now(),
            ]);
        });

        return back()->with(
            'success',
            $todosRecibidos
                ? 'Documentación física recibida completa. La venta y el vehículo pasaron a estado Vendido.'
                : 'Recepción parcial de documentos físicos guardada. Marca todos los documentos requeridos para pasar la unidad a Vendido.',
        );
    }

    public function solicitarEntregaHerramientas(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        abort_unless(
            $this->consultaService->puedeGestionarPatioYEntregas($request->user()),
            403,
            'No tienes permiso para solicitar la entrega-recepción de herramientas.',
        );

        $validated = $request->validate([
            'elementos_ids' => ['required', 'array', 'min:1'],
            'elementos_ids.*' => ['required', 'integer', 'exists:bodega_elementos,id'],
            'usuario_recepcion_id' => ['nullable', 'integer', 'exists:users,id'],
            'patio_destino_id' => ['nullable', 'integer', 'exists:patios,id_patio'],
            'observacion' => ['nullable', 'string', 'max:500'],
        ], [
            'elementos_ids.required' => 'Debes seleccionar al menos una herramienta de Bodega para solicitar.',
            'elementos_ids.min' => 'Debes seleccionar al menos una herramienta de Bodega para solicitar.',
        ]);

        $usuario = $request->user();

        DB::transaction(function () use ($vehiculo, $validated, $usuario): void {
            $elementos = BodegaElemento::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->whereIn('id', $validated['elementos_ids'])
                ->where('en_custodia', true)
                ->lockForUpdate()
                ->get();

            if ($elementos->isEmpty()) {
                throw ValidationException::withMessages([
                    'elementos_ids' => 'Las herramientas seleccionadas ya no están en custodia de Bodega para esta placa.',
                ]);
            }

            $yaPendiente = CustodiaHerramientaVehiculo::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->where('estado', 'pendiente_recepcion')
                ->lockForUpdate()
                ->exists();

            if ($yaPendiente) {
                throw ValidationException::withMessages([
                    'elementos_ids' => 'Ya existe una solicitud de entrega-recepción de herramientas pendiente para este vehículo.',
                ]);
            }

            $nombres = $elementos->pluck('nombre')->implode(', ');
            $observacion = isset($validated['observacion']) && trim((string) $validated['observacion']) !== ''
                ? trim((string) $validated['observacion'])
                : null;

            CustodiaHerramientaVehiculo::query()->create([
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'estado' => 'pendiente_recepcion',
                'usuario_entrega_id' => $usuario->id,
                'usuario_recepcion_id' => $validated['usuario_recepcion_id'] ?? null,
                'patio_destino_id' => $validated['patio_destino_id'] ?? $vehiculo->id_patio,
                'elementos_ids' => $elementos->pluck('id')->values()->all(),
                'observacion' => $observacion,
                'solicitado_en' => now(),
            ]);

            $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Solicitud Entrega Herramientas']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => "Solicitud de entrega-recepción de herramientas desde Bodega al Patio por {$usuario->name}: {$nombres}."
                    .($observacion ? " Obs.: {$observacion}" : ''),
                'fecha_movimiento' => now(),
            ]);
        });

        NotificacionService::enviarAUsuarioYRol(
            isset($validated['usuario_recepcion_id']) ? (int) $validated['usuario_recepcion_id'] : null,
            ['Jefe de Patio'],
            [
                'categoria' => 'inventario_patio',
                'prioridad' => 'media',
                'titulo' => "Entrega-Recepción de herramientas: {$vehiculo->id_vehiculo}",
                'mensaje' => "{$usuario->name} solicitó la recepción física en Patio de herramientas desde Bodega para la placa {$vehiculo->id_vehiculo}.",
                'url_accion' => '/vehiculos/inventario',
                'referencia_placa' => $vehiculo->id_vehiculo,
                'actor_nombre' => $usuario->name,
            ],
            $usuario->id,
        );

        return back()->with('success', "Solicitud de entrega-recepción de herramientas creada para {$vehiculo->id_vehiculo}.");
    }

    public function confirmarRecepcionHerramientas(
        Request $request,
        Vehiculo $vehiculo,
        CustodiaHerramientaVehiculo $custodiaHerramienta,
    ): RedirectResponse {
        abort_unless(
            $custodiaHerramienta->id_vehiculo === $vehiculo->id_vehiculo,
            404,
        );

        $usuario = $request->user();
        $puedeConfirmar = $this->consultaService->puedeGestionarPatioYEntregas($usuario)
            || ($custodiaHerramienta->usuario_recepcion_id !== null && (int) $custodiaHerramienta->usuario_recepcion_id === (int) $usuario->id);

        abort_unless(
            $puedeConfirmar,
            403,
            'No tienes permiso para confirmar la recepción física de estas herramientas.',
        );

        $validated = $request->validate([
            'elementos_recibidos_ids' => ['required', 'array', 'min:1'],
            'elementos_recibidos_ids.*' => ['required', 'integer', 'exists:bodega_elementos,id'],
            'observacion_recepcion' => ['nullable', 'string', 'max:500'],
        ], [
            'elementos_recibidos_ids.required' => 'Debes marcar al menos una herramienta recibida conforme en el checklist.',
            'elementos_recibidos_ids.min' => 'Debes marcar al menos una herramienta recibida conforme en el checklist.',
        ]);

        $recibidasCount = 0;

        DB::transaction(function () use ($vehiculo, $custodiaHerramienta, $validated, $usuario, &$recibidasCount): void {
            $custodiaBloqueada = CustodiaHerramientaVehiculo::query()
                ->whereKey($custodiaHerramienta->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($custodiaBloqueada->estado !== 'pendiente_recepcion') {
                throw ValidationException::withMessages([
                    'custodia' => 'Esta solicitud de herramientas ya fue confirmada anteriormente.',
                ]);
            }

            $idsPermitidos = is_array($custodiaBloqueada->elementos_ids) ? $custodiaBloqueada->elementos_ids : [];
            $idsConfirmados = array_values(array_intersect(
                array_map('intval', $validated['elementos_recibidos_ids']),
                array_map('intval', $idsPermitidos),
            ));

            if ($idsConfirmados === []) {
                throw ValidationException::withMessages([
                    'elementos_recibidos_ids' => 'Ninguna de las herramientas marcadas pertenece a esta solicitud.',
                ]);
            }

            $elementos = BodegaElemento::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->whereIn('id', $idsConfirmados)
                ->lockForUpdate()
                ->get();

            $observacionRecepcion = isset($validated['observacion_recepcion']) && trim((string) $validated['observacion_recepcion']) !== ''
                ? trim((string) $validated['observacion_recepcion'])
                : null;

            foreach ($elementos as $el) {
                $stockAnterior = $el->en_custodia ? $el->cantidad : 0;

                $el->update([
                    'en_custodia' => false,
                    'ubicacion_actual' => 'En Vehículo / Patio',
                ]);

                BodegaKardex::query()->create([
                    'bodega_elemento_id' => $el->id,
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'user_id' => $usuario->id,
                    'tipo_movimiento' => 'Asignación a Vehículo / Despacho',
                    'cantidad' => $el->cantidad,
                    'stock_anterior' => $stockAnterior,
                    'stock_nuevo' => 0,
                    'motivo' => sprintf(
                        'Recepción física en Patio confirmada por %s (Acta #%d)%s',
                        $usuario->name,
                        $custodiaBloqueada->id,
                        $observacionRecepcion ? " — {$observacionRecepcion}" : '',
                    ),
                ]);
            }

            $recibidasCount = $elementos->count();

            $custodiaBloqueada->update([
                'estado' => 'recibido',
                'usuario_recepcion_id' => $custodiaBloqueada->usuario_recepcion_id ?? $usuario->id,
                'elementos_recibidos_ids' => $elementos->pluck('id')->values()->all(),
                'observacion_recepcion' => $observacionRecepcion,
                'recibido_en' => now(),
            ]);

            $nombres = $elementos->pluck('nombre')->implode(', ');
            $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Recepción Física Herramientas en Patio']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => "Recepción física de herramientas en Patio confirmada por {$usuario->name}: {$nombres}."
                    .($observacionRecepcion ? " Obs.: {$observacionRecepcion}" : ''),
                'fecha_movimiento' => now(),
            ]);
        });

        return back()->with('success', "Recepción física confirmada para {$recibidasCount} herramienta(s) de {$vehiculo->id_vehiculo}. Movimiento registrado en Bodega y Kardex.");
    }

    public function solicitarAnulacion(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $usuario = $request->user();
        abort_unless(
            $usuario !== null && $usuario->hasAnyRole([...self::ROLES_ADMINISTRATIVOS, 'Contabilidad']),
            403,
            'Solo Administración, Contabilidad o Administrador puede solicitar la anulación de un vehículo.',
        );

        $validated = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:2000'],
        ], [
            'motivo.required' => 'Debes ingresar el motivo de la solicitud de anulación.',
            'motivo.min' => 'El motivo debe tener al menos 5 caracteres.',
        ]);

        $motivo = trim($validated['motivo']);

        DB::transaction(static function () use ($vehiculo, $usuario, $motivo): void {
            $vehiculoBloqueado = Vehiculo::query()
                ->with('estado:id_estado,nombre')
                ->whereKey($vehiculo->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $estadoActual = mb_strtolower(trim((string) ($vehiculoBloqueado->estado?->nombre ?? '')), 'UTF-8');
            if (in_array($estadoActual, ['inactivo', 'vendido', 'entregado'], true)) {
                throw ValidationException::withMessages([
                    'vehiculo' => 'No se puede solicitar anulación de un vehículo que ya está Inactivo, Vendido o Entregado.',
                ]);
            }

            $yaPendiente = SolicitudAnulacionVehiculo::query()
                ->where('id_vehiculo', $vehiculoBloqueado->id_vehiculo)
                ->whereIn('estado', SolicitudAnulacionVehiculo::ESTADOS_ACTIVOS)
                ->lockForUpdate()
                ->exists();

            if ($yaPendiente) {
                throw ValidationException::withMessages([
                    'vehiculo' => 'Este vehículo ya tiene una solicitud de anulación en curso.',
                ]);
            }

            SolicitudAnulacionVehiculo::query()->create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'solicitado_por_user_id' => $usuario->id,
                'motivo' => $motivo,
                'estado' => SolicitudAnulacionVehiculo::ESTADO_PENDIENTE_CONTABILIDAD,
            ]);

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Solicitud de Anulación de Vehículo']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => "Solicitud de anulación iniciada por {$usuario->name} (pendiente aprobación de Contabilidad). Motivo: {$motivo}",
                'fecha_movimiento' => now(),
            ]);
        });

        NotificacionService::enviarARol(
            ['Contabilidad'],
            [
                'categoria' => 'inventario_anulacion',
                'prioridad' => 'alta',
                'titulo' => "Solicitud de anulación pendiente de Contabilidad ({$vehiculo->id_vehiculo})",
                'mensaje' => "{$usuario->name} solicitó anular el vehículo {$vehiculo->id_vehiculo}. Motivo: {$motivo}",
                'url_accion' => '/vehiculos/inventario',
                'referencia_placa' => $vehiculo->id_vehiculo,
                'actor_nombre' => $usuario->name,
            ],
            $usuario->id,
        );

        return back()->with('success', "Solicitud de anulación registrada para {$vehiculo->id_vehiculo}. Queda pendiente de aprobación por Contabilidad.");
    }

    public function aprobarAnulacionContabilidad(Request $request, SolicitudAnulacionVehiculo $solicitud): RedirectResponse
    {
        $usuario = $request->user();
        abort_unless($usuario !== null && $usuario->hasAnyRole(['Contabilidad', 'Administrador']), 403);

        DB::transaction(static function () use ($solicitud, $usuario): void {
            $bloqueada = SolicitudAnulacionVehiculo::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($bloqueada->estado !== SolicitudAnulacionVehiculo::ESTADO_PENDIENTE_CONTABILIDAD) {
                throw ValidationException::withMessages([
                    'solicitud' => 'Esta solicitud no está pendiente de aprobación por Contabilidad.',
                ]);
            }

            $ahora = now();
            $bloqueada->update([
                'estado' => SolicitudAnulacionVehiculo::ESTADO_PENDIENTE_ADMIN,
                'aprobado_contabilidad_user_id' => $usuario->id,
                'aprobado_contabilidad_at' => $ahora,
            ]);

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Aprobación Anulación — Contabilidad']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $bloqueada->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => "Anulación aprobada en 1.ª instancia por Contabilidad ({$usuario->name}). Pendiente aprobación final de Administrador.",
                'fecha_movimiento' => $ahora,
            ]);
        });

        NotificacionService::enviarARol(
            ['Administrador'],
            [
                'categoria' => 'inventario_anulacion',
                'prioridad' => 'alta',
                'titulo' => "Anulación pendiente de aprobación final ({$solicitud->id_vehiculo})",
                'mensaje' => "Contabilidad ({$usuario->name}) aprobó la solicitud de anulación de {$solicitud->id_vehiculo}. Requiere aprobación final de Administrador.",
                'url_accion' => '/vehiculos/inventario',
                'referencia_placa' => $solicitud->id_vehiculo,
                'actor_nombre' => $usuario->name,
            ],
            $usuario->id,
        );

        return back()->with('success', "Aprobación de Contabilidad registrada para {$solicitud->id_vehiculo}. Queda pendiente la aprobación final de Administrador.");
    }

    public function aprobarAnulacionAdmin(Request $request, SolicitudAnulacionVehiculo $solicitud): RedirectResponse
    {
        $usuario = $request->user();
        abort_unless($usuario !== null && $usuario->hasRole('Administrador'), 403);

        DB::transaction(static function () use ($solicitud, $usuario): void {
            $bloqueada = SolicitudAnulacionVehiculo::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($bloqueada->estado !== SolicitudAnulacionVehiculo::ESTADO_PENDIENTE_ADMIN) {
                throw ValidationException::withMessages([
                    'solicitud' => 'No se puede ejecutar la aprobación final sin que Contabilidad haya aprobado primero.',
                ]);
            }

            $vehiculoBloqueado = Vehiculo::query()
                ->whereKey($bloqueada->id_vehiculo)
                ->lockForUpdate()
                ->firstOrFail();

            $estadoInactivo = EstadoVehiculo::firstOrCreate(['nombre' => 'Inactivo']);
            $ahora = now();

            $bloqueada->update([
                'estado' => SolicitudAnulacionVehiculo::ESTADO_APROBADA,
                'aprobado_admin_user_id' => $usuario->id,
                'aprobado_admin_at' => $ahora,
            ]);

            $vehiculoBloqueado->update([
                'id_estado' => $estadoInactivo->id_estado,
            ]);

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Anulación de Vehículo Aprobada']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculoBloqueado->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => "Anulación aprobada finalmente por Administrador ({$usuario->name}). Vehículo pasado a estado Inactivo. Motivo original: {$bloqueada->motivo}",
                'fecha_movimiento' => $ahora,
            ]);
        });

        return back()->with('success', "Vehículo {$solicitud->id_vehiculo} anulado y pasado a estado Inactivo.");
    }

    public function rechazarAnulacion(Request $request, SolicitudAnulacionVehiculo $solicitud): RedirectResponse
    {
        $usuario = $request->user();
        abort_unless($usuario !== null && $usuario->hasAnyRole(['Contabilidad', 'Administrador']), 403);

        $validated = $request->validate([
            'observacion_rechazo' => ['nullable', 'string', 'max:1000'],
        ]);

        $observacion = isset($validated['observacion_rechazo']) && trim((string) $validated['observacion_rechazo']) !== ''
            ? trim((string) $validated['observacion_rechazo'])
            : null;

        DB::transaction(static function () use ($solicitud, $usuario, $observacion): void {
            $bloqueada = SolicitudAnulacionVehiculo::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($bloqueada->estado, SolicitudAnulacionVehiculo::ESTADOS_ACTIVOS, true)) {
                throw ValidationException::withMessages([
                    'solicitud' => 'Esta solicitud de anulación ya fue procesada.',
                ]);
            }

            if (
                $bloqueada->estado === SolicitudAnulacionVehiculo::ESTADO_PENDIENTE_ADMIN
                && ! $usuario->hasRole('Administrador')
            ) {
                abort(403, 'Solo Administrador puede rechazar en la etapa final.');
            }

            $bloqueada->update([
                'estado' => SolicitudAnulacionVehiculo::ESTADO_RECHAZADA,
                'rechazado_por_user_id' => $usuario->id,
                'observacion_rechazo' => $observacion,
            ]);

            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Solicitud de Anulación Rechazada']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $bloqueada->id_vehiculo,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => "Solicitud de anulación rechazada por {$usuario->name}. El vehículo continúa activo."
                    .($observacion ? " Observación: {$observacion}" : ''),
                'fecha_movimiento' => now(),
            ]);
        });

        return back()->with('success', "Solicitud de anulación de {$solicitud->id_vehiculo} rechazada. El vehículo continúa activo.");
    }

    public function subirFacturaVenta(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $usuario = $request->user();
        abort_unless(
            $usuario !== null && $usuario->hasAnyRole(['Administrador', 'Administracion', 'Administración', 'Administrativo']),
            403,
            'Solo Administración o Administrador puede subir la Factura de Venta.',
        );

        $validated = $request->validate([
            'archivo_factura' => ['required', 'file', 'extensions:pdf,jpg,jpeg,png,webp', 'max:10240'],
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
            'datos_ocr_json' => ['nullable', 'string'],
        ], [
            'archivo_factura.required' => 'Debes seleccionar el archivo PDF o imagen de la Factura de Venta.',
        ]);

        $rutaFactura = $request->file('archivo_factura')->store("facturas_venta/{$vehiculo->id_vehiculo}", 'local');
        if (! is_string($rutaFactura)) {
            throw new RuntimeException('No se pudo almacenar la Factura de Venta en almacenamiento privado.');
        }

        $datosOcr = null;
        if (is_string($validated['datos_ocr_json'] ?? null) && trim($validated['datos_ocr_json']) !== '') {
            $decoded = json_decode($validated['datos_ocr_json'], true);
            if (is_array($decoded)) {
                $datosOcr = $decoded;
            }
        }

        try {
            DB::transaction(function () use ($vehiculo, $validated, $rutaFactura, $datosOcr, $usuario): void {
                $venta = Venta::query()
                    ->with('cliente:id_cliente,nombre,apellido')
                    ->where('id_vehiculo', $vehiculo->id_vehiculo)
                    ->latest('id_venta')
                    ->first();

                $asientoFacturaExistente = $venta !== null
                    ? AsientoContable::query()
                        ->where('referencia_tabla', 'ventas_facturas')
                        ->where('referencia_id', $venta->id_venta)
                        ->lockForUpdate()
                        ->first()
                    : null;

                $totalFallback = round(
                    (float) ($validated['total_factura']
                        ?? ($asientoFacturaExistente?->total_factura
                            ?? ($venta?->precio_venta ?: ($venta?->precio_acordado ?: ($vehiculo->precio_final ?: 0))))),
                    2,
                );

                app(ContabilidadService::class)->registrarDesdeModulo([
                    'tipo_movimiento' => 'ingreso',
                    'origen_modulo' => 'Ventas',
                    'referencia_tabla' => 'ventas_facturas',
                    'referencia_id' => $venta?->id_venta,
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'user_id' => $usuario->id,
                    'numero_factura' => $validated['numero_factura'] ?? null,
                    'clave_acceso_sri' => $validated['clave_acceso_sri'] ?? null,
                    'fecha_emision_factura' => $validated['fecha_emision_factura'] ?? now()->toDateString(),
                    'ruc_emisor' => $validated['ruc_emisor'] ?? null,
                    'razon_social_emisor' => $validated['razon_social_emisor'] ?? null,
                    'subtotal_0' => isset($validated['subtotal_0']) ? (float) $validated['subtotal_0'] : null,
                    'subtotal_iva' => isset($validated['subtotal_iva']) ? (float) $validated['subtotal_iva'] : null,
                    'porcentaje_iva' => isset($validated['porcentaje_iva']) ? (float) $validated['porcentaje_iva'] : null,
                    'valor_iva' => isset($validated['valor_iva']) ? (float) $validated['valor_iva'] : null,
                    'total_factura' => $totalFallback,
                    'numero_comprobante' => $asientoFacturaExistente?->numero_comprobante,
                    'fecha_hora_comprobante' => $asientoFacturaExistente?->fecha_hora_comprobante?->toDateTimeString(),
                    'nombre_pagador' => $asientoFacturaExistente?->nombre_pagador ?? $venta?->cliente?->nombre_completo,
                    'ruta_factura' => $rutaFactura,
                    'ruta_comprobante' => $asientoFacturaExistente?->ruta_comprobante,
                    'estado' => $asientoFacturaExistente?->estado ?? AsientoContable::ESTADO_PAGADO,
                    'datos_ocr_json' => $datosOcr ?? $asientoFacturaExistente?->datos_ocr_json,
                ]);

                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Factura de Venta Cargada']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => sprintf(
                        'Factura de venta %s cargada por %s y vinculada al Libro Central de Contabilidad.',
                        ! empty($validated['numero_factura']) ? "N° {$validated['numero_factura']}" : '(archivo privado)',
                        $usuario->name,
                    ),
                    'fecha_movimiento' => now(),
                ]);
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($rutaFactura);
            throw $e;
        }

        return back()->with('success', "Factura de venta de {$vehiculo->id_vehiculo} cargada y registrada en Contabilidad.");
    }
}

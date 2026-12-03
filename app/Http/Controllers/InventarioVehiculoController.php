<?php

namespace App\Http\Controllers;

use App\Models\CustodiaDocumentoVehiculo;
use App\Models\Estado_vehiculo as EstadoVehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\MultaVehiculo;
use App\Models\PagoVehiculo;
use App\Models\Tipo_movimiento;
use App\Models\TipoContrato;
use App\Models\Vehiculo;
use App\Models\Venta;
use App\Services\Inventario\CustodiaDocumentosService;
use App\Services\Inventario\InventarioConsultaService;
use App\Services\Inventario\MultasPagosVehiculoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InventarioVehiculoController extends Controller
{
    public function __construct(
        private readonly InventarioConsultaService $consultaService,
        private readonly MultasPagosVehiculoService $multasPagosService,
        private readonly CustodiaDocumentosService $custodiaDocumentosService,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Vehiculos/Inventario', [
            ...$this->consultaService->obtenerDatosDashboard($request->user()),
            'success' => session('success'),
        ]);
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
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*' => ['required', 'string', Rule::in(array_keys(CustodiaDocumentoVehiculo::ITEMS))],
            'usuario_recepcion_id' => ['nullable', 'integer', 'exists:users,id'],
            'patio_destino_id' => ['required', 'integer', 'exists:patios,id_patio'],
            'observacion' => ['nullable', 'string', 'max:500'],
            'es_autosolicitud' => ['nullable', 'boolean'],
        ]);

        $esAutosolicitud = (bool) ($validated['es_autosolicitud'] ?? false);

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
            throw \Illuminate\Validation\ValidationException::withMessages([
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
            throw \Illuminate\Validation\ValidationException::withMessages([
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
}

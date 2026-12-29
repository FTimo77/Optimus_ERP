<?php

use App\Http\Controllers\AdminCatalogosController;
use App\Http\Controllers\AlistamientoController;
use App\Http\Controllers\AlistamientoExternoController;
use App\Http\Controllers\AlistamientoInternoController;
use App\Http\Controllers\BodegaController;
use App\Http\Controllers\ComprasController;
use App\Http\Controllers\ComprobanteOcrController;
use App\Http\Controllers\ConductorController;
use App\Http\Controllers\ContabilidadController;
use App\Http\Controllers\CostosVehiculoController;
use App\Http\Controllers\EstadisticasController;
use App\Http\Controllers\InventarioVehiculoController;
use App\Http\Controllers\MisVentasController;
use App\Http\Controllers\NotificacionController;
use App\Http\Controllers\PagoProveedorController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProveedorController;
use App\Http\Controllers\UbicacionVehiculoController;
use App\Http\Controllers\UsuarioController;
use App\Http\Controllers\ValidacionDocumentosController;
use App\Http\Controllers\VehiculoIngresoController;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    if (auth()->check()) {
        return to_route('dashboard');
    }

    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

Route::get('/dashboard', function (Request $request) {
    $usuario = $request->user();

    if (
        $usuario !== null && (
            $usuario->hasAnyRole([
                'Administrador',
                'Administracion',
                'Administración',
                'Administrativo',
                'Contabilidad',
                'Jefe de Patio',
                'Vendedor',
            ])
            || $usuario->can('ver reportes financieros')
        )
    ) {
        return to_route('estadisticas.index');
    }

    if ($usuario !== null) {
        if ($usuario->hasRole('Conductor')) {
            return to_route('conductor.index');
        }
        if ($usuario->hasAnyRole(['Alistamiento', 'Jefe de Alistamiento'])) {
            return to_route('alistamiento.index');
        }
        if ($usuario->hasRole('Alistamiento Interno')) {
            return to_route('alistamiento-interno.index');
        }
        if ($usuario->hasRole('Alistamiento Externo')) {
            return to_route('alistamiento-externo.index');
        }
        if ($usuario->hasRole('Bodega') || $usuario->can('ver bodega')) {
            return to_route('bodega.index');
        }
        if ($usuario->hasRole('Compras')) {
            return to_route('compras.index');
        }
    }

    return Inertia::render('Dashboard');
})->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware(['auth'])->group(function () {
    // 1. MÓDULO DE INVENTARIO (Para consulta general)
    Route::get('/vehiculos/inventario', [InventarioVehiculoController::class, 'index'])
        ->name('vehiculos.index');
    Route::get('/vehiculos/inventario/exportar-excel', [InventarioVehiculoController::class, 'exportarExcel'])
        ->name('vehiculos.inventario.exportar-excel');
    Route::post('/vehiculos/{vehiculo}/multas/{multa}/pagar', [InventarioVehiculoController::class, 'pagarMulta'])
        ->name('vehiculos.multas.pagar');
    Route::get('/vehiculos/{vehiculo}/multas/{multa}/comprobante', [InventarioVehiculoController::class, 'comprobanteMulta'])
        ->name('vehiculos.multas.comprobante');
    Route::post('/vehiculos/{vehiculo}/custodia/solicitar', [InventarioVehiculoController::class, 'solicitarEntregaCustodia'])
        ->name('vehiculos.custodia.solicitar');
    Route::patch('/vehiculos/{vehiculo}/custodia/{custodia}/recibir', [InventarioVehiculoController::class, 'confirmarRecepcionCustodia'])
        ->name('vehiculos.custodia.recibir');
    Route::post('/vehiculos/{vehiculo}/herramientas/solicitar', [InventarioVehiculoController::class, 'solicitarEntregaHerramientas'])
        ->name('vehiculos.herramientas.solicitar');
    Route::patch('/vehiculos/{vehiculo}/herramientas/{custodiaHerramienta}/recibir', [InventarioVehiculoController::class, 'confirmarRecepcionHerramientas'])
        ->name('vehiculos.herramientas.recibir');
    Route::post('/vehiculos/{vehiculo}/transferencia-patio', [InventarioVehiculoController::class, 'transferirPatio'])
        ->name('vehiculos.transferencia.patio');
    Route::post('/vehiculos/{vehiculo}/pagos/abono', [InventarioVehiculoController::class, 'registrarAbonoPago'])
        ->name('vehiculos.pagos.abono');
    Route::get('/vehiculos/{vehiculo}/pagos/{pago}/comprobante', [InventarioVehiculoController::class, 'comprobantePago'])
        ->name('vehiculos.pagos.comprobante');
    Route::post('/vehiculos/{vehiculo}/contrato-legalizado', [InventarioVehiculoController::class, 'subirContrato'])
        ->name('vehiculos.contrato.store');
    Route::get('/vehiculos/{vehiculo}/contrato-legalizado', [InventarioVehiculoController::class, 'descargarContrato'])
        ->name('vehiculos.contrato.descargar');
    Route::get('/vehiculos/{vehiculo}/documentos/{tipo}', [InventarioVehiculoController::class, 'descargarDocumento'])
        ->name('vehiculos.documentos.descargar');
    Route::post('/vehiculos/{vehiculo}/documentos-nuevo', [InventarioVehiculoController::class, 'subirDocumentoVehiculoNuevo'])
        ->name('vehiculos.documentos.nuevo.store');
    Route::post('/vehiculos/{vehiculo}/matricula-nuevo', [InventarioVehiculoController::class, 'subirMatriculaNuevo'])
        ->name('vehiculos.matricula-nuevo.store');
    Route::patch('/vehiculos/{vehiculo}/precio-venta', [InventarioVehiculoController::class, 'actualizarPrecioVenta'])
        ->name('vehiculos.precio-venta.update');
    Route::patch('/vehiculos/{vehiculo}/llaves/recibir', [InventarioVehiculoController::class, 'confirmarRecepcionLlaves'])
        ->name('vehiculos.llaves.recibir');
    Route::post('/vehiculos/{vehiculo}/confirmar-duplicado-llave', [InventarioVehiculoController::class, 'confirmarDuplicadoLlave'])
        ->name('vehiculos.confirmar-duplicado-llave');
    Route::post('/vehiculos/{vehiculo}/recepcion-documentacion-venta', [InventarioVehiculoController::class, 'confirmarRecepcionDocumentacionVenta'])
        ->name('vehiculos.recepcion-documentacion-venta.store');
    Route::post('/vehiculos/{vehiculo}/matricula-pagada', [InventarioVehiculoController::class, 'marcarMatriculaPagada'])
        ->name('vehiculos.matricula.pagada');
    Route::post('/vehiculos/{vehiculo}/matricula-actualizada', [InventarioVehiculoController::class, 'subirMatriculaActualizada'])
        ->name('vehiculos.matricula-actualizada.store');
    Route::get('/vehiculos/{vehiculo}/matricula-actualizada', [InventarioVehiculoController::class, 'descargarMatriculaActualizada'])
        ->name('vehiculos.matricula-actualizada.descargar');
    Route::post('/vehiculos/{vehiculo}/consultar-propietario-postventa', [InventarioVehiculoController::class, 'consultarPropietarioPostventa'])
        ->name('vehiculos.consultar-propietario-postventa');
    Route::post('/vehiculos/{vehiculo}/confirmar-traspaso-propietario', [InventarioVehiculoController::class, 'confirmarTraspasoPropietario'])
        ->name('vehiculos.confirmar-traspaso-propietario');
    Route::patch('/vehiculos/{vehiculo}/tramites-admin/configurar', [InventarioVehiculoController::class, 'configurarTramitesAdmin'])
        ->name('vehiculos.tramites-admin.configurar');
    Route::post('/vehiculos/{vehiculo}/tramites-admin/saldar', [InventarioVehiculoController::class, 'saldarTramiteAdmin'])
        ->name('vehiculos.tramites-admin.saldar');
    Route::post('/vehiculos/{vehiculo}/orden-pago-matricula', [InventarioVehiculoController::class, 'generarOrdenPagoMatricula'])
        ->name('vehiculos.orden-pago-matricula.store');
    Route::get('/vehiculos/{vehiculo}/tramites-admin/{tipo}/comprobante', [InventarioVehiculoController::class, 'descargarComprobanteTramiteAdmin'])
        ->whereIn('tipo', ['matricula', 'transferencia'])
        ->name('vehiculos.tramites-admin.comprobante');
    Route::post('/vehiculos/{vehiculo}/confirmar-propietario-empresa', [InventarioVehiculoController::class, 'confirmarPropietarioEmpresa'])
        ->name('vehiculos.confirmar-propietario-empresa');
    Route::post('/vehiculos/{vehiculo}/solicitar-anulacion', [InventarioVehiculoController::class, 'solicitarAnulacion'])
        ->name('vehiculos.anulacion.solicitar');
    Route::post('/vehiculos/anulacion/{solicitud}/aprobar-contabilidad', [InventarioVehiculoController::class, 'aprobarAnulacionContabilidad'])
        ->middleware(['role:Contabilidad|Administrador'])
        ->name('vehiculos.anulacion.aprobar-contabilidad');
    Route::post('/vehiculos/anulacion/{solicitud}/aprobar-admin', [InventarioVehiculoController::class, 'aprobarAnulacionAdmin'])
        ->middleware(['role:Administrador'])
        ->name('vehiculos.anulacion.aprobar-admin');
    Route::post('/vehiculos/anulacion/{solicitud}/rechazar', [InventarioVehiculoController::class, 'rechazarAnulacion'])
        ->middleware(['role:Contabilidad|Administrador'])
        ->name('vehiculos.anulacion.rechazar');
    Route::post('/vehiculos/{vehiculo}/subir-factura-venta', [InventarioVehiculoController::class, 'subirFacturaVenta'])
        ->middleware(['role:Administrador|Administracion|Administración|Administrativo'])
        ->name('vehiculos.subir-factura-venta');

    // 2. MÓDULO DE INGRESO DE VEHÍCULOS (Exclusivo: Vendedor, Administración / Administrativo y Administrador)
    Route::middleware(['role_or_permission:Administrador|Administracion|Administración|Administrativo|Vendedor|ingresar vehiculo'])->group(function () {
        Route::get('/vehiculos/ingreso', [VehiculoIngresoController::class, 'create'])
            ->name('vehiculos.create');
        Route::post('/vehiculos/ingreso', [VehiculoIngresoController::class, 'store'])
            ->name('vehiculos.store');

        Route::get('/vehiculos/clientes/buscar', [VehiculoIngresoController::class, 'buscarClientePorCedula'])
            ->name('vehiculos.clientes.buscar');

        Route::post('/vehiculos/consultar-axis', [VehiculoIngresoController::class, 'consultarAxisCloud'])
            ->name('vehiculos.consultar.axis');

        Route::post('/vehiculos/catalogos/rapido', [VehiculoIngresoController::class, 'crearCatalogoRapido'])
            ->name('vehiculos.catalogos.rapido');

        Route::post('/vehiculos/escanear-matricula', [VehiculoIngresoController::class, 'escanearYCompararMatricula'])
            ->name('vehiculos.escanear.matricula');

        Route::post('/vehiculos/auditoria-autority', [VehiculoIngresoController::class, 'auditoriaAutority'])
            ->name('vehiculos.auditoria-autority');
    });

    // 2.1 MÓDULO DE DOCUMENTOS / VALIDACIÓN DOCUMENTAL (Administrador, Administración / Administrativo y acceso parcial de Vendedor)
    Route::middleware(['role:Administrador|Administracion|Administración|Administrativo|Vendedor'])->group(function () {
        Route::get('/validacion-documentos', [ValidacionDocumentosController::class, 'index'])
            ->name('validacion-documentos.index');
        Route::get('/validacion-documentos/{validacion}', [ValidacionDocumentosController::class, 'show'])
            ->name('validacion-documentos.show');
        Route::get('/validacion-documentos/{validacion}/documento', [ValidacionDocumentosController::class, 'documento'])
            ->name('validacion-documentos.documento');
        Route::get('/validacion-documentos/{validacion}/cuv', [ValidacionDocumentosController::class, 'cuv'])
            ->name('validacion-documentos.cuv');
        Route::get('/validacion-documentos/{validacion}/revision', [ValidacionDocumentosController::class, 'descargarRevision'])
            ->name('validacion-documentos.revision');
        Route::post('/validacion-documentos/{validacion}/revision', [ValidacionDocumentosController::class, 'guardarRevision'])
            ->name('validacion-documentos.revision.store');
        Route::patch('/validacion-documentos/{validacion}/llaves', [ValidacionDocumentosController::class, 'actualizarLlaves'])
            ->name('validacion-documentos.llaves.update');
        Route::patch('/validacion-documentos/{validacion}/control-firmas', [ValidacionDocumentosController::class, 'guardarControlFirmas'])
            ->name('validacion-documentos.control-firmas.update');
        Route::patch('/validacion-documentos/{validacion}/tramites-opcionales/configurar', [ValidacionDocumentosController::class, 'configurarTramitesOpcionales'])
            ->name('validacion-documentos.tramites-opcionales.configurar');
        Route::post('/validacion-documentos/{validacion}/tramites-opcionales/saldar', [ValidacionDocumentosController::class, 'saldarTramiteOpcional'])
            ->name('validacion-documentos.tramites-opcionales.saldar');
        Route::get('/validacion-documentos/{validacion}/tramites-opcionales/{tipo}/comprobante', [ValidacionDocumentosController::class, 'descargarComprobanteTramiteOpcional'])
            ->name('validacion-documentos.tramites-opcionales.comprobante');
        Route::patch('/validacion-documentos/{validacion}/placa', [ValidacionDocumentosController::class, 'corregirPlaca'])
            ->name('validacion-documentos.placa.update');
        Route::patch('/validacion-documentos/{validacion}/corregir-lectura-ia', [ValidacionDocumentosController::class, 'corregirLecturaMatricula'])
            ->name('validacion-documentos.corregir-lectura-ia');
        Route::post('/validacion-documentos/{validacion}/escanear-cuv', [ValidacionDocumentosController::class, 'escanearYCompararCuv'])
            ->name('validacion-documentos.escanear.cuv');
        Route::post('/validacion-documentos/{validacion}/escanear-matricula', [ValidacionDocumentosController::class, 'escanearMatricula'])
            ->name('validacion-documentos.escanear.matricula');
        Route::post('/validacion-documentos/{validacion}/reenviar', [ValidacionDocumentosController::class, 'reenviar'])
            ->name('validacion-documentos.reenviar');
        Route::post('/validacion-documentos/{validacion}/listo-para-retirar', [ValidacionDocumentosController::class, 'marcarListoParaRetirar'])
            ->name('validacion-documentos.listo-para-retirar');
        Route::patch('/validacion-documentos/{validacion}', [ValidacionDocumentosController::class, 'decidir'])
            ->name('validacion-documentos.decidir');
        Route::get('/validacion-documentos/{validacion}/comprobante', [ValidacionDocumentosController::class, 'comprobante'])
            ->name('validacion-documentos.comprobante');
        Route::post('/validacion-documentos/{validacion}/comprobante', [ValidacionDocumentosController::class, 'subirComprobante'])
            ->name('validacion-documentos.comprobante.store');
        Route::post('/validacion-documentos/{validacion}/factura', [ValidacionDocumentosController::class, 'subirFacturaEmpresa'])
            ->name('validacion-documentos.factura.store');
        Route::get('/validacion-documentos/{validacion}/factura', [ValidacionDocumentosController::class, 'descargarFacturaEmpresa'])
            ->name('validacion-documentos.factura.ver');
        Route::post('/validacion-documentos/{validacion}/forma-pago', [ValidacionDocumentosController::class, 'registrarFormaPago'])
            ->name('validacion-documentos.pago.store');
        Route::post('/validacion-documentos/{validacion}/checklist-recepcion', [ValidacionDocumentosController::class, 'guardarChecklistRecepcion'])
            ->middleware(['role:Vendedor|Administrador'])
            ->name('validacion-documentos.checklist-recepcion.store');
        Route::post('/validacion-documentos/{validacion}/enviar-docs-fisicos-admin', [ValidacionDocumentosController::class, 'enviarDocsFisicosAdmin'])
            ->name('validacion-documentos.enviar-docs-fisicos-admin');
        Route::get('/validacion-documentos/{validacion}/pagos/{pago}/comprobante', [ValidacionDocumentosController::class, 'descargarComprobantePago'])
            ->name('validacion-documentos.pago.comprobante');
        Route::post('/validacion-documentos/{validacion}/pagos/abono', [ValidacionDocumentosController::class, 'registrarAbonoCuota'])
            ->name('validacion-documentos.pago.abono');
        Route::patch('/validacion-documentos/{validacion}/decidir-credito', [ValidacionDocumentosController::class, 'decidirCredito'])
            ->middleware('role:Administrador|Administracion|Administración|Administrativo')
            ->name('validacion-documentos.credito.decidir');
        Route::post('/validacion-documentos/{validacion}/escanear-cedula', [ValidacionDocumentosController::class, 'escanearCedula'])
            ->name('validacion-documentos.escanear.cedula');
        Route::post('/validacion-documentos/{validacion}/generar-constancia', [ValidacionDocumentosController::class, 'generarConstancia'])
            ->name('validacion-documentos.generar.constancia');
        Route::get('/validacion-documentos/{validacion}/contrato', [ValidacionDocumentosController::class, 'descargarContrato'])
            ->name('validacion-documentos.contrato');
        Route::get('/validacion-documentos/{validacion}/cedula', [ValidacionDocumentosController::class, 'descargarCedula'])
            ->name('validacion-documentos.cedula');
    });

    // 3. GESTIÓN DE PROVEEDORES (Compras / Administración / Administrador)
    Route::get('/proveedores', [ProveedorController::class, 'index'])
        ->name('proveedores.index');
    Route::post('/proveedores', [ProveedorController::class, 'store'])
        ->name('proveedores.store');
    Route::put('/proveedores/{proveedor}', [ProveedorController::class, 'update'])
        ->name('proveedores.update');
    Route::delete('/proveedores/{proveedor}', [ProveedorController::class, 'destroy'])
        ->name('proveedores.destroy');
    Route::get('/proveedores/{proveedor}/documentos/{tipo}', [ProveedorController::class, 'descargarDocumento'])
        ->name('proveedores.documentos.descargar');

    // 4. GESTIÓN DE USUARIOS Y ROLES (Solo Administrador)
    Route::get('/usuarios', [UsuarioController::class, 'index'])
        ->name('usuarios.index');
    Route::post('/usuarios', [UsuarioController::class, 'store'])
        ->middleware(['role:Administrador'])
        ->name('usuarios.store');
    Route::patch('/usuarios/{user}/rol', [UsuarioController::class, 'actualizarRol'])
        ->name('usuarios.rol.update');

    // 4.1 CONFIGURACIÓN DE CATÁLOGOS MAESTROS (Administrador / Administración)
    Route::middleware(['role:Administrador|Administracion|Administración|Administrativo'])->prefix('admin/catalogos')->name('admin.catalogos.')->group(function () {
        Route::get('/', [AdminCatalogosController::class, 'index'])->name('index');
        Route::post('/{catalogo}', [AdminCatalogosController::class, 'store'])->name('store');
        Route::put('/{catalogo}/{id}', [AdminCatalogosController::class, 'update'])->name('update');
        Route::patch('/{catalogo}/{id}/toggle-activo', [AdminCatalogosController::class, 'toggleActivo'])->name('toggle-activo');
    });

    // 4.2 ANÁLISIS Y ESTADÍSTICAS COMERCIALES Y FINANCIERAS
    Route::get('/estadisticas', [EstadisticasController::class, 'index'])
        ->name('estadisticas.index');

    // 3.4 MÓDULO DE CONDUCTOR (Retiro, Recepción Física, Fotos y Entrega a Alistamiento)
    Route::middleware(['role:Conductor|Administrador'])->group(function () {
        Route::get('/conductor', [ConductorController::class, 'index'])
            ->name('conductor.index');
        Route::post('/conductor/{alistamiento}/planificar', [ConductorController::class, 'planificar'])
            ->name('conductor.planificar');
        Route::post('/conductor/{alistamiento}/recibir-y-entregar', [ConductorController::class, 'recibirYEntregar'])
            ->name('conductor.recibir-y-entregar');
    });

    // 3.5 MÓDULO DE ALISTAMIENTO (Preparación Técnica y Envío a Inventario)
    Route::middleware(['role:Alistamiento|Jefe de Alistamiento|Administrador'])->group(function () {
        Route::get('/alistamiento', [AlistamientoController::class, 'index'])
            ->name('alistamiento.index');
        Route::post('/alistamiento/ordenes/{alistamiento}/retiro', [AlistamientoController::class, 'planificarRetiro'])
            ->name('alistamiento.retiro.planificar');
        Route::post('/alistamiento/ordenes/{alistamiento}/asignar-conductor', [AlistamientoController::class, 'asignarConductor'])
            ->name('alistamiento.asignar-conductor');
        Route::post('/alistamiento/ordenes/{alistamiento}/recepcion', [AlistamientoController::class, 'registrarRecepcion'])
            ->name('alistamiento.recepcion.store');
        Route::post('/alistamiento/{vehiculo}/guardar', [AlistamientoController::class, 'guardar'])
            ->name('alistamiento.guardar');
        Route::post('/alistamiento/{vehiculo}/etapa1', [AlistamientoController::class, 'guardarEtapa1'])
            ->name('alistamiento.etapa1.guardar');
        Route::post('/alistamiento/{vehiculo}/etapa2/guardar', [AlistamientoController::class, 'guardarEtapa2'])
            ->name('alistamiento.etapa2.guardar');
        Route::post('/alistamiento/{vehiculo}/etapa2/configurar', [AlistamientoController::class, 'configurarEtapa2Servicio'])
            ->name('alistamiento.etapa2.configurar');
        Route::post('/alistamiento/{vehiculo}/etapa2/saldar', [AlistamientoController::class, 'saldarEtapa2Servicio'])
            ->name('alistamiento.etapa2.saldar');
        Route::post('/alistamiento/{vehiculo}/etapa3/configurar', [AlistamientoController::class, 'configurarEtapa3Servicio'])
            ->name('alistamiento.etapa3.configurar');
        Route::post('/alistamiento/{vehiculo}/etapa3/solicitar-servicio', [AlistamientoController::class, 'solicitarServicioEtapa3'])
            ->name('alistamiento.etapa3.solicitar-servicio');
        Route::post('/alistamiento/{vehiculo}/etapa3/saldar', [AlistamientoController::class, 'saldarEtapa3Servicio'])
            ->name('alistamiento.etapa3.saldar');
        Route::post('/alistamiento/{vehiculo}/etapa3/combustible', [AlistamientoController::class, 'guardarCombustibleEtapa3'])
            ->name('alistamiento.etapa3.combustible');
        Route::post('/alistamiento/catalogo-repuestos', [AlistamientoController::class, 'crearItemCatalogo'])
            ->name('alistamiento.catalogo-repuestos.store');
        Route::post('/alistamiento/ordenes-compra', [AlistamientoController::class, 'crearOrdenCompra'])
            ->name('alistamiento.ordenes-compra.store');
        Route::post('/alistamiento/servicios/{solicitud}/iniciar-proceso', [AlistamientoController::class, 'iniciarProcesoServicio'])
            ->name('alistamiento.servicios.iniciar-proceso');
        Route::post('/alistamiento/servicios/{solicitud}/finalizar-proceso', [AlistamientoController::class, 'finalizarProcesoServicio'])
            ->name('alistamiento.servicios.finalizar-proceso');
        Route::post('/alistamiento/servicios/{solicitud}/checklist-electrico', [AlistamientoController::class, 'guardarChecklistElectricoServicio'])
            ->name('alistamiento.servicios.checklist-electrico');
        Route::post('/alistamiento/servicios/{solicitud}/completar', [AlistamientoController::class, 'completarServicio'])
            ->name('alistamiento.servicios.completar');
        Route::post('/alistamiento/{vehiculo}/finalizar', [AlistamientoController::class, 'finalizar'])
            ->name('alistamiento.finalizar');
    });

    Route::get('/alistamiento/servicios/{solicitud}/archivo/{tipo}', [AlistamientoController::class, 'verArchivoServicio'])
        ->middleware(['role:Alistamiento|Jefe de Alistamiento|Administrador|Administracion|Contabilidad'])
        ->whereIn('tipo', ['factura', 'comprobante'])
        ->name('alistamiento.servicios.archivo.ver');

    Route::get('/alistamiento/etapa2/servicios/{servicio}/archivo/{tipo}', [AlistamientoController::class, 'verArchivoEtapa2'])
        ->middleware(['role:Alistamiento|Jefe de Alistamiento|Administrador|Administracion|Contabilidad'])
        ->whereIn('tipo', ['factura', 'comprobante'])
        ->name('alistamiento.etapa2.archivo.ver');

    Route::get('/alistamiento/etapa3/servicios/{servicio}/archivo/{tipo}', [AlistamientoController::class, 'verArchivoEtapa3'])
        ->middleware(['role:Alistamiento|Jefe de Alistamiento|Administrador|Administracion|Contabilidad'])
        ->whereIn('tipo', ['factura', 'comprobante'])
        ->name('alistamiento.etapa3.archivo.ver');

    Route::get('/alistamiento/ordenes/{alistamiento}/fotos/{indice}', [AlistamientoController::class, 'verFotoRecepcion'])
        ->middleware(['role:Conductor|Alistamiento|Jefe de Alistamiento|Compras|Administrador'])
        ->name('alistamiento.fotos.ver');

    // 3.5.1 MÓDULO INTERNO: ALISTAMIENTO INTERNO (Orden de Trabajo por áreas/niveles y carga diaria 480 min)
    Route::middleware(['role:Alistamiento Interno|Administrador'])->group(function () {
        Route::get('/alistamiento-interno', [AlistamientoInternoController::class, 'index'])
            ->name('alistamiento-interno.index');
        Route::post('/alistamiento-interno/vehiculos/{vehiculo}/planificar', [AlistamientoInternoController::class, 'planificar'])
            ->name('alistamiento-interno.planificar');
        Route::post('/alistamiento-interno/vehiculos/{vehiculo}/iniciar', [AlistamientoInternoController::class, 'iniciar'])
            ->name('alistamiento-interno.iniciar');
        Route::post('/alistamiento-interno/vehiculos/{vehiculo}/liberar', [AlistamientoInternoController::class, 'liberar'])
            ->name('alistamiento-interno.liberar');
        Route::post('/alistamiento-interno/vehiculos/{vehiculo}/completar', [AlistamientoInternoController::class, 'completar'])
            ->name('alistamiento-interno.completar');
        Route::patch('/alistamiento-interno/actividades/{actividad}', [AlistamientoInternoController::class, 'actualizarActividad'])
            ->name('alistamiento-interno.actividades.update');
    });

    // 3.5.2 MÓDULO INTERNO: ALISTAMIENTO EXTERNO (Lijado opcional, pulido/lavado/encerado, hallazgo de pintura y carga 480 min)
    Route::middleware(['role:Alistamiento Externo|Administrador'])->group(function () {
        Route::get('/alistamiento-externo', [AlistamientoExternoController::class, 'index'])
            ->name('alistamiento-externo.index');
        Route::post('/alistamiento-externo/vehiculos/{vehiculo}/planificar', [AlistamientoExternoController::class, 'planificar'])
            ->name('alistamiento-externo.planificar');
        Route::post('/alistamiento-externo/vehiculos/{vehiculo}/iniciar', [AlistamientoExternoController::class, 'iniciar'])
            ->name('alistamiento-externo.iniciar');
        Route::post('/alistamiento-externo/vehiculos/{vehiculo}/liberar', [AlistamientoExternoController::class, 'liberar'])
            ->name('alistamiento-externo.liberar');
        Route::post('/alistamiento-externo/vehiculos/{vehiculo}/completar', [AlistamientoExternoController::class, 'completar'])
            ->name('alistamiento-externo.completar');
        Route::post('/alistamiento-externo/vehiculos/{vehiculo}/pintura', [AlistamientoExternoController::class, 'guardarPintura'])
            ->name('alistamiento-externo.pintura');
        Route::patch('/alistamiento-externo/actividades/{actividad}', [AlistamientoExternoController::class, 'actualizarActividad'])
            ->name('alistamiento-externo.actividades.update');
    });

    // 3.5.3 MÓDULO DE GESTIÓN DE UBICACIÓN FÍSICA Y MOVIMIENTOS DE VEHÍCULOS
    Route::prefix('ubicaciones')->name('ubicaciones.')->group(function () {
        Route::get('/', [UbicacionVehiculoController::class, 'index'])
            ->name('index');
        Route::post('/movimientos', [UbicacionVehiculoController::class, 'store'])
            ->name('movimientos.store');
        Route::post('/movimientos/{movimiento}/autorizar', [UbicacionVehiculoController::class, 'autorizar'])
            ->name('movimientos.autorizar');
        Route::post('/movimientos/{movimiento}/rechazar', [UbicacionVehiculoController::class, 'rechazar'])
            ->name('movimientos.rechazar');
        Route::post('/movimientos/{movimiento}/completar', [UbicacionVehiculoController::class, 'completar'])
            ->name('movimientos.completar');
    });

    // 3.6 MÓDULO DE COMPRAS (Alertas de Faltantes y Repuestos desde Alistamiento)
    Route::middleware(['role:Compras|Administrador'])->group(function () {
        Route::get('/compras', [ComprasController::class, 'index'])
            ->name('compras.index');
        Route::patch('/compras/{solicitud}/estado', [ComprasController::class, 'actualizarEstado'])
            ->name('compras.estado.update');
        Route::post('/compras/{solicitud}/saldar', [ComprasController::class, 'saldar'])
            ->name('compras.saldar');
        Route::post('/compras/{solicitud}/subir-docs-credito', [ComprasController::class, 'subirDocsCredito'])
            ->name('compras.subir-docs-credito');
        Route::post('/compras/{solicitud}/asignar-desde-bodega', [ComprasController::class, 'asignarDesdeBodega'])
            ->name('compras.asignar-desde-bodega');
        Route::get('/compras/{solicitud}/archivo/{tipo}', [ComprasController::class, 'descargarArchivo'])
            ->whereIn('tipo', ['factura', 'comprobante'])
            ->name('compras.archivo.ver');
    });

    // 3.7 MÓDULO DE BODEGA (Herramientas y Accesorios Vehiculares por Placa + Kardex)
    Route::middleware(['role:Bodega|Administrador'])->group(function () {
        Route::get('/bodega', [BodegaController::class, 'index'])
            ->name('bodega.index');
        Route::post('/bodega/solicitudes/{solicitud}/recibir', [BodegaController::class, 'recibirSolicitud'])
            ->name('bodega.solicitudes.recibir');
        Route::post('/bodega/recepciones-compra/{solicitud}/confirmar', [BodegaController::class, 'confirmarRecepcionCompra'])
            ->name('bodega.recepciones-compra.confirmar');
        Route::post('/bodega/elementos', [BodegaController::class, 'storeElemento'])
            ->name('bodega.elementos.store');
        Route::post('/bodega/elementos/{elemento}/despachar', [BodegaController::class, 'despacharElemento'])
            ->name('bodega.elementos.despachar');
    });

    // 3.8 CENTRO DE NOTIFICACIONES (Todos los usuarios autenticados)
    Route::get('/notificaciones', [NotificacionController::class, 'index'])
        ->name('notificaciones.index');
    Route::post('/notificaciones/leer-todas', [NotificacionController::class, 'marcarTodasLeidas'])
        ->name('notificaciones.leer-todas');
    Route::post('/notificaciones/{id}/leer', [NotificacionController::class, 'marcarLeida'])
        ->name('notificaciones.leer');
    Route::patch('/notificaciones/preferencia-correo', [NotificacionController::class, 'actualizarPreferenciaCorreo'])
        ->name('notificaciones.preferencia-correo');

    // 3.9 OCR UNIVERSAL DE COMPROBANTES DE PAGO Y FACTURAS ELECTRÓNICAS (Reutilizable por cualquier módulo)
    Route::post('/ocr/comprobante', [ComprobanteOcrController::class, 'analizar'])
        ->name('ocr.comprobante');
    Route::post('/api/facturas/analizar-ocr', [ContabilidadController::class, 'analizarFacturaOcr'])
        ->name('facturas.analizar-ocr');

    // 3.9B MÓDULO CONTABLE CENTRALIZADO (Libro Central + Config. IVA y Retenciones)
    Route::middleware(['role:Administrador|Administracion|Administración|Administrativo|Contabilidad'])->prefix('contabilidad')->name('contabilidad.')->group(function () {
        Route::get('/', [ContabilidadController::class, 'index'])->name('index');
        Route::post('/asientos', [ContabilidadController::class, 'store'])->name('store');
        Route::get('/asientos/{asiento}/archivo/{tipo}', [ContabilidadController::class, 'verArchivo'])
            ->whereIn('tipo', ['factura', 'comprobante'])
            ->name('archivo.ver');
        Route::get('/configuracion', [ContabilidadController::class, 'configuracion'])->name('configuracion');
        Route::patch('/configuracion/iva', [ContabilidadController::class, 'actualizarIva'])->name('configuracion.iva.update');
        Route::post('/configuracion/retenciones', [ContabilidadController::class, 'storeRetencion'])->name('configuracion.retenciones.store');
        Route::patch('/configuracion/retenciones/{retencion}', [ContabilidadController::class, 'updateRetencion'])->name('configuracion.retenciones.update');
        Route::patch('/configuracion/retenciones/{retencion}/toggle', [ContabilidadController::class, 'toggleRetencion'])->name('configuracion.retenciones.toggle');
    });

    // 3.10 MÓDULO DE COSTOS POR VEHÍCULO (Administración / Contabilidad / Administrador)
    Route::middleware(['role:Administrador|Administracion|Administración|Administrativo|Contabilidad'])->group(function () {
        Route::redirect('/costos', '/costos-vehiculos')->name('costos.index');
    });
    Route::middleware(['role:Administrador|Administracion|Administración|Administrativo|Contabilidad'])->prefix('costos-vehiculos')->name('costos-vehiculos.')->group(function () {
        Route::get('/', [CostosVehiculoController::class, 'index'])->name('index');
        Route::get('/{vehiculo}', [CostosVehiculoController::class, 'show'])->name('show');
        Route::post('/{vehiculo}', [CostosVehiculoController::class, 'store'])->name('store');
        Route::put('/{vehiculo}/{costo}', [CostosVehiculoController::class, 'update'])->name('update');
        Route::delete('/{vehiculo}/{costo}', [CostosVehiculoController::class, 'destroy'])->name('destroy');
        Route::get('/{vehiculo}/{costo}/archivo/{tipo}', [CostosVehiculoController::class, 'verArchivo'])
            ->whereIn('tipo', ['comprobante', 'factura'])
            ->name('archivo.ver');
    });

    // 3.11 MÓDULO DE PAGO A PROVEEDORES (Órdenes de pago, notarías, lotes empresa y comprobantes privados)
    Route::middleware(['role:Administrador|Administracion|Administración|Administrativo|Contabilidad'])->prefix('pagos-proveedores')->name('pagos-proveedores.')->group(function () {
        Route::get('/', [PagoProveedorController::class, 'index'])->name('index');
        Route::post('/notarias/pagar-lote', [PagoProveedorController::class, 'pagarLoteNotaria'])->name('notarias.pagar-lote');
        Route::post('/notarias/anticipos', [PagoProveedorController::class, 'registrarAnticipoNotaria'])->name('notarias.anticipos.store');
        Route::get('/notarias/anticipos/{anticipo}/comprobante', [PagoProveedorController::class, 'descargarComprobanteAnticipo'])->name('notarias.anticipos.comprobante');
        Route::patch('/{orden}/monto', [PagoProveedorController::class, 'updateMonto'])->name('monto.update');
        Route::post('/{orden}/marcar-pagado', [PagoProveedorController::class, 'marcarPagado'])->name('marcar-pagado');
        Route::post('/{orden}/anular', [PagoProveedorController::class, 'anular'])->name('anular');
        Route::get('/{orden}/comprobante', [PagoProveedorController::class, 'descargarComprobante'])->name('comprobante.ver');

        Route::get('/lotes/{lote}', [PagoProveedorController::class, 'showLote'])->name('lotes.show');
        Route::post('/lotes/{lote}/pagos', [PagoProveedorController::class, 'registrarPagoLote'])->name('lotes.pagos.store');
        Route::post('/lotes/{lote}/cuotas/{pago}/saldar', [PagoProveedorController::class, 'saldarCuotaLote'])->name('lotes.cuotas.saldar');
        Route::get('/lotes/{lote}/cuotas/{pago}/comprobante', [PagoProveedorController::class, 'descargarComprobanteLote'])->name('lotes.cuotas.comprobante');
    });

    // 4. MÓDULO DE MIS VENTAS Y RESERVAS (Vendedor / Jefe de Patio / Administrador — bloqueado para Administración)
    Route::middleware(['role_or_permission:Vendedor|Jefe de Patio|Administrador|vender vehiculo|reservar vehiculo'])->group(function () {
        Route::get('/mis-ventas', [MisVentasController::class, 'index'])
            ->name('mis-ventas.index');
        Route::post('/mis-ventas/iniciar/{vehiculo}', [MisVentasController::class, 'iniciar'])
            ->name('mis-ventas.iniciar');
        Route::get('/mis-ventas/{venta}', [MisVentasController::class, 'show'])
            ->name('mis-ventas.show');
        Route::get('/mis-ventas/{venta}/contrato-compra', [MisVentasController::class, 'descargarContratoCompra'])
            ->name('mis-ventas.contrato-compra');
        Route::post('/mis-ventas/{venta}/entrega-documentacion-fisica', [MisVentasController::class, 'registrarEntregaDocumentacionFisica'])
            ->name('mis-ventas.entrega-documentacion-fisica');
        Route::patch('/mis-ventas/{venta}/fuente-venta', [MisVentasController::class, 'actualizarFuenteVenta'])
            ->name('mis-ventas.fuente-venta.update');
        Route::patch('/mis-ventas/{venta}/operacion', [MisVentasController::class, 'actualizarOperacion'])
            ->name('mis-ventas.operacion.update');
        Route::post('/mis-ventas/{venta}/solicitar-descuento', [MisVentasController::class, 'solicitarAprobacionDescuento'])
            ->name('mis-ventas.descuento.solicitar');
        Route::patch('/mis-ventas/{venta}/decidir-descuento', [MisVentasController::class, 'decidirDescuento'])
            ->name('mis-ventas.descuento.decidir');
        Route::patch('/mis-ventas/{venta}/decidir-credito', [MisVentasController::class, 'decidirCredito'])
            ->name('mis-ventas.credito.decidir');
        Route::post('/mis-ventas/{venta}/credito/pagos', [MisVentasController::class, 'registrarPagoCredito'])
            ->name('mis-ventas.credito.pagos.store');
        Route::get('/mis-ventas/{venta}/credito/pagare', [MisVentasController::class, 'descargarPagareCredito'])
            ->name('mis-ventas.credito.pagare');
        Route::get('/mis-ventas/{venta}/credito/pagos/{pagoCredito}/comprobante', [MisVentasController::class, 'descargarComprobantePagoCredito'])
            ->name('mis-ventas.credito.pagos.comprobante');
        Route::post('/mis-ventas/{venta}/forma-pago', [MisVentasController::class, 'registrarFormaPago'])
            ->name('mis-ventas.pago.store');
        Route::post('/mis-ventas/{venta}/pagos/abono', [MisVentasController::class, 'registrarAbonoCuota'])
            ->name('mis-ventas.pago.abono');
        Route::get('/mis-ventas/{venta}/pagos/{pago}/comprobante', [MisVentasController::class, 'descargarComprobantePago'])
            ->name('mis-ventas.pago.comprobante');
        Route::post('/mis-ventas/{venta}/escanear-cedula', [MisVentasController::class, 'escanearCedula'])
            ->name('mis-ventas.escanear.cedula');
        Route::patch('/mis-ventas/{venta}/comprador', [MisVentasController::class, 'actualizarDatosComprador'])
            ->name('mis-ventas.comprador.update');
        Route::post('/mis-ventas/{venta}/generar-constancia', [MisVentasController::class, 'generarConstancia'])
            ->name('mis-ventas.generar.constancia');
        Route::get('/mis-ventas/{venta}/constancia', [MisVentasController::class, 'descargarConstancia'])
            ->name('mis-ventas.constancia');
        Route::post('/mis-ventas/{venta}/generar-acta-entrega', [MisVentasController::class, 'generarActaEntrega'])
            ->name('mis-ventas.generar.acta-entrega');
        Route::get('/mis-ventas/{venta}/acta-entrega', [MisVentasController::class, 'descargarActaEntrega'])
            ->name('mis-ventas.acta-entrega');
        Route::get('/mis-ventas/{venta}/cedula', [MisVentasController::class, 'descargarCedula'])
            ->name('mis-ventas.cedula');
    });
});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';

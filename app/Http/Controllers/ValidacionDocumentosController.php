<?php

namespace App\Http\Controllers;

use App\Models\AlistamientoVehiculo;
use App\Models\AsientoContable;
use App\Models\Cliente;
use App\Models\ConfiguracionRetencion;
use App\Models\Credito;
use App\Models\CuotaCredito;
use App\Models\CustodiaDocumentoVehiculo;
use App\Models\Documentos_vehiculo;
use App\Models\Estado_vehiculo as EstadoVehiculo;
use App\Models\Imagen_vehiculo as ImagenVehiculo;
use App\Models\LoteProveedor;
use App\Models\Movimientos_vehiculo;
use App\Models\NotariaTarifa;
use App\Models\OrdenPagoProveedor;
use App\Models\PagoVehiculo;
use App\Models\Patio;
use App\Models\Proveedor;
use App\Models\Servicio;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\TasaInteres;
use App\Models\Tipo_movimiento;
use App\Models\TipoCliente;
use App\Models\TipoContrato;
use App\Models\TipoVehiculo;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use App\Services\ContabilidadService;
use App\Services\Costos\CostoVehiculoService;
use App\Services\Inventario\CustodiaDocumentosService;
use App\Services\NotificacionService;
use App\Services\VehiculoIngreso\AuditoriaBridgeClient;
use App\Services\VehiculoIngreso\AuditoriaVehicularService;
use App\Services\VehiculoIngreso\AxisCloudService;
use App\Services\VehiculoIngreso\GeminiMatriculaOcrService;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpWord\TemplateProcessor;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use ZipArchive;

class ValidacionDocumentosController extends Controller
{
    /** @var list<string> */
    private const ROLES_ADMINISTRATIVOS = [
        'Administrador',
        'Administracion',
        'Administración',
        'Administrativo',
    ];

    public function index(Request $request): Response
    {
        $tabActiva = $request->query('tab') === 'historial' ? 'historial' : 'activas';
        $marcasPorId = DB::table('marca_vehiculos')->pluck('nombre', 'id_marca');
        $ocultarEmpresa = $this->debeOcultarEmpresaParaUsuario($request->user());

        $filtroCategoriaVendedor = static function ($query) use ($ocultarEmpresa): void {
            if (! $ocultarEmpresa) {
                return;
            }
            $query->where(static function ($q): void {
                $q->whereNull('categoria_ingreso')
                    ->orWhereRaw('LOWER(TRIM(categoria_ingreso)) != ?', ['empresa']);
            });
        };

        $todos = ValidacionDocumento::query()
            ->where('estado_revision', '!=', 'borrador')
            ->tap($filtroCategoriaVendedor)
            ->with([
                'subidor:id,name',
                'revisor:id,name',
                'tipoContrato:id_tipo_contrato,nombre,requiere_documento',
                'credito:id_credito,validacion_documento_id',
                'pagos:id_pago,validacion_documento_id,monto',
                'alistamiento:id_alistamiento,validacion_documento_id,estado,fecha_inicio',
            ])
            ->get();

        [$historialColeccion, $activasColeccion] = $todos->partition(
            static fn (ValidacionDocumento $v): bool => $v->esta_completo_para_historial,
        );

        $totalActivas = $activasColeccion->count();
        $totalHistorial = $historialColeccion->count();

        $coleccionSeleccionada = $tabActiva === 'historial'
            ? $historialColeccion->sortByDesc(static fn (ValidacionDocumento $v): int => ($v->revisado_en ?? $v->updated_at ?? $v->created_at)?->getTimestamp() ?? 0)->values()
            : $activasColeccion->sortByDesc(static fn (ValidacionDocumento $v): int => $v->created_at?->getTimestamp() ?? 0)->values();

        $porPagina = 15;
        $paginaActual = max(1, (int) $request->query('page', 1));
        $slice = $coleccionSeleccionada->forPage($paginaActual, $porPagina)->values();

        $itemsMapeados = $slice->map(function (ValidacionDocumento $validacion) use ($marcasPorId): array {
            $datosIngreso = is_array($validacion->datos_ingreso) ? $validacion->datos_ingreso : [];
            $datosDocumento = is_array($validacion->datos_documento) ? $validacion->datos_documento : [];
            $datosOficiales = is_array($validacion->datos_oficiales) ? $validacion->datos_oficiales : [];
            $resumenAuditoria = is_array($validacion->resumen_auditoria) ? $validacion->resumen_auditoria : [];

            $marcaIngreso = isset($datosIngreso['id_marca'])
                ? ($marcasPorId[$datosIngreso['id_marca']] ?? null)
                : null;
            $modeloIngreso = isset($datosIngreso['modelo']) && trim((string) $datosIngreso['modelo']) !== ''
                ? trim((string) $datosIngreso['modelo'])
                : null;
            $anio = $datosDocumento['anio']
                ?? $datosIngreso['anio']
                ?? $datosOficiales['anio']
                ?? null;
            $propietario = $datosDocumento['propietario']
                ?? $datosOficiales['propietario']
                ?? $datosIngreso['vendedor_nombre']
                ?? null;
            $cedulaPropietario = $datosDocumento['cedula_propietario']
                ?? $datosIngreso['vendedor_cedula']
                ?? null;
            $puntosPendientes = $validacion->puntos_pendientes;

            return [
                'id' => $validacion->id,
                'placa' => $validacion->placa,
                'lugar_matricula' => $validacion->lugar_matricula ?: ($validacion->datos_documento['lugar_matricula'] ?? null),
                'lugar_matricula_cuv' => $validacion->lugar_matricula_cuv,
                'lugar_emision_cuv' => $validacion->lugar_emision_cuv,
                'categoria_ingreso' => $validacion->categoria_ingreso ?? 'particular',
                'marca' => $datosDocumento['marca'] ?? $marcaIngreso ?? 'No detectada',
                'modelo' => $datosDocumento['modelo'] ?? $modeloIngreso ?? 'No detectado',
                'anio' => $anio !== null && $anio !== '' ? (string) $anio : null,
                'propietario' => is_string($propietario) && trim($propietario) !== '' ? trim($propietario) : null,
                'cedula_propietario' => is_string($cedulaPropietario) && trim($cedulaPropietario) !== '' ? trim($cedulaPropietario) : null,
                'estado_revision' => $validacion->estado_revision,
                'tiene_contrato' => $validacion->ruta_contrato_generado !== null,
                'puntos_pendientes' => $puntosPendientes,
                'esta_completo_para_historial' => $validacion->esta_completo_para_historial,
                'alertas_criticas' => $validacion->alertas_criticas,
                'total_deudas' => round((float) ($resumenAuditoria['total_deudas'] ?? 0), 2),
                'subido_por' => $validacion->subidor?->name ?? 'Usuario eliminado',
                'revisado_por' => $validacion->revisor?->name,
                'revisado_en' => $validacion->revisado_en?->toIso8601String(),
                'created_at' => $validacion->created_at?->toIso8601String(),
            ];
        });

        $validaciones = (new LengthAwarePaginator(
            $itemsMapeados,
            $coleccionSeleccionada->count(),
            $porPagina,
            $paginaActual,
            ['path' => $request->url()],
        ))->withQueryString();

        return Inertia::render('ValidacionDocumentos/Index', [
            'validaciones' => $validaciones,
            'pendientes' => ValidacionDocumento::query()
                ->where('estado_revision', 'pendiente')
                ->tap($filtroCategoriaVendedor)
                ->count(),
            'tabActiva' => $tabActiva,
            'totalActivas' => $totalActivas,
            'totalHistorial' => $totalHistorial,
        ]);
    }

    public function show(Request $request, ValidacionDocumento $validacion): Response
    {
        abort_unless($validacion->estado_revision !== 'borrador', 404);

        if (
            $this->debeOcultarEmpresaParaUsuario($request->user())
            && strtolower(trim((string) ($validacion->categoria_ingreso ?? 'particular'))) === 'empresa'
        ) {
            abort(403, 'No autorizado');
        }

        $validacion->load([
            'subidor:id,name,email',
            'revisor:id,name',
            'firmasActualizador:id,name',
            'usuarioPosesionContrato:id,name',
            'usuarioChecklistRecepcion:id,name',
            'listoRetiroConfirmador:id,name',
            'tipoContrato:id_tipo_contrato,nombre,requiere_documento',
            'credito.registrador:id,name',
            'credito.cuotas',
            'pagos' => fn ($query) => $query->with('registrador:id,name')->orderBy('id_pago'),
        ]);

        $datosIngresoOriginal = $validacion->datos_ingreso;
        $datosIngresoParaVista = null;

        if (is_array($datosIngresoOriginal)) {
            $datosIngresoParaVista = Arr::except($datosIngresoOriginal, ['imagenes']);

            $catalogos = [
                'id_marca' => ['tabla' => 'marca_vehiculos', 'columna_id' => 'id_marca'],
                'id_clase' => ['tabla' => 'clase_vehiculos', 'columna_id' => 'id_clase'],
                'id_pais' => ['tabla' => 'paises', 'columna_id' => 'id_pais'],
                'id_color' => ['tabla' => 'color_vehiculos', 'columna_id' => 'id_color'],
                'id_tipo_combustible' => ['tabla' => 'tipo_combustibles', 'columna_id' => 'id_tipo_combustible'],
                'id_transmision' => ['tabla' => 'transmisiones', 'columna_id' => 'id_transmision'],
            ];

            foreach ($catalogos as $campo => $catalogo) {
                $id = $datosIngresoOriginal[$campo] ?? null;

                if ($id === null || $id === '') {
                    continue;
                }

                $nombre = DB::table($catalogo['tabla'])
                    ->where($catalogo['columna_id'], $id)
                    ->value('nombre');

                $datosIngresoParaVista[$campo] = $nombre ?? 'No disponible';
            }

            // Respaldo con especificaciones inferidas de AxisCloud/Modelo si aún faltan en datos_ingreso
            $datosOficialesShow = is_array($validacion->datos_oficiales) ? $validacion->datos_oficiales : [];
            if (empty($datosIngresoParaVista['cilindraje']) && ! empty($datosOficialesShow['cilindraje'])) {
                $datosIngresoParaVista['cilindraje'] = $datosOficialesShow['cilindraje'];
            }
            if (empty($datosIngresoOriginal['id_tipo_combustible']) && ! empty($datosOficialesShow['combustible'])) {
                $datosIngresoParaVista['id_tipo_combustible'] = $datosOficialesShow['combustible'];
            }
            if (empty($datosIngresoOriginal['id_transmision']) && ! empty($datosOficialesShow['transmision'])) {
                $datosIngresoParaVista['id_transmision'] = $datosOficialesShow['transmision'];
            }
        }

        $descuentoMultasInfo = $this->resolverDescuentoMultasExpediente($validacion);
        $costoAdquisicionShow = round((float) ($datosIngresoOriginal['costo_adquisicion'] ?? 0), 2);
        $descuentoAplicadoShow = $descuentoMultasInfo['tiene_descuento_multas']
            ? $descuentoMultasInfo['descuento_multas']
            : 0.0;
        $clausulasPagoConstancia = $this->construirClausulasPagoConstancia(
            $validacion,
            $costoAdquisicionShow,
            $descuentoMultasInfo['tiene_descuento_multas'],
            $descuentoMultasInfo['descuento_multas'],
        );

        $comparacion = $validacion->comparacion ?? [];
        $ultimaFechaRevisionManual = $validacion->fecha_ultima_revision_manual?->format('Y-m-d') ?? '';
        $ultimaFechaRevisionUsuario = trim((string) ($datosIngresoOriginal['ultima_fecha_revision'] ?? ''));
        if ($ultimaFechaRevisionUsuario === '' && $ultimaFechaRevisionManual !== '') {
            $ultimaFechaRevisionUsuario = $ultimaFechaRevisionManual;
        }
        $ultimaFechaRevisionAxis = trim((string) (
            $validacion->datos_oficiales['ultima_fecha_revision']
            ?? $validacion->datos_oficiales['fecha_ultima_revision_desde']
            ?? ''
        ));

        if ($ultimaFechaRevisionUsuario !== '' || $ultimaFechaRevisionAxis !== '') {
            $parseFechaRevision = static function (string $fecha): ?\DateTimeImmutable {
                foreach (['!d-m-Y H:i:s', '!Y-m-d H:i:s', '!Y-m-d', '!d-m-Y', '!d/m/Y'] as $formato) {
                    $fechaParseada = \DateTimeImmutable::createFromFormat($formato, $fecha);
                    if ($fechaParseada !== false) {
                        return $fechaParseada;
                    }
                }

                return null;
            };
            $fechaUsuario = $parseFechaRevision($ultimaFechaRevisionUsuario);
            $fechaAxis = $parseFechaRevision($ultimaFechaRevisionAxis);
            $esSoloFechaManual = preg_match('/^\d{4}-\d{2}-\d{2}$/', $ultimaFechaRevisionUsuario) === 1;
            $fechaCoincide = $fechaUsuario !== null
                && $fechaAxis !== null
                && (
                    $esSoloFechaManual
                        ? $fechaUsuario->format('Y-m-d') === $fechaAxis->format('Y-m-d')
                        : $fechaUsuario->format('Y-m-d H:i:s') === $fechaAxis->format('Y-m-d H:i:s')
                );
            $fechaVerificable = $fechaUsuario !== null && $fechaAxis !== null;

            $comparacion[] = [
                'campo' => 'Última fecha de revisión (RTV)',
                'clave' => 'ultima_fecha_revision',
                'documento' => $ultimaFechaRevisionUsuario ?: 'No ingresada por el usuario',
                'sistema_web' => $ultimaFechaRevisionAxis ?: 'No disponible',
                'coincide' => $fechaCoincide,
                'estado' => ! $fechaVerificable ? 'no_verificable' : ($fechaCoincide ? 'coincide' : 'diferente'),
                'nota' => ! $fechaVerificable
                    ? 'No se pudo comparar la fecha ingresada con la fecha de AxisCloud.'
                    : ($esSoloFechaManual ? 'Comparado por fecha calendario (YYYY-MM-DD) contra AxisCloud.' : ''),
                'critico' => false,
            ];
        }

        $lugarRevision = trim((string) ($datosIngresoOriginal['lugar_revision'] ?? ''));

        if ($lugarRevision !== '') {
            $comparacion[] = [
                'campo' => 'Lugar de revisión (dato informativo)',
                'clave' => 'lugar_revision',
                'documento' => $lugarRevision,
                'sistema_web' => 'No se compara con AxisCloud',
                'coincide' => false,
                'estado' => 'informativo',
                'nota' => 'Dato ingresado por el usuario; se muestra solo como información.',
                'critico' => false,
            ];
        }

        $tipoContratoCompraVenta = $validacion->categoria_ingreso === 'empresa'
            ? $this->resolverTipoContratoCompraVenta()
            : null;
        $idTipoContratoEfectivo = $validacion->id_tipo_contrato ?? $tipoContratoCompraVenta?->id_tipo_contrato;
        $nombreTipoContratoEfectivo = $validacion->tipoContrato?->nombre ?? $tipoContratoCompraVenta?->nombre;

        $proveedorExpediente = $this->resolverProveedorExpediente($validacion);
        $proveedorNombre = $proveedorExpediente?->nombre;
        $proveedorEsTipoBanco = (bool) ($proveedorExpediente?->es_tipo_banco ?? false);

        $placaDiscrepancia = $this->evaluarDiscrepanciaPlaca($validacion);
        $llavesConfirmadas = $validacion->cantidad_llaves_confirmadas !== null
            ? (int) $validacion->cantidad_llaves_confirmadas
            : (int) ($datosIngresoOriginal['cantidad_llaves_confirmadas'] ?? 0);
        $ordenAlistamiento = AlistamientoVehiculo::query()
            ->with('conductor:id,name')
            ->where('validacion_documento_id', $validacion->id)
            ->first();

        $esParticularShow = strtolower(trim((string) ($validacion->categoria_ingreso ?? 'particular'))) === 'particular';
        $checklistRecepcionCompletado = (bool) $validacion->checklist_recepcion_completado;
        $requiereChecklistPrevioPagos = $esParticularShow
            && in_array($validacion->estado_revision, ['pendiente_comprobante', 'aprobada'], true)
            && ! $checklistRecepcionCompletado;
        $claseTextoChecklist = mb_strtolower(trim((string) (
            $datosIngresoParaVista['id_clase']
            ?? ($validacion->datos_documento['clase'] ?? '')
            ?? ($validacion->datos_oficiales['clase'] ?? '')
        )), 'UTF-8');
        $requierePalancasChecklist = str_contains($claseTextoChecklist, 'camion');
        $puedeCompletarChecklistRecepcion = $request->user()->hasAnyRole(['Vendedor', 'Administrador']);

        return Inertia::render('ValidacionDocumentos/Show', [
            'validacion' => [
                'id' => $validacion->id,
                'placa' => $validacion->placa,
                'placa_discrepancia' => $placaDiscrepancia,
                'proveedor_nombre' => $proveedorNombre,
                'lugar_retiro' => $validacion->lugar_retiro
                    ?? (is_array($datosIngresoOriginal) ? ($datosIngresoOriginal['lugar_retiro'] ?? null) : null),
                'listo_para_retirar_enviado' => $validacion->listo_retiro_confirmado_en !== null
                    || ($ordenAlistamiento !== null && $ordenAlistamiento->estado !== 'pendiente_validacion_documental'),
                'listo_retiro_confirmado_por' => $validacion->listoRetiroConfirmador?->name,
                'listo_retiro_confirmado_en' => (
                    $validacion->listo_retiro_confirmado_en
                    ?? ($ordenAlistamiento !== null && $ordenAlistamiento->estado !== 'pendiente_validacion_documental'
                        ? $ordenAlistamiento->fecha_inicio
                        : null)
                )?->toIso8601String(),
                'alistamiento_estado' => $ordenAlistamiento?->estado,
                'conductor_asignado_nombre' => $ordenAlistamiento?->conductor?->name,
                'puede_marcar_listo_retiro' => $this->puedeMarcarListoParaRetirar($request->user()),
                'revision_url' => ($validacion->ruta_revision ?? Documentos_vehiculo::query()->where('id_vehiculo', $validacion->placa)->value('ruta_revision')) === null
                    ? null
                    : route('validacion-documentos.revision', $validacion),
                'docs_fisicos_admin' => $this->construirResumenDocsFisicosAdmin($validacion),
                'fecha_ultima_revision_manual' => $validacion->fecha_ultima_revision_manual?->format('Y-m-d'),
                'cantidad_llaves_confirmadas' => $llavesConfirmadas,
                'recibio_duplicado' => $validacion->recibio_duplicado !== null
                    ? (bool) $validacion->recibio_duplicado
                    : ($llavesConfirmadas >= 2 ? true : null),
                'tiene_segunda_llave' => $validacion->tiene_segunda_llave !== null
                    ? (bool) $validacion->tiene_segunda_llave
                    : ($llavesConfirmadas >= 2 ? true : null),
                'estado_duplicado_llave' => $validacion->estado_duplicado_llave,
                'control_firmas' => [
                    'generacion_actas' => (bool) $validacion->generacion_actas,
                    'firma_nosotros' => (bool) $validacion->firma_nosotros,
                    'firma_proveedor' => (bool) $validacion->firma_proveedor,
                    'contrato_en_oficina' => (bool) $validacion->contrato_en_oficina,
                    'contrato_en_posesion' => (bool) $validacion->contrato_en_oficina,
                    'contrato_posesion_at' => $validacion->contrato_posesion_at?->toIso8601String(),
                    'contrato_posesion_fecha' => $validacion->contrato_posesion_at?->format('d/m/Y H:i'),
                    'contrato_posesion_usuario' => $validacion->usuarioPosesionContrato?->name,
                    'observacion_firmas' => $validacion->observacion_firmas,
                    'actualizado_por' => $validacion->firmasActualizador?->name,
                    'actualizado_en' => $validacion->firmas_actualizado_en?->toIso8601String(),
                ],
                'tramites_opcionales' => [
                    'requiere_transferencia_dominio' => (bool) $validacion->requiere_transferencia_dominio,
                    'transferencia_dominio_saldada' => (bool) $validacion->transferencia_dominio_saldada,
                    'monto_transferencia_dominio' => $validacion->monto_transferencia_dominio !== null
                        ? (float) $validacion->monto_transferencia_dominio
                        : null,
                    'transferencia_dominio_saldada_en' => $validacion->transferencia_dominio_saldada_en?->toIso8601String(),
                    'comprobante_transferencia_dominio_url' => $validacion->ruta_comprobante_transferencia_dominio === null
                        ? null
                        : route('validacion-documentos.tramites-opcionales.comprobante', [$validacion, 'transferencia_dominio']),
                    'requiere_generar_matricula' => (bool) $validacion->requiere_generar_matricula,
                    'generar_matricula_saldada' => (bool) $validacion->generar_matricula_saldada,
                    'monto_generar_matricula' => $validacion->monto_generar_matricula !== null
                        ? (float) $validacion->monto_generar_matricula
                        : null,
                    'generar_matricula_saldada_en' => $validacion->generar_matricula_saldada_en?->toIso8601String(),
                    'comprobante_generar_matricula_url' => $validacion->ruta_comprobante_generar_matricula === null
                        ? null
                        : route('validacion-documentos.tramites-opcionales.comprobante', [$validacion, 'generar_matricula']),
                ],
                'estado_revision' => $validacion->estado_revision,
                'datos_documento' => $validacion->datos_documento,
                'datos_oficiales' => $validacion->datos_oficiales,
                'comparacion' => $comparacion,
                'resumen_auditoria' => $validacion->resumen_auditoria,
                'datos_ingreso' => $datosIngresoParaVista,
                'alertas_criticas' => $validacion->alertas_criticas,
                'comentario_solicitud' => $validacion->comentario_solicitud,
                'comentario_reenvio' => $validacion->comentario_reenvio,
                'comentario_revision' => $validacion->comentario_revision,
                'puede_reenviar' => $validacion->estado_revision === 'rechazada'
                    && $validacion->subido_por === $request->user()->id,
                'puede_aprobar_rechazar' => $this->puedeAprobarORechazar($request->user()),
                'documento_url' => $validacion->ruta_documento === null
                    ? null
                    : route('validacion-documentos.documento', $validacion),
                'categoria_ingreso' => $validacion->categoria_ingreso ?? 'particular',
                'proveedor_es_tipo_banco' => $proveedorEsTipoBanco,
                'proveedor' => $proveedorExpediente === null ? null : [
                    'id_proveedor' => (int) $proveedorExpediente->id_proveedor,
                    'nombre' => $proveedorExpediente->nombre,
                    'es_tipo_banco' => $proveedorEsTipoBanco,
                ],
                'es_ingreso_lote' => $validacion->es_ingreso_lote !== null
                    ? (bool) $validacion->es_ingreso_lote
                    : true,
                'factura_pendiente' => (bool) ($validacion->factura_pendiente ?? false)
                    && ! (is_string($validacion->ruta_factura) && $validacion->ruta_factura !== ''),
                'checklist_recepcion_completado' => $checklistRecepcionCompletado,
                'checklist_recepcion_at' => $validacion->checklist_recepcion_at?->toIso8601String(),
                'checklist_recepcion_fecha' => $validacion->checklist_recepcion_at?->format('d/m/Y H:i'),
                'checklist_recepcion_usuario' => $validacion->usuarioChecklistRecepcion?->name,
                'checklist_recepcion_datos' => $validacion->checklist_recepcion_datos,
                'requiere_checklist_previo_pagos' => $requiereChecklistPrevioPagos,
                'puede_completar_checklist_recepcion' => $puedeCompletarChecklistRecepcion,
                'requiere_palancas' => $requierePalancasChecklist,
                'cuv_url' => $validacion->ruta_cuv === null
                    ? null
                    : route('validacion-documentos.cuv', $validacion),
                'comprobante_url' => $validacion->ruta_comprobante_pago === null
                    ? null
                    : route('validacion-documentos.comprobante', $validacion),
                'tiene_factura' => is_string($validacion->ruta_factura) && $validacion->ruta_factura !== '',
                'factura_url' => (is_string($validacion->ruta_factura) && $validacion->ruta_factura !== '')
                    ? route('validacion-documentos.factura.ver', $validacion)
                    : null,
                'lote_proveedor' => $validacion->loteProveedor === null ? null : [
                    'id' => $validacion->loteProveedor->id,
                    'numero_lote' => $validacion->loteProveedor->numero_lote,
                    'fecha_lote' => $validacion->loteProveedor->fecha_lote?->format('Y-m-d'),
                    'estado' => $validacion->loteProveedor->estado,
                    'monto_total' => (float) $validacion->loteProveedor->monto_total,
                    'saldo_pendiente' => (float) $validacion->loteProveedor->saldo_pendiente,
                ],
                'forma_pago' => $validacion->forma_pago,
                'id_tipo_contrato' => $idTipoContratoEfectivo,
                'tipo_contrato' => $nombreTipoContratoEfectivo,
                'tipo_contrato_nombre' => $nombreTipoContratoEfectivo,
                'costo_adquisicion' => $costoAdquisicionShow,
                'tiene_descuento_multas' => $descuentoMultasInfo['tiene_descuento_multas'],
                'descuento_multas' => $descuentoMultasInfo['descuento_multas'],
                'saldo_neto_vendedor' => max(0.0, round($costoAdquisicionShow - $descuentoAplicadoShow, 2)),
                'detalle_multas_auditoria' => $this->extraerDetalleMultasAuditoria($validacion),
                'clausulas_pago_constancia' => $clausulasPagoConstancia,
                'credito' => $validacion->credito === null ? null : [
                    'id_credito' => $validacion->credito->id_credito,
                    'monto_total' => (float) $validacion->credito->monto_total,
                    'fecha_vencimiento' => $validacion->credito->fecha_vencimiento?->format('Y-m-d'),
                    'estado' => $validacion->credito->estado,
                    'observaciones' => $validacion->credito->observaciones,
                    'registrado_por' => $validacion->credito->registrador?->name,
                    'created_at' => $validacion->credito->created_at?->toIso8601String(),
                    'modalidad' => $validacion->credito->modalidad ?? null,
                    'monto_inicial' => (float) ($validacion->credito->monto_inicial ?? 0),
                    'monto_financiado' => (float) ($validacion->credito->monto_financiado ?? 0),
                    'saldo_pendiente' => (float) ($validacion->credito->saldo_pendiente ?? 0),
                    'numero_cuotas' => $validacion->credito->numero_cuotas,
                    'pendiente_aprobacion' => $validacion->credito->estado === 'pendiente_aprobacion_credito',
                    'cuotas' => $validacion->credito->cuotas->map(static fn (CuotaCredito $c): array => [
                        'id_cuota_credito' => $c->id_cuota_credito,
                        'numero_cuota' => $c->numero_cuota,
                        'fecha_vencimiento' => $c->fecha_vencimiento?->format('Y-m-d'),
                        'monto_capital' => (float) $c->monto_capital,
                        'monto_interes' => (float) $c->monto_interes,
                        'valor_cuota' => (float) $c->valor_cuota,
                        'monto_pagado' => (float) $c->monto_pagado,
                        'estado' => $c->estado,
                    ])->values()->all(),
                ],
                'puede_aprobar_credito' => $this->puedeAprobarCredito($request->user()),
                'pagos' => $validacion->pagos->map(static fn (PagoVehiculo $pago): array => [
                    'id_pago' => $pago->id_pago,
                    'monto' => (float) $pago->monto,
                    'tipo_pago' => $pago->tipo_pago,
                    'fecha_pago' => $pago->fecha_pago?->format('Y-m-d'),
                    'fecha_comprobante' => $pago->fecha_comprobante?->format('Y-m-d'),
                    'nombre_pagador' => $pago->nombre_pagador,
                    'beneficiario' => $pago->beneficiario,
                    'numero_comprobante' => $pago->numero_comprobante,
                    'banco_comprobante' => $pago->banco_comprobante,
                    'lectura_manual_forzada' => (bool) $pago->lectura_manual_forzada,
                    'registrado_por' => $pago->registrador?->name,
                    'comprobante_url' => route('validacion-documentos.pago.comprobante', [$validacion, $pago]),
                ])->values(),
                'ruta_cedula_cliente' => $validacion->ruta_cedula_cliente,
                'datos_cedula_cliente' => $validacion->datos_cedula_cliente,
                'ruta_contrato_generado' => $validacion->ruta_contrato_generado,
                'cedula_url' => $validacion->ruta_cedula_cliente === null
                    ? null
                    : route('validacion-documentos.cedula', $validacion),
                'contrato_url' => $validacion->ruta_contrato_generado === null
                    ? null
                    : route('validacion-documentos.contrato', $validacion),
                'vehiculo_contrato' => $this->resolverDatosVehiculoContrato($validacion, $datosIngresoParaVista),
                'subido_por' => $validacion->subidor?->name ?? 'Usuario eliminado',
                'subido_por_email' => $validacion->subidor?->email,
                'revisado_por' => $validacion->revisor?->name,
                'created_at' => $validacion->created_at?->toIso8601String(),
                'revisado_en' => $validacion->revisado_en?->toIso8601String(),
            ],
            'tiposContrato' => TipoContrato::query()
                ->orderBy('id_tipo_contrato')
                ->get(['id_tipo_contrato', 'nombre', 'requiere_documento']),
            'ivaVigente' => app(ContabilidadService::class)->obtenerIvaVigente(),
            'retencionesIr' => Schema::hasTable('configuracion_retenciones')
                ? ConfiguracionRetencion::query()
                    ->where('tipo', ConfiguracionRetencion::TIPO_IR)
                    ->where('activo', true)
                    ->orderBy('porcentaje')
                    ->get(['id', 'codigo_sri', 'nombre', 'porcentaje'])
                : [],
            'retencionesIva' => Schema::hasTable('configuracion_retenciones')
                ? ConfiguracionRetencion::query()
                    ->where('tipo', ConfiguracionRetencion::TIPO_IVA)
                    ->where('activo', true)
                    ->orderBy('porcentaje')
                    ->get(['id', 'codigo_sri', 'nombre', 'porcentaje'])
                : [],
            'success' => session('success'),
        ]);
    }

    public function documento(Request $request, ValidacionDocumento $validacion): StreamedResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);
        abort_unless($validacion->ruta_documento !== null, 404);

        $disk = Storage::disk('local')->exists($validacion->ruta_documento)
            ? Storage::disk('local')
            : Storage::disk(config('filesystems.default', 'r2'));

        abort_unless($disk->exists($validacion->ruta_documento), 404);

        $extension = pathinfo($validacion->ruta_documento, PATHINFO_EXTENSION) ?: 'bin';

        return $disk->download(
            $validacion->ruta_documento,
            "matricula_{$validacion->placa}.{$extension}",
            [
                'Content-Type' => $validacion->mime_type ?? 'application/octet-stream',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function escanearMatricula(Request $request, ValidacionDocumento $validacion): JsonResponse
    {
        set_time_limit(180);
        $this->asegurarAccesoExpediente($request->user(), $validacion, true);

        abort_unless(
            ($validacion->categoria_ingreso ?? 'particular') === 'empresa',
            403,
            'El escaneo de matrícula desde revisión solo está habilitado para vehículos de categoría Empresa.',
        );

        abort_unless(
            $validacion->estado_revision === 'pendiente',
            409,
            'Solo se puede auditar la matrícula mientras el expediente está pendiente de revisión.',
        );

        $request->validate([
            'documento' => [
                'required',
                'file',
                'extensions:pdf,jpg,jpeg,png,webp',
                'mimetypes:application/pdf,application/x-pdf,application/acrobat,applications/vnd.pdf,text/pdf,text/x-pdf,application/octet-stream,image/jpeg,image/png,image/webp',
                'max:20480',
            ],
        ], [
            'documento.extensions' => 'El archivo de matrícula debe ser un PDF o imagen (JPG, JPEG, PNG o WebP).',
            'documento.mimetypes' => 'El archivo de matrícula no tiene un formato admitido (PDF o imagen JPG/PNG/WebP).',
            'documento.max' => 'El archivo de matrícula supera el tamaño máximo permitido de 20 MB.',
        ]);

        $archivoMatricula = $request->file('documento');
        $rutaAnterior = $validacion->ruta_documento;
        $rutaMatricula = $archivoMatricula->store(
            "validacion-documentos/{$validacion->id}/matricula",
            'local',
        );

        if (! is_string($rutaMatricula)) {
            throw ValidationException::withMessages([
                'documento' => 'No se pudo guardar la matrícula. Inténtalo nuevamente.',
            ]);
        }

        try {
            $validacion->update([
                'ruta_documento' => $rutaMatricula,
                'mime_type' => $archivoMatricula->getMimeType() ?? 'application/octet-stream',
            ]);
        } catch (Throwable $exception) {
            if (! Storage::disk('local')->delete($rutaMatricula)) {
                Log::warning('A newly uploaded registration document could not be removed after persistence failed.', [
                    'validacion_id' => $validacion->id,
                    'file_path' => $rutaMatricula,
                ]);
            }

            throw $exception;
        }

        if (
            is_string($rutaAnterior)
            && $rutaAnterior !== $rutaMatricula
            && Storage::disk('local')->exists($rutaAnterior)
            && ! Storage::disk('local')->delete($rutaAnterior)
        ) {
            Log::warning('A replaced registration document could not be removed from private storage.', [
                'validacion_id' => $validacion->id,
                'file_path' => $rutaAnterior,
            ]);
        }

        try {
            $response = app(AuditoriaVehicularService::class)->escanearYComparar(
                $request,
                $archivoMatricula,
                fn (string $placa, string $archivoTemp, string $cedula): int => $this->ejecutarAuditoriaCompleta(
                    $placa,
                    $archivoTemp,
                    $cedula,
                ),
                $validacion,
                $rutaMatricula,
            );
        } catch (Throwable $exception) {
            Log::warning('Registration document audit failed after the document was safely stored.', [
                'validacion_id' => $validacion->id,
                'exception' => $exception->getMessage(),
            ]);

            return $this->respuestaAuditoriaMatriculaFallida($validacion, $rutaMatricula);
        }

        $data = $response->getData(true);
        if (
            $response->getStatusCode() >= 400
            || ! is_array($data)
            || ($data['success'] ?? false) !== true
        ) {
            return $this->respuestaAuditoriaMatriculaFallida(
                $validacion,
                $rutaMatricula,
                is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : null,
            );
        }

        return response()->json([
            ...$data,
            'archivo_guardado' => true,
            'auditoria_completada' => true,
            'ruta_matricula' => $rutaMatricula,
            'documento_url' => route('validacion-documentos.documento', $validacion),
        ], $response->getStatusCode());
    }

    private function respuestaAuditoriaMatriculaFallida(
        ValidacionDocumento $validacion,
        string $rutaMatricula,
        ?string $detalle = null,
    ): JsonResponse {
        Log::warning('Registration document audit is available for manual review.', [
            'validacion_id' => $validacion->id,
            'detalle' => $detalle,
        ]);

        return response()->json([
            'success' => true,
            'archivo_guardado' => true,
            'auditoria_completada' => false,
            'ruta_matricula' => $rutaMatricula,
            'documento_url' => route('validacion-documentos.documento', $validacion),
            'message' => 'AxisCloud no pudo completar la auditoría. Verifica los datos en el formulario manual.',
        ]);
    }

    protected function ejecutarAuditoriaCompleta(string $placa, string $archivoTemp, string $cedula): int
    {
        $bridge = app(AuditoriaBridgeClient::class);
        if ($bridge->estaConfigurado()) {
            return $bridge->ejecutarAuditoriaCompleta($placa, $archivoTemp, $cedula);
        }

        $nodeBin = file_exists('C:\laragon\bin\nodejs\node-v22\node.exe')
            ? '"C:\laragon\bin\nodejs\node-v22\node.exe"'
            : 'node';

        $scriptPath = file_exists(base_path('auditoria_completa.cjs'))
            ? base_path('auditoria_completa.cjs')
            : base_path('consultar_axis.cjs');

        $salidaConsola = [];
        $scriptArg = escapeshellarg($scriptPath);
        $placaArg = escapeshellarg($placa);
        $archivoArg = escapeshellarg($archivoTemp);
        $cedulaArg = escapeshellarg($cedula);
        $codigoSalida = 0;

        exec("{$nodeBin} {$scriptArg} {$placaArg} {$archivoArg} {$cedulaArg} 2>&1", $salidaConsola, $codigoSalida);

        return $codigoSalida;
    }

    public function descargarRevision(Request $request, ValidacionDocumento $validacion): StreamedResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);

        $rutaRevision = $validacion->ruta_revision
            ?? Documentos_vehiculo::query()->where('id_vehiculo', $validacion->placa)->value('ruta_revision');
        abort_unless(is_string($rutaRevision) && $rutaRevision !== '', 404);

        $disk = Storage::disk(config('filesystems.default', 'r2'));

        abort_unless($disk->exists($rutaRevision), 404);

        $extension = pathinfo($rutaRevision, PATHINFO_EXTENSION) ?: 'pdf';

        return $disk->download(
            $rutaRevision,
            "revision-rtv-{$validacion->placa}.{$extension}",
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }

    public function guardarRevision(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);

        if (! $request->hasFile('documento_revision') && $request->hasFile('archivo_rtv')) {
            $request->files->set('documento_revision', $request->file('archivo_rtv'));
        }

        $validated = $request->validate([
            'documento_revision' => [
                'nullable',
                'file',
                'extensions:pdf,jpg,jpeg,png,webp',
                'mimetypes:application/pdf,application/x-pdf,application/acrobat,applications/vnd.pdf,text/pdf,text/x-pdf,application/octet-stream,image/jpeg,image/png,image/webp',
                'max:10240',
            ],
            'fecha_ultima_revision_manual' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'documento_revision.extensions' => 'La RTV debe ser un archivo PDF o imagen (.pdf, .jpg, .jpeg, .png, .webp).',
            'documento_revision.mimetypes' => 'El formato del archivo RTV no es admitido.',
            'documento_revision.max' => 'El archivo RTV no debe superar los 10 MB.',
        ]);

        if (! $request->hasFile('documento_revision') && empty($validated['fecha_ultima_revision_manual'])) {
            throw ValidationException::withMessages([
                'documento_revision' => 'Sube el certificado de Revisión Vehicular (RTV) o ingresa la fecha de la última revisión.',
            ]);
        }

        $diskName = config('filesystems.default', 'r2');
        $disk = Storage::disk($diskName);
        $nuevaRuta = null;
        $rutaAnterior = $validacion->ruta_revision;

        if ($request->hasFile('documento_revision')) {
            $archivoRtv = $request->file('documento_revision');
            $extensionRtv = strtolower((string) $archivoRtv->getClientOriginalExtension()) ?: 'pdf';
            $nombreSeguroRtv = bin2hex(random_bytes(20)).'.'.$extensionRtv;
            $nuevaRuta = $archivoRtv->storeAs(
                "validacion-documentos/{$validacion->id}/revision",
                $nombreSeguroRtv,
                $diskName,
            );

            if (! is_string($nuevaRuta)) {
                throw ValidationException::withMessages([
                    'documento_revision' => 'No se pudo almacenar el documento de Revisión Vehicular.',
                ]);
            }
        }

        $usuario = $request->user();

        try {
            DB::transaction(function () use ($validacion, $nuevaRuta, $validated, $usuario): void {
                $bloqueada = ValidacionDocumento::query()
                    ->whereKey($validacion->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $updates = [];
                if ($nuevaRuta !== null) {
                    $updates['ruta_revision'] = $nuevaRuta;
                }
                if (! empty($validated['fecha_ultima_revision_manual'])) {
                    $updates['fecha_ultima_revision_manual'] = $validated['fecha_ultima_revision_manual'];
                }

                if ($updates !== []) {
                    $bloqueada->update($updates);
                }

                // Sincronización directa con Inventario si el vehículo ya existe en `vehiculos`
                if ($nuevaRuta !== null && Vehiculo::query()->whereKey($bloqueada->placa)->exists()) {
                    Documentos_vehiculo::query()->updateOrCreate(
                        ['id_vehiculo' => $bloqueada->placa],
                        ['ruta_revision' => $nuevaRuta],
                    );

                    $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Actualización Documental']);
                    Movimientos_vehiculo::create([
                        'id_vehiculo' => $bloqueada->placa,
                        'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                        'id_usuario' => $usuario?->id,
                        'descripcion' => sprintf(
                            'Archivo de RTV cargado desde Validación de Documentos por %s.',
                            $usuario?->name ?? 'Usuario',
                        ),
                        'fecha_movimiento' => now(),
                    ]);
                }
            });
        } catch (Throwable $exception) {
            if ($nuevaRuta !== null) {
                $disk->delete($nuevaRuta);
            }

            throw $exception;
        }

        if ($nuevaRuta !== null && $rutaAnterior !== null && $rutaAnterior !== $nuevaRuta) {
            $disk->delete($rutaAnterior);
        }

        return back()->with(
            'success',
            $nuevaRuta !== null
                ? 'Documento de Revisión Vehicular (RTV) guardado en almacenamiento privado.'
                : 'Fecha de última revisión vehicular guardada y sincronizada con la auditoría.',
        );
    }

    public function actualizarLlaves(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);

        $validated = $request->validate([
            'cantidad_llaves_confirmadas' => ['nullable', 'integer', 'min:0', 'max:10'],
            'recibio_duplicado' => ['nullable', 'boolean'],
            'tiene_segunda_llave' => ['nullable', 'boolean'],
        ]);

        $usuario = $request->user();
        $usaFlujoDuplicado = array_key_exists('recibio_duplicado', $validated) && $validated['recibio_duplicado'] !== null;

        if ($usaFlujoDuplicado) {
            $recibioDuplicado = (bool) $validated['recibio_duplicado'];
            if ($recibioDuplicado) {
                $tieneSegundaLlave = true;
                $cantidad = max(2, (int) ($validated['cantidad_llaves_confirmadas'] ?? 2));
                $estadoDuplicado = 'recibido';
            } else {
                $tieneSegundaLlave = (bool) ($validated['tiene_segunda_llave'] ?? false);
                $cantidad = 1;
                $estadoDuplicado = $tieneSegundaLlave ? 'pendiente_seguimiento' : 'sin_duplicado';
            }
        } else {
            $cantidad = (int) ($validated['cantidad_llaves_confirmadas'] ?? 0);
            $recibioDuplicado = $cantidad >= 2;
            $tieneSegundaLlave = $cantidad >= 2;
            $estadoDuplicado = $cantidad >= 2 ? 'recibido' : ($cantidad === 1 ? 'sin_duplicado' : null);
        }

        DB::transaction(function () use (
            $validacion,
            $cantidad,
            $recibioDuplicado,
            $tieneSegundaLlave,
            $estadoDuplicado,
            $usuario,
        ): void {
            $bloqueada = ValidacionDocumento::query()
                ->whereKey($validacion->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $datosIngreso = is_array($bloqueada->datos_ingreso) ? $bloqueada->datos_ingreso : [];
            $datosIngreso['cantidad_llaves_confirmadas'] = $cantidad;

            $bloqueada->update([
                'cantidad_llaves_confirmadas' => $cantidad,
                'recibio_duplicado' => $estadoDuplicado !== null ? $recibioDuplicado : null,
                'tiene_segunda_llave' => $estadoDuplicado !== null ? $tieneSegundaLlave : null,
                'estado_duplicado_llave' => $estadoDuplicado,
                'datos_ingreso' => $datosIngreso,
            ]);

            $vehiculo = Vehiculo::query()
                ->where('id_vehiculo', $bloqueada->placa)
                ->lockForUpdate()
                ->first();

            if ($vehiculo !== null) {
                $vehiculo->update([
                    'cantidad_llaves_confirmadas' => $cantidad,
                    'recibio_duplicado' => $estadoDuplicado !== null ? $recibioDuplicado : $vehiculo->recibio_duplicado,
                    'tiene_segunda_llave' => $estadoDuplicado !== null ? $tieneSegundaLlave : $vehiculo->tiene_segunda_llave,
                    'estado_duplicado_llave' => $estadoDuplicado ?? $vehiculo->estado_duplicado_llave,
                ]);

                $etiquetaEstado = match ($estadoDuplicado) {
                    'recibido' => "con duplicado recibido ({$cantidad} llaves)",
                    'pendiente_seguimiento' => '1 llave · duplicado pendiente de seguimiento',
                    'sin_duplicado' => '1 llave · sin duplicado',
                    default => "{$cantidad} llave(s) confirmada(s)",
                };

                $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Recepción de Llaves']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                    'id_usuario' => $usuario?->id,
                    'descripcion' => "Control de llaves actualizado desde Validación de Documentos por {$usuario?->name}: {$etiquetaEstado}.",
                    'fecha_movimiento' => now(),
                ]);
            }
        });

        $mensaje = match ($estadoDuplicado) {
            'recibido' => "Control de llaves guardado: {$cantidad} llaves (con duplicado recibido).",
            'pendiente_seguimiento' => 'Control de llaves guardado: 1 llave recibida con alerta de seguimiento para pedir duplicado.',
            'sin_duplicado' => 'Control de llaves guardado: 1 llave (sin duplicado).',
            default => "Cantidad de llaves confirmadas actualizada a {$cantidad}.",
        };

        return back()->with('success', $mensaje);
    }

    public function guardarControlFirmas(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);

        $validated = $request->validate([
            'generacion_actas' => ['nullable', 'boolean'],
            'firma_nosotros' => ['required', 'boolean'],
            'firma_proveedor' => ['required', 'boolean'],
            'contrato_en_oficina' => ['required', 'boolean'],
            'observacion_firmas' => ['nullable', 'string', 'max:1000'],
        ]);

        $generacionActas = (bool) ($validated['generacion_actas'] ?? false);
        $firmaNosotros = (bool) $validated['firma_nosotros'];
        $firmaProveedor = (bool) $validated['firma_proveedor'];
        $contratoEnOficina = (bool) $validated['contrato_en_oficina'];
        $observacion = isset($validated['observacion_firmas']) && trim((string) $validated['observacion_firmas']) !== ''
            ? trim((string) $validated['observacion_firmas'])
            : null;
        $usuarioId = $request->user()->id;
        $nombreUsuario = $request->user()->name;
        $ahora = now();

        DB::transaction(function () use (
            $validacion,
            $generacionActas,
            $firmaNosotros,
            $firmaProveedor,
            $contratoEnOficina,
            $observacion,
            $usuarioId,
            $nombreUsuario,
            $ahora,
        ): void {
            $bloqueada = ValidacionDocumento::query()
                ->whereKey($validacion->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $estabaEnPosesion = (bool) $bloqueada->contrato_en_oficina;
            if ($contratoEnOficina) {
                $posesionAt = ($estabaEnPosesion && $bloqueada->contrato_posesion_at !== null)
                    ? $bloqueada->contrato_posesion_at
                    : $ahora;
                $posesionUserId = ($estabaEnPosesion && $bloqueada->contrato_posesion_user_id !== null)
                    ? $bloqueada->contrato_posesion_user_id
                    : $usuarioId;
            } else {
                $posesionAt = null;
                $posesionUserId = null;
            }

            $payload = [
                'generacion_actas' => $generacionActas,
                'firma_nosotros' => $firmaNosotros,
                'firma_proveedor' => $firmaProveedor,
                'contrato_en_oficina' => $contratoEnOficina,
                'contrato_posesion_at' => $posesionAt,
                'contrato_posesion_user_id' => $posesionUserId,
                'observacion_firmas' => $observacion,
                'firmas_actualizado_por' => $usuarioId,
                'firmas_actualizado_en' => $ahora,
            ];

            $bloqueada->update($payload);

            $vehiculoExistente = Vehiculo::query()->find($bloqueada->placa);
            if ($vehiculoExistente !== null) {
                $vehiculoExistente->update([
                    'contrato_en_posesion' => $contratoEnOficina,
                    'contrato_posesion_at' => $posesionAt,
                    'contrato_posesion_user_id' => $posesionUserId,
                ]);

                Documentos_vehiculo::updateOrCreate(
                    ['id_vehiculo' => $bloqueada->placa],
                    $payload,
                );

                $tipoMovimiento = Tipo_movimiento::firstOrCreate([
                    'nombre' => 'Control de Firmas de Contrato',
                ]);

                if ($contratoEnOficina && ! $estabaEnPosesion) {
                    $resumen = sprintf(
                        'Contrato físico confirmado en posesión del concesionario por %s el %s.%s',
                        $nombreUsuario,
                        $ahora->format('d/m/Y H:i'),
                        $observacion !== null ? " | Obs: {$observacion}" : '',
                    );
                } else {
                    $resumen = sprintf(
                        'Control de contrato actualizado — Generación de actas: %s | Enviado al proveedor / En posesión de notaría: %s | Firma Concesionario: %s | Contrato en posesión de nosotros: %s%s',
                        $generacionActas ? 'Completado' : 'Pendiente',
                        $firmaProveedor ? 'Completado' : 'Pendiente',
                        $firmaNosotros ? 'Completado' : 'Pendiente',
                        $contratoEnOficina ? 'Completado' : 'Pendiente',
                        $observacion !== null ? " | Obs: {$observacion}" : '',
                    );
                }

                Movimientos_vehiculo::create([
                    'id_vehiculo' => $bloqueada->placa,
                    'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                    'id_usuario' => $usuarioId,
                    'descripcion' => $resumen,
                    'fecha_movimiento' => $ahora,
                ]);
            }
        });

        return back()->with('success', 'Control de firmas y posesión física del contrato actualizado.');
    }

    public function configurarTramitesOpcionales(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion, true);

        $validated = $request->validate([
            'requiere_transferencia_dominio' => ['required', 'boolean'],
            'requiere_generar_matricula' => ['required', 'boolean'],
        ]);

        $reqTransferencia = (bool) $validated['requiere_transferencia_dominio'];
        $reqMatricula = (bool) $validated['requiere_generar_matricula'];

        DB::transaction(function () use ($validacion, $reqTransferencia, $reqMatricula): void {
            $bloqueada = ValidacionDocumento::query()
                ->whereKey($validacion->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $payload = [
                'requiere_transferencia_dominio' => $reqTransferencia,
                'requiere_generar_matricula' => $reqMatricula,
            ];

            $bloqueada->update($payload);

            if (Vehiculo::query()->whereKey($bloqueada->placa)->exists()) {
                Documentos_vehiculo::updateOrCreate(
                    ['id_vehiculo' => $bloqueada->placa],
                    $payload,
                );
            }
        });

        return back()->with('success', 'Configuración de trámites opcionales actualizada.');
    }

    public function saldarTramiteOpcional(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion, true);

        $validated = $request->validate([
            'tipo' => ['required', 'string', Rule::in(['transferencia_dominio', 'generar_matricula'])],
            'monto' => ['required', 'numeric', 'min:0.01'],
            'comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ], [
            'monto.required' => 'Debes ingresar el monto del trámite.',
            'monto.min' => 'El monto debe ser mayor a $0.00.',
            'comprobante.required' => 'Debes subir la foto o PDF del comprobante para saldar este trámite.',
        ]);

        $tipo = (string) $validated['tipo'];
        $monto = round((float) $validated['monto'], 2);
        $disk = config('filesystems.default', 'local');
        if ($disk === 'public') {
            $disk = 'local';
        }

        $rutaNueva = $request->file('comprobante')->store(
            "validacion-documentos/{$validacion->id}/tramites-opcionales/{$tipo}",
            $disk,
        );

        if (! is_string($rutaNueva)) {
            throw new RuntimeException('No se pudo almacenar el comprobante del trámite en almacenamiento privado.');
        }

        $rutaAnterior = null;
        $ahora = now();
        $usuario = $request->user();

        try {
            DB::transaction(function () use (
                $validacion,
                $tipo,
                $monto,
                $rutaNueva,
                $ahora,
                $usuario,
                &$rutaAnterior,
            ): void {
                $bloqueada = ValidacionDocumento::query()
                    ->whereKey($validacion->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($tipo === 'transferencia_dominio') {
                    $rutaAnterior = $bloqueada->ruta_comprobante_transferencia_dominio;
                    $montoAnterior = (bool) $bloqueada->transferencia_dominio_saldada
                        ? (float) ($bloqueada->monto_transferencia_dominio ?? 0)
                        : 0.0;
                    $payload = [
                        'requiere_transferencia_dominio' => true,
                        'transferencia_dominio_saldada' => true,
                        'monto_transferencia_dominio' => $monto,
                        'ruta_comprobante_transferencia_dominio' => $rutaNueva,
                        'transferencia_dominio_saldada_en' => $ahora,
                    ];
                    $etiquetaTramite = 'Transferencia de dominio';
                    $nombreMovimiento = 'Transferencia de Dominio Saldada';
                } else {
                    $rutaAnterior = $bloqueada->ruta_comprobante_generar_matricula;
                    $montoAnterior = (bool) $bloqueada->generar_matricula_saldada
                        ? (float) ($bloqueada->monto_generar_matricula ?? 0)
                        : 0.0;
                    $tipoContratoPropio = TipoContrato::firstOrCreate(
                        ['nombre' => 'Propio'],
                        ['requiere_documento' => false, 'cantidad_documentos' => 0],
                    );
                    $payload = [
                        'requiere_generar_matricula' => true,
                        'generar_matricula_saldada' => true,
                        'monto_generar_matricula' => $monto,
                        'ruta_comprobante_generar_matricula' => $rutaNueva,
                        'generar_matricula_saldada_en' => $ahora,
                        'id_tipo_contrato' => $tipoContratoPropio->id_tipo_contrato,
                    ];
                    $etiquetaTramite = 'Generación de matrícula';
                    $nombreMovimiento = 'Generación de Matrícula Saldada';
                }

                $bloqueada->update($payload);

                $vehiculo = Vehiculo::query()->whereKey($bloqueada->placa)->lockForUpdate()->first();
                if ($vehiculo !== null) {
                    Documentos_vehiculo::updateOrCreate(
                        ['id_vehiculo' => $vehiculo->id_vehiculo],
                        $payload,
                    );

                    $updatesVehiculo = [];
                    if ($tipo === 'generar_matricula') {
                        $updatesVehiculo['ultimo_anio_matricula_pagada'] = (int) $ahora->year;
                        $updatesVehiculo['matricula_pagada_en'] = $ahora;
                        $updatesVehiculo['id_tipo_contrato'] = $payload['id_tipo_contrato'];
                    }
                    if ($updatesVehiculo !== []) {
                        $vehiculo->update($updatesVehiculo);
                    }

                    CostoVehiculoService::registrarDesdeOrigenExterno(
                        $vehiculo,
                        'Validación Documental',
                        CostoVehiculoService::referenciaTramiteValidacion($bloqueada->id, $tipo),
                        [
                            'user_id' => $usuario->id,
                            'categoria' => 'Trámites / Matrícula / Multas',
                            'concepto' => "{$etiquetaTramite} (Validación Documental)",
                            'monto' => $monto,
                            'fecha_pago' => $ahora->format('Y-m-d'),
                            'ruta_comprobante' => $rutaNueva,
                        ],
                    );

                    $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => $nombreMovimiento]);
                    $detalleCambioPropio = $tipo === 'generar_matricula'
                        ? ' · Tipo de contrato actualizado automáticamente a Propio.'
                        : '';
                    Movimientos_vehiculo::create([
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                        'id_usuario' => $usuario->id,
                        'descripcion' => sprintf(
                            '%s saldada por %s · Monto: $%s (registrado en gastos acumulados del vehículo con comprobante privado)%s',
                            $etiquetaTramite,
                            $usuario->name,
                            number_format($monto, 2, '.', ','),
                            $detalleCambioPropio,
                        ),
                        'fecha_movimiento' => $ahora,
                    ]);
                }
            });
        } catch (Throwable $exception) {
            Storage::disk($disk)->delete($rutaNueva);
            throw $exception;
        }

        if (is_string($rutaAnterior) && $rutaAnterior !== '' && $rutaAnterior !== $rutaNueva) {
            Storage::disk($disk)->delete($rutaAnterior);
        }

        $nombreTexto = $tipo === 'transferencia_dominio' ? 'Transferencia de dominio' : 'Generación de matrícula';

        return back()->with(
            'success',
            "{$nombreTexto} saldada correctamente ($".number_format($monto, 2).') con comprobante respaldado.',
        );
    }

    public function descargarComprobanteTramiteOpcional(Request $request, ValidacionDocumento $validacion, string $tipo): StreamedResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);
        abort_unless(in_array($tipo, ['transferencia_dominio', 'generar_matricula'], true), 404);

        $ruta = $tipo === 'transferencia_dominio'
            ? $validacion->ruta_comprobante_transferencia_dominio
            : $validacion->ruta_comprobante_generar_matricula;

        $disk = config('filesystems.default', 'local');
        if ($disk === 'public') {
            $disk = 'local';
        }

        abort_unless(is_string($ruta) && $ruta !== '' && Storage::disk($disk)->exists($ruta), 404);

        return Storage::disk($disk)->response($ruta, null, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function corregirPlaca(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion, true);
        abort_unless($validacion->estado_revision === 'pendiente', 409, 'Solo se puede corregir la placa mientras el expediente está pendiente.');

        $validated = $request->validate([
            'placa' => ['required', 'string', 'min:6', 'max:12'],
        ]);

        $nuevaPlaca = $this->normalizarPlacaValidacion($validated['placa']);

        if (! preg_match('/^[A-Z0-9]{6,10}$/', $nuevaPlaca)) {
            throw ValidationException::withMessages([
                'placa' => 'El formato de placa ingresado no es válido.',
            ]);
        }

        if (Vehiculo::query()->where('id_vehiculo', $nuevaPlaca)->exists()) {
            throw ValidationException::withMessages([
                'placa' => "Ya existe un vehículo registrado en inventario con la placa {$nuevaPlaca}.",
            ]);
        }

        DB::transaction(function () use ($validacion, $nuevaPlaca): void {
            $bloqueada = ValidacionDocumento::query()
                ->whereKey($validacion->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $datosIngreso = is_array($bloqueada->datos_ingreso) ? $bloqueada->datos_ingreso : [];
            $datosIngreso['id_vehiculo'] = $nuevaPlaca;

            $bloqueada->update([
                'placa' => $nuevaPlaca,
                'datos_ingreso' => $datosIngreso,
            ]);

            AlistamientoVehiculo::query()
                ->where('validacion_documento_id', $bloqueada->id)
                ->update(['placa_referencia' => $nuevaPlaca]);
        });

        return back()->with('success', "Placa del expediente corregida a {$nuevaPlaca}.");
    }

    public function corregirLecturaMatricula(Request $request, ValidacionDocumento $validacion): RedirectResponse|JsonResponse
    {
        set_time_limit(180);
        $this->asegurarAccesoExpediente($request->user(), $validacion, true);

        abort_unless(
            $validacion->estado_revision === 'pendiente',
            409,
            'Solo se puede corregir la lectura de la matrícula mientras el expediente está pendiente.',
        );

        $validated = $request->validate([
            'placa' => ['required', 'string', 'min:6', 'max:12'],
            'chasis' => ['nullable', 'string', 'max:50'],
            'motor' => ['nullable', 'string', 'max:50'],
        ]);

        $placaNormalizada = $this->normalizarPlacaValidacion($validated['placa']);

        if (! preg_match('/^[A-Z]{3}\d{3,4}$/', $placaNormalizada) && ! preg_match('/^[A-Z0-9]{6,10}$/', $placaNormalizada)) {
            throw ValidationException::withMessages([
                'placa' => 'El formato de placa ingresado no es válido (3 letras iniciales + 3 o 4 números).',
            ]);
        }

        $resultado = app(AuditoriaVehicularService::class)->reAuditarConLecturaCorregida(
            $validacion,
            $placaNormalizada,
            isset($validated['chasis']) ? (string) $validated['chasis'] : null,
            isset($validated['motor']) ? (string) $validated['motor'] : null,
            fn (string $placa, string $archivoTemp, string $cedula): int => $this->ejecutarAuditoriaCompleta(
                $placa,
                $archivoTemp,
                $cedula,
            ),
        );

        $mensaje = $resultado['axis_actualizado']
            ? "Lectura de matrícula corregida a {$resultado['placa']} y re-auditada contra fuentes oficiales."
            : "Lectura de matrícula corregida a {$resultado['placa']} (fuentes oficiales no respondieron en este intento; se actualizó la comparación local).";

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'success' => true,
                'placa' => $resultado['placa'],
                'axis_actualizado' => $resultado['axis_actualizado'],
                'alertas_criticas' => $resultado['alertas_criticas'],
                'message' => $mensaje,
            ]);
        }

        return back()->with('success', $mensaje);
    }

    private function normalizarPlacaValidacion(mixed $placa): string
    {
        return app(GeminiMatriculaOcrService::class)
            ->normalizarPlacaEcuatoriana((string) $placa);
    }

    /**
     * @return array{hay_discrepancia: bool, placa_ingresada: string, placa_matricula: string, placa_oficial: string, mensaje: string}
     */
    private function evaluarDiscrepanciaPlaca(ValidacionDocumento $validacion): array
    {
        $placaIngresada = $this->normalizarPlacaValidacion($validacion->placa);
        $placaMatricula = $this->normalizarPlacaValidacion($validacion->datos_documento['placa'] ?? '');
        $placaOficial = $this->normalizarPlacaValidacion($validacion->datos_oficiales['placa'] ?? '');

        $placaComparacion = $placaMatricula !== '' ? $placaMatricula : $placaOficial;
        $hayDiscrepancia = $placaIngresada !== ''
            && $placaComparacion !== ''
            && $placaIngresada !== $placaComparacion;

        $mensaje = $hayDiscrepancia
            ? "Error de tipeo detectado: La placa ingresada inicialmente ({$placaIngresada}) no coincide con la placa leída en la matrícula ({$placaComparacion}). Corrige la placa o sube la matrícula correcta antes de aprobar."
            : '';

        return [
            'hay_discrepancia' => $hayDiscrepancia,
            'placa_ingresada' => $placaIngresada,
            'placa_matricula' => $placaMatricula,
            'placa_oficial' => $placaOficial,
            'mensaje' => $mensaje,
        ];
    }

    public function cuv(Request $request, ValidacionDocumento $validacion): StreamedResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);
        abort_unless($validacion->ruta_cuv !== null, 404);

        $disk = Storage::disk(config('filesystems.default', 'r2'));

        abort_unless($disk->exists($validacion->ruta_cuv), 404);

        $extension = pathinfo($validacion->ruta_cuv, PATHINFO_EXTENSION) ?: 'bin';

        return $disk->download(
            $validacion->ruta_cuv,
            "cuv_{$validacion->placa}.{$extension}",
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }

    public function escanearYCompararCuv(Request $request, ValidacionDocumento $validacion): JsonResponse
    {
        set_time_limit(180);

        $this->asegurarAccesoExpediente($request->user(), $validacion);

        if (! $request->hasFile('documento_cuv') && $request->hasFile('documento')) {
            $request->files->set('documento_cuv', $request->file('documento'));
        }

        $diskName = config('filesystems.default', 'r2');
        $disk = Storage::disk($diskName);
        $esReintentoSinArchivo = $request->boolean('reintentar_ia')
            && ! $request->hasFile('documento_cuv')
            && is_string($validacion->ruta_cuv)
            && $validacion->ruta_cuv !== ''
            && $disk->exists($validacion->ruta_cuv);

        $rutaCuvAnterior = $validacion->ruta_cuv;
        $rutaCuvPersistida = $validacion->ruta_cuv;

        if ($esReintentoSinArchivo) {
            $archivoBytes = $disk->get($validacion->ruta_cuv);
            $extensionGuardada = strtolower((string) pathinfo((string) $validacion->ruta_cuv, PATHINFO_EXTENSION));
            $mimeDetectado = $disk->mimeType($validacion->ruta_cuv) ?: '';
            $mimeType = $extensionGuardada === 'pdf'
                || in_array($mimeDetectado, ['application/x-pdf', 'application/octet-stream', ''], true)
                ? 'application/pdf'
                : $mimeDetectado;
        } else {
            $request->validate([
                'documento_cuv' => [
                    'required',
                    'file',
                    'extensions:pdf,jpg,jpeg,png,webp',
                    'mimetypes:application/pdf,application/x-pdf,application/acrobat,applications/vnd.pdf,text/pdf,text/x-pdf,application/octet-stream,image/jpeg,image/png,image/webp',
                    'max:20480',
                ],
            ], [
                'documento_cuv.required' => 'Debes seleccionar un archivo CUV (PDF o imagen).',
                'documento_cuv.file' => 'El archivo CUV subido no es válido.',
                'documento_cuv.extensions' => 'El CUV debe tener extensión .pdf, .jpg, .jpeg, .png o .webp.',
                'documento_cuv.mimetypes' => 'El formato del archivo CUV no es admitido. Sube un PDF o una imagen JPG, PNG o WEBP.',
                'documento_cuv.max' => 'El archivo CUV no debe superar los 20 MB.',
            ]);

            $archivo = $request->file('documento_cuv');
            $extensionOriginal = strtolower((string) $archivo->getClientOriginalExtension());
            $mimeDetectado = strtolower((string) ($archivo->getMimeType() ?? ''));
            $mimeType = match (true) {
                $extensionOriginal === 'pdf' => 'application/pdf',
                in_array($extensionOriginal, ['jpg', 'jpeg'], true) => 'image/jpeg',
                $extensionOriginal === 'png' => 'image/png',
                $extensionOriginal === 'webp' => 'image/webp',
                in_array($mimeDetectado, ['application/x-pdf', 'application/acrobat', 'applications/vnd.pdf', 'text/pdf', 'text/x-pdf', 'application/octet-stream', ''], true) => 'application/pdf',
                default => $mimeDetectado,
            };
            $archivoBytes = file_get_contents($archivo->getRealPath());

            if (! is_string($archivoBytes)) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se pudo leer el documento CUV subido. Vuelve a seleccionarlo e inténtalo otra vez.',
                ], 422);
            }

            // 0. Persistir inmediatamente el archivo CUV en almacenamiento privado y en BD ANTES de consultar a la IA
            // Se conserva explícitamente la extensión original (evita .bin si finfo detectó application/octet-stream en un PDF)
            $nombreArchivoCuv = bin2hex(random_bytes(20)).'.'.($extensionOriginal !== '' ? $extensionOriginal : 'pdf');
            $rutaCuvNueva = $archivo->storeAs("validacion-documentos/{$validacion->id}/cuv", $nombreArchivoCuv, $diskName);
            if (! is_string($rutaCuvNueva)) {
                return response()->json([
                    'success' => false,
                    'message' => 'No se pudo guardar el CUV para revisión. Inténtalo nuevamente.',
                ], 500);
            }

            try {
                DB::transaction(function () use ($validacion, $rutaCuvNueva): void {
                    $validacionBloqueada = ValidacionDocumento::query()
                        ->whereKey($validacion->getKey())
                        ->lockForUpdate()
                        ->firstOrFail();

                    $validacionBloqueada->update([
                        'ruta_cuv' => $rutaCuvNueva,
                    ]);
                });
            } catch (Throwable $exception) {
                $disk->delete($rutaCuvNueva);
                throw $exception;
            }

            if ($rutaCuvAnterior !== null
                && $rutaCuvAnterior !== $rutaCuvNueva
                && ! $disk->delete($rutaCuvAnterior)) {
                Log::warning('A replaced CUV could not be removed after saving a new CUV.', [
                    'validacion_id' => $validacion->id,
                    'file_path' => $rutaCuvAnterior,
                ]);
            }

            $validacion->ruta_cuv = $rutaCuvNueva;
            $rutaCuvPersistida = $rutaCuvNueva;
        }

        $responderFallbackIa = static function (string $detalleTecnico) use ($validacion, $rutaCuvPersistida): JsonResponse {
            $mensajeContingencia = 'El archivo del CUV se guardó correctamente, pero el escáner automático con IA no está disponible en este momento. Puedes continuar y aprobar o rechazar la solicitud revisando el archivo manualmente (o reintentar el escaneo IA más tarde).';

            DB::transaction(function () use ($validacion, $mensajeContingencia, $detalleTecnico): void {
                $validacionBloqueada = ValidacionDocumento::query()
                    ->whereKey($validacion->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $resumenAuditoria = is_array($validacionBloqueada->resumen_auditoria)
                    ? $validacionBloqueada->resumen_auditoria
                    : [];
                $cuvPrevio = is_array($resumenAuditoria['cuv'] ?? null) ? $resumenAuditoria['cuv'] : [];
                $resumenAuditoria['cuv'] = array_merge($cuvPrevio, [
                    'ia_disponible' => false,
                    'mensaje_ia' => $mensajeContingencia,
                    'detalle_ia' => $detalleTecnico,
                    'intentado_en' => now()->toIso8601String(),
                ]);

                $validacionBloqueada->update([
                    'resumen_auditoria' => $resumenAuditoria,
                ]);
            });

            return response()->json([
                'success' => true,
                'ok' => true,
                'ia_disponible' => false,
                'cuv_ia_disponible' => false,
                'validacion_id' => $validacion->id,
                'ruta_cuv' => $rutaCuvPersistida,
                'cuv_url' => route('validacion-documentos.cuv', $validacion),
                'mensaje_ia' => $mensajeContingencia,
                'detalle_ia' => $detalleTecnico,
            ]);
        };

        // 1. Procesamiento de imagen sin perder nitidez en letras pequeñas
        $base64Data = null;
        if (is_string($mimeType) && str_starts_with($mimeType, 'image/') && function_exists('imagecreatefromstring')) {
            $imgRaw = @imagecreatefromstring($archivoBytes);
            if ($imgRaw !== false) {
                $ancho = imagesx($imgRaw);
                $alto = imagesy($imgRaw);
                $maxDim = 2200;

                if ($ancho > $maxDim || $alto > $maxDim) {
                    $ratio = min($maxDim / $ancho, $maxDim / $alto);
                    $nuevoAncho = (int) round($ancho * $ratio);
                    $nuevoAlto = (int) round($alto * $ratio);
                    $imgResized = @imagescale($imgRaw, $nuevoAncho, $nuevoAlto);
                    if ($imgResized !== false) {
                        imagedestroy($imgRaw);
                        $imgRaw = $imgResized;
                    }
                }

                ob_start();
                imagejpeg($imgRaw, null, 92);
                $jpegNitido = ob_get_clean();
                imagedestroy($imgRaw);

                if ($jpegNitido) {
                    $base64Data = base64_encode($jpegNitido);
                    $mimeType = 'image/jpeg';
                }
            }
        }

        if (! $base64Data) {
            $base64Data = base64_encode($archivoBytes);
        }

        $apiKey = config('services.gemini.api_key');
        if (! is_string($apiKey) || trim($apiKey) === '') {
            Log::warning('Gemini CUV OCR skipped because GEMINI_API_KEY is missing.', [
                'validacion_id' => $validacion->id,
            ]);

            return $responderFallbackIa('Gemini no está configurado (GEMINI_API_KEY vacío).');
        }

        $prompt = 'Analiza este Certificado Único Vehicular (CUV) emitido por la Agencia Nacional de Tránsito de Ecuador. '
            .'Extrae solo los datos que sean visibles; no inventes ni deduzcas valores. '
            .'FORMATO ESTRICTO DE PLACA ECUATORIANA: La placa consta de 3 LETRAS iniciales (posiciones 1, 2 y 3) seguidas de 3 o 4 NÚMEROS (posiciones 4 en adelante). '
            .'Si detectas una forma circular en cualquiera de las 3 primeras posiciones, SIEMPRE es la letra "O" (nunca el número "0"). '
            .'Si detectas una forma circular a partir de la 4.ª posición en adelante, SIEMPRE es el número "0" (nunca la letra "O"). '
            .'Devuelve únicamente un objeto JSON con estas claves exactas: '
            .'{"numero_cuv": "", "placa": "", "lugar_matricula": "", "lugar_emision_cuv": "", "chasis": "", "motor": "", "marca": "", "modelo": "", "anio": "", "anio_expedicion": "", "fecha_emision": "", "fecha_caduca": "", "ultima_fecha_revision": "", "lugar_revision": "", "color": "", "clase": "", "tipo_vehiculo": "", "servicio": "", "cilindraje": "", "pais": "", "combustible": "", "propietario": "", "cedula_propietario": "", "gravamenes_vigentes": "", "tiene_gravamenes": false, "detalle_gravamenes": [], "bloqueos_vigentes": "", "tiene_bloqueos": false, "detalle_bloqueos": [], "cantidad_propietarios": 0, "tiene_mas_de_un_dueno": false, "historia_dominio": [{"desde": "", "hasta": "", "documento_identidad": "", "nombre": "", "institucion": ""}]}. '
            .'REGLA PARA "lugar_matricula": Busca la tabla titulada ".:Historia de Cambios:." (o el historial de matriculación en la parte inferior/reverso del documento). Ubica la fila más reciente cuyo TIPO contenga "MATRICULACION" (ej. "MATRICULACION ANUAL PARA VEHICULOS") y lee la última columna llamada "INSTITUCIÓN" (por ejemplo: "DTM-DIRECCIÓN DE TRÁNSITO TRANSPORTE Y MOVILIDAD DE AMBATO", "AMT - AGENCIA METROPOLITANA DE TRÁNSITO DE QUITO", "ATM - AUTORIDAD DE TRÁNSITO MUNICIPAL DE GUAYAQUIL", etc.). Extrae únicamente el nombre del cantón o ciudad final de esa institución en mayúsculas (ej. "AMBATO", "QUITO", "GUAYAQUIL", "CUENCA"). Si no está en Historia de Cambios, búcalo en el encabezado o sello de la agencia de tránsito. '
            .'REGLA PARA "lugar_emision_cuv": Extrae la ciudad o agencia donde se emitió/generó el certificado CUV (suele aparecer junto a la fecha de emisión del certificado o pie de firma), como dato informativo. '
            .'En "anio" indica el "Año de Modelo", en "anio_expedicion" el "Último Año Autorizado", en "fecha_emision" la fecha de "Última Matrícula", en "fecha_caduca" la "Fecha Vigencia Matrícula", en "ultima_fecha_revision" la fecha de "Última Revisión" y en "lugar_revision" el "Lugar de Última Revisión". '
            .'En "cedula_propietario" extrae el número de "Documento de Identidad" de DATOS DEL PROPIETARIO (sin el prefijo "CED - "). '
            .'En "gravamenes_vigentes" y "bloqueos_vigentes" copia el texto exacto de "Información de Gravámenes Vigentes" e "Información de Bloqueos Vigentes"; pon "tiene_gravamenes" o "tiene_bloqueos" en true únicamente si existen gravámenes o bloqueos activos (false si dice "NO TIENE REGISTRADOS"). '
            .'En "historia_dominio" extrae todas las filas de la tabla ".:Historia de Dominio:.", coloca en "cantidad_propietarios" el número total de dueños registrados en esa tabla y pon "tiene_mas_de_un_dueno" en true si hay más de 1 dueño. '
            .'Si un dato no es legible o no aparece, usa una cadena vacía (o arreglo vacío).';

        $model = config('services.gemini.model', 'gemini-3.5-flash-lite');

        try {
            $responseIA = Http::acceptJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->connectTimeout(10)
                ->timeout(60)
                ->retry(
                    [1000],
                    0,
                    fn (Throwable $exception): bool => $exception instanceof RequestException
                        && $exception->response->status() === 503,
                    false,
                )
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                    'contents' => [
                        [
                            'parts' => [
                                ['text' => $prompt],
                                [
                                    'inline_data' => [
                                        'mime_type' => $mimeType,
                                        'data' => $base64Data,
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                    ],
                ]);
        } catch (ConnectionException $exception) {
            Log::warning('Gemini CUV OCR request could not connect.', [
                'validacion_id' => $validacion->id,
                'exception' => $exception->getMessage(),
            ]);

            return $responderFallbackIa('No se pudo conectar con Gemini.');
        } catch (Throwable $exception) {
            Log::warning('Gemini CUV OCR request threw an unexpected error.', [
                'validacion_id' => $validacion->id,
                'exception' => $exception->getMessage(),
            ]);

            return $responderFallbackIa('Error inesperado al consultar Gemini.');
        }

        if (! $responseIA->successful()) {
            $httpStatus = $responseIA->status();
            $providerStatus = $responseIA->json('error.status');

            Log::warning('Gemini CUV OCR request failed.', [
                'validacion_id' => $validacion->id,
                'http_status' => $httpStatus,
                'provider_status' => is_string($providerStatus) ? $providerStatus : null,
            ]);

            if (in_array($httpStatus, [401, 403], true)
                || in_array($providerStatus, ['UNAUTHENTICATED', 'PERMISSION_DENIED', 'API_KEY_INVALID'], true)) {
                $message = 'Gemini rechazó la clave o sus permisos.';
            } elseif ($httpStatus === 429 || $providerStatus === 'RESOURCE_EXHAUSTED') {
                $message = 'Se alcanzó la cuota o el límite de solicitudes de Gemini.';
            } elseif ($httpStatus === 404) {
                $message = 'No se encontró el modelo de Gemini configurado.';
            } elseif ($httpStatus === 503) {
                $message = 'Gemini está temporalmente no disponible (HTTP 503).';
            } elseif ($httpStatus === 400) {
                $message = 'Gemini rechazó el archivo o la solicitud.';
            } else {
                $message = "Gemini no pudo procesar el CUV (HTTP {$httpStatus}).";
            }

            return $responderFallbackIa($message);
        }

        $textoIA = $responseIA->json('candidates.0.content.parts.0.text');
        $datosCuv = is_string($textoIA) ? json_decode($textoIA, true) : null;

        if (! is_array($datosCuv) || empty($datosCuv['placa'])) {
            return $responderFallbackIa('La IA no logró identificar una placa legible en el CUV subido.');
        }

        // Limpieza de placa ecuatoriana extraída del CUV
        $placaCuv = strtoupper(preg_replace('/[^A-Z0-9]/', '', trim((string) $datosCuv['placa'])));
        if (strlen($placaCuv) >= 6) {
            $letras = strtr(substr($placaCuv, 0, 3), ['0' => 'O', '1' => 'I', '8' => 'B', '5' => 'S']);
            $numeros = strtr(substr($placaCuv, 3), ['O' => '0', 'I' => '1', 'B' => '8', 'S' => '5']);
            $placaCuv = $letras.$numeros;
        }
        if (preg_match('/^([A-Z]{3})(\d{3})$/', $placaCuv, $partes)) {
            $placaCuv = $partes[1].'0'.$partes[2];
        }

        if (! preg_match('/^[A-Z0-9]{6,10}$/D', $placaCuv)) {
            return $responderFallbackIa('La IA devolvió una placa con formato no válido en el CUV.');
        }

        $datosCuv['placa'] = $placaCuv;
        $normalizadorOcr = app(GeminiMatriculaOcrService::class);
        if (isset($datosCuv['lugar_matricula']) && is_string($datosCuv['lugar_matricula'])) {
            $datosCuv['lugar_matricula'] = $normalizadorOcr->normalizarLugarMatricula($datosCuv['lugar_matricula']);
        }
        $datosMatricula = is_array($validacion->datos_documento) ? $validacion->datos_documento : [];
        if (empty($datosMatricula['placa'])) {
            $datosMatricula['placa'] = $validacion->placa;
        }
        if (empty($datosMatricula['lugar_matricula']) && is_string($validacion->lugar_matricula) && trim($validacion->lugar_matricula) !== '') {
            $datosMatricula['lugar_matricula'] = $validacion->lugar_matricula;
        }
        if (isset($datosMatricula['lugar_matricula']) && is_string($datosMatricula['lugar_matricula']) && trim($datosMatricula['lugar_matricula']) !== '') {
            $datosMatricula['lugar_matricula'] = $normalizadorOcr->normalizarLugarMatricula($datosMatricula['lugar_matricula']);
        }
        $datosIngreso = is_array($validacion->datos_ingreso) ? $validacion->datos_ingreso : [];

        $normalizar = fn (mixed $valor): string => strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) $valor) ?? '');
        $normalizarIdentificacion = static function (mixed $valor) use ($normalizar): string {
            $texto = trim((string) $valor);
            if ($texto === '') {
                return '';
            }

            $sinPrefijo = preg_replace('/^\s*(?:CED(?:ULA)?|RUC|PAS(?:APORTE)?)\s*[-:.\s]*/iu', '', $texto) ?? $texto;
            $soloDigitos = preg_replace('/\D+/', '', $sinPrefijo) ?? '';
            if (preg_match('/^(\d{10})001$/', $soloDigitos, $partesCedula)) {
                $soloDigitos = $partesCedula[1];
            }

            return strlen($soloDigitos) >= 9 ? $soloDigitos : $normalizar($sinPrefijo);
        };
        $normalizarTextoSinTildes = static fn (string $txt): string => trim(
            preg_replace('/\s+/', ' ', preg_replace('/[^A-Z0-9\s]/', ' ', strtr(mb_strtoupper($txt, 'UTF-8'), [
                'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
            ])) ?? '') ?? ''
        );
        $normalizarFecha = function (string $fecha): ?string {
            $fecha = trim($fecha);

            if (preg_match('/^(\d{1,2})[-\/.\s]([A-Za-zÁÉÍÓÚÜÑ]{3,})[-\/.\s](\d{4})(?:[T\s].*)?$/u', $fecha, $partes)) {
                $meses = [
                    'ENE' => 1, 'ENERO' => 1, 'JAN' => 1, 'JANUARY' => 1,
                    'FEB' => 2, 'FEBRERO' => 2, 'FEBRUARY' => 2,
                    'MAR' => 3, 'MARZO' => 3, 'MARCH' => 3,
                    'ABR' => 4, 'ABRIL' => 4, 'APR' => 4, 'APRIL' => 4,
                    'MAY' => 5, 'MAYO' => 5,
                    'JUN' => 6, 'JUNIO' => 6, 'JUNE' => 6,
                    'JUL' => 7, 'JULIO' => 7, 'JULY' => 7,
                    'AGO' => 8, 'AGOSTO' => 8, 'AUG' => 8, 'AUGUST' => 8,
                    'SEP' => 9, 'SEPT' => 9, 'SET' => 9, 'SEPTIEMBRE' => 9, 'SEPTEMBER' => 9,
                    'OCT' => 10, 'OCTUBRE' => 10, 'OCTOBER' => 10,
                    'NOV' => 11, 'NOVIEMBRE' => 11, 'NOVEMBER' => 11,
                    'DIC' => 12, 'DICIEMBRE' => 12, 'DEC' => 12, 'DECEMBER' => 12,
                ];
                $mes = $meses[mb_strtoupper(rtrim($partes[2], '.'), 'UTF-8')] ?? 0;
                $dia = (int) $partes[1];
                $anio = (int) $partes[3];
            } elseif (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})(?:[T\s].*)?$/', $fecha, $partes)) {
                [$dia, $mes, $anio] = [(int) $partes[1], (int) $partes[2], (int) $partes[3]];
            } elseif (preg_match('/^(\d{4})[\/.-](\d{1,2})[\/.-](\d{1,2})(?:[T\s].*)?$/', $fecha, $partes)) {
                [$anio, $mes, $dia] = [(int) $partes[1], (int) $partes[2], (int) $partes[3]];
            } else {
                return null;
            }

            return checkdate($mes, $dia, $anio) ? sprintf('%04d-%02d-%02d', $anio, $mes, $dia) : null;
        };

        $camposComparar = [
            'placa' => ['campo' => 'Placa', 'documento' => 'placa', 'cuv' => 'placa', 'origen' => 'matricula'],
            'propietario' => ['campo' => 'Propietario Actual', 'documento' => 'propietario', 'cuv' => 'propietario', 'origen' => 'matricula'],
            'cedula_propietario' => ['campo' => 'Cédula / RUC del Propietario', 'documento' => 'cedula_propietario', 'cuv' => 'cedula_propietario', 'origen' => 'matricula'],
            'chasis' => ['campo' => 'Chasis (VIN)', 'documento' => 'chasis', 'cuv' => 'chasis', 'origen' => 'matricula'],
            'motor' => ['campo' => 'Número de Motor', 'documento' => 'motor', 'cuv' => 'motor', 'origen' => 'matricula'],
            'marca' => ['campo' => 'Marca', 'documento' => 'marca', 'cuv' => 'marca', 'origen' => 'matricula'],
            'modelo' => ['campo' => 'Modelo', 'documento' => 'modelo', 'cuv' => 'modelo', 'origen' => 'matricula'],
            'anio' => ['campo' => 'Año de Fabricación', 'documento' => 'anio', 'cuv' => 'anio', 'origen' => 'matricula'],
            'fecha_emision' => ['campo' => 'Fecha de emisión / Última matrícula', 'documento' => 'fecha_emision', 'cuv' => 'fecha_emision', 'origen' => 'matricula'],
            'fecha_caduca' => ['campo' => 'Fecha de caducidad / Vigencia matrícula', 'documento' => 'fecha_caduca', 'cuv' => 'fecha_caduca', 'origen' => 'matricula'],
            'lugar_matricula' => ['campo' => 'Lugar de Matriculación', 'documento' => 'lugar_matricula', 'cuv' => 'lugar_matricula', 'origen' => 'matricula'],
            'color' => ['campo' => 'Color Principal', 'documento' => 'color', 'cuv' => 'color', 'origen' => 'matricula'],
            'clase' => ['campo' => 'Clase de Vehículo', 'documento' => 'clase', 'cuv' => 'clase', 'origen' => 'matricula'],
            'servicio' => ['campo' => 'Tipo de Servicio', 'documento' => 'servicio', 'cuv' => 'servicio', 'origen' => 'matricula'],
            'ultima_fecha_revision' => [
                'campo' => 'Última fecha de revisión (Formulario de ingreso)',
                'documento' => 'ultima_fecha_revision',
                'cuv' => 'ultima_fecha_revision',
                'origen' => 'formulario_ingreso',
            ],
            'lugar_revision' => [
                'campo' => 'Lugar de última revisión (Formulario de ingreso)',
                'documento' => 'lugar_revision',
                'cuv' => 'lugar_revision',
                'origen' => 'formulario_ingreso',
            ],
        ];

        $camposFecha = ['fecha_emision', 'fecha_caduca', 'ultima_fecha_revision'];
        $camposCriticos = ['chasis', 'motor', 'placa', 'propietario', 'cedula_propietario', 'ultima_fecha_revision', 'lugar_revision'];
        $comparacion = [];
        $alertasCriticas = 0;
        $anioExpedicionMatricula = $normalizar($datosMatricula['anio_expedicion'] ?? '');
        $anioExpedicionCuv = $normalizar($datosCuv['anio_expedicion'] ?? '');

        foreach ($camposComparar as $clave => $configuracionCampo) {
            $esFormularioIngreso = ($configuracionCampo['origen'] ?? 'matricula') === 'formulario_ingreso';
            $fuenteBase = $esFormularioIngreso ? $datosIngreso : $datosMatricula;
            $valDoc = trim((string) ($fuenteBase[$configuracionCampo['documento']] ?? ''));
            $valCuv = trim((string) ($datosCuv[$configuracionCampo['cuv']] ?? ''));
            $normDoc = $clave === 'cedula_propietario' ? $normalizarIdentificacion($valDoc) : $normalizar($valDoc);
            $normCuv = $clave === 'cedula_propietario' ? $normalizarIdentificacion($valCuv) : $normalizar($valCuv);

            if ($clave === 'placa' && strlen($normDoc) >= 6) {
                if (preg_match('/^([A-Z]{3})(\d{3})$/', $normDoc, $partesDoc)) {
                    $normDoc = $partesDoc[1].'0'.$partesDoc[2];
                }
            }

            $coincide = false;
            $estado = 'no_verificable';
            $nota = '';

            if ($normDoc === '' || $normCuv === '') {
                $nota = $normDoc === ''
                    ? ($esFormularioIngreso
                        ? 'Dato no enviado por el usuario en el formulario de ingreso.'
                        : 'Dato no legible en la matrícula.')
                    : 'Dato no legible en el CUV.';
            } elseif (in_array($clave, $camposFecha, true)) {
                $fechaDocumento = $normalizarFecha($valDoc);
                $fechaCuv = $normalizarFecha($valCuv);

                if ($fechaDocumento === null || $fechaCuv === null) {
                    $nota = 'No se pudo interpretar una de las fechas; confirma el formato en los documentos.';
                } elseif ($fechaDocumento === $fechaCuv) {
                    $coincide = true;
                    $estado = 'coincide';
                } else {
                    $estado = 'diferente';
                    $nota = $clave === 'ultima_fecha_revision'
                        ? 'La fecha de revisión enviada en el formulario no coincide con la Última Revisión del CUV.'
                        : 'La fecha de la matrícula no coincide con la fecha del CUV.';
                }
            } elseif (in_array($clave, ['lugar_revision', 'lugar_matricula'], true)) {
                $lugarBaseLimpio = $normalizarTextoSinTildes($valDoc);
                $lugarCuvLimpio = $normalizarTextoSinTildes($valCuv);
                $compactoBase = str_replace(' ', '', $lugarBaseLimpio);
                $compactoCuv = str_replace(' ', '', $lugarCuvLimpio);

                if ($compactoBase === $compactoCuv
                    || (min(strlen($compactoBase), strlen($compactoCuv)) >= 4
                        && (str_contains($compactoCuv, $compactoBase) || str_contains($compactoBase, $compactoCuv)))) {
                    $coincide = true;
                    $estado = 'coincide';
                } else {
                    $stopWordsLugar = ['GAD', 'DE', 'DEL', 'LA', 'EL', 'LOS', 'LAS', 'CENTRO', 'REVISION', 'TECNICA', 'VEHICULAR', 'MUNICIPAL', 'CANTON', 'PROVINCIA', 'EMPRESA', 'PUBLICA', 'TRANSITO', 'MOVILIDAD', 'AGENCIA', 'MATRICULACION', 'ANT', 'AMT', 'ATM', 'CTE'];
                    $extraerPalabrasLugar = static fn (string $txt): array => array_values(array_filter(
                        explode(' ', $txt),
                        static fn (string $w): bool => strlen($w) >= 3 && ! in_array($w, $stopWordsLugar, true),
                    ));
                    $palabrasBase = $extraerPalabrasLugar($lugarBaseLimpio);
                    $palabrasCuv = $extraerPalabrasLugar($lugarCuvLimpio);
                    $interseccionLugar = count(array_intersect($palabrasBase, $palabrasCuv));
                    $minPalabrasLugar = min(count($palabrasBase), count($palabrasCuv));

                    if ($minPalabrasLugar > 0 && $interseccionLugar === $minPalabrasLugar) {
                        $coincide = true;
                        $estado = 'coincide';
                    } elseif ($interseccionLugar >= 1) {
                        $estado = 'casi_coincide';
                        $nota = $clave === 'lugar_matricula'
                            ? 'Coincidencia parcial en el lugar de matriculación. Confirma el cantón/ciudad en el CUV.'
                            : 'Coincidencia parcial en el lugar de revisión. Confirma la localidad en el CUV.';
                    } else {
                        $estado = 'diferente';
                        $nota = $clave === 'lugar_matricula'
                            ? 'El lugar de matriculación de la matrícula física no coincide con el registrado en el CUV.'
                            : 'El lugar de revisión enviado en el formulario no coincide con el Lugar de Última Revisión del CUV.';
                    }
                }
            } elseif ($normDoc === $normCuv) {
                $coincide = true;
                $estado = 'coincide';
            } elseif ($clave === 'propietario') {
                $limpiarPalabras = fn (string $txt): array => array_values(array_filter(
                    explode(' ', preg_replace('/[^A-Z\s]/', '', strtr(mb_strtoupper($txt, 'UTF-8'), [
                        'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
                    ])) ?? ''),
                    fn (string $w): bool => strlen($w) >= 2
                ));

                $palabrasDoc = $limpiarPalabras($valDoc);
                $palabrasCuv = $limpiarPalabras($valCuv);
                $coincidencias = count(array_intersect($palabrasDoc, $palabrasCuv));
                $minimoEsperado = min(count($palabrasDoc), count($palabrasCuv));

                if ($minimoEsperado > 0 && ($coincidencias >= 2 || $coincidencias === $minimoEsperado)) {
                    $coincide = true;
                    $estado = 'coincide';
                } elseif ($coincidencias === 1) {
                    $estado = 'casi_coincide';
                    $nota = 'Coincidencia parcial en el nombre del propietario. Verifica en ambos documentos.';
                } else {
                    $estado = 'diferente';
                    $nota = 'El propietario de la matrícula no coincide con el propietario del CUV.';
                }
            } elseif (in_array($clave, ['modelo', 'servicio', 'clase', 'color'], true)) {
                $limpioDoc = str_replace('USO', '', $normDoc);
                $limpioCuv = str_replace('USO', '', $normCuv);
                $longitudMinima = min(strlen($limpioDoc), strlen($limpioCuv));

                if ($longitudMinima >= 3
                    && ($limpioDoc === $limpioCuv || str_contains($limpioCuv, $limpioDoc) || str_contains($limpioDoc, $limpioCuv))) {
                    $coincide = true;
                    $estado = 'coincide';
                } else {
                    $estado = 'diferente';
                }
            } elseif (in_array($clave, ['chasis', 'motor'], true)
                && min(strlen($normDoc), strlen($normCuv)) >= 6
                && levenshtein($normDoc, $normCuv) <= 2) {
                $estado = 'casi_coincide';
                $nota = 'Posible diferencia de lectura OCR. Confirma los caracteres en la matrícula y el CUV.';
            } elseif ($clave === 'anio'
                && ($normDoc === $anioExpedicionMatricula || $normCuv === $anioExpedicionCuv)) {
                $nota = 'El año leído coincide con la emisión; no confirma el año de fabricación.';
            } else {
                $estado = 'diferente';
            }

            if (in_array($clave, $camposCriticos, true) && in_array($estado, ['diferente', 'casi_coincide'], true)) {
                $alertasCriticas++;
            }

            $etiquetaVacia = $esFormularioIngreso ? 'No enviado en formulario' : 'No detectado';

            $comparacion[] = [
                'campo' => $configuracionCampo['campo'],
                'clave' => $clave,
                'origen' => $configuracionCampo['origen'],
                'documento' => $valDoc ?: $etiquetaVacia,
                'cuv' => $valCuv ?: 'No detectado',
                'sistema_web' => $valCuv ?: 'No detectado',
                'coincide' => $coincide,
                'estado' => $estado,
                'nota' => $nota,
                'critico' => in_array($clave, $camposCriticos, true),
            ];
        }

        // Evaluación de alertas legales y de dominio del CUV (Bloqueos, Gravámenes y Cantidad de Dueños)
        $esSinRegistro = static function (string $texto) use ($normalizarTextoSinTildes): bool {
            $limpio = $normalizarTextoSinTildes($texto);

            return $limpio === ''
                || str_contains($limpio, 'NO TIENE REGISTRADO')
                || str_contains($limpio, 'NO REGISTRA')
                || str_contains($limpio, 'SIN REGISTRO')
                || str_contains($limpio, 'SIN GRAVAMEN')
                || str_contains($limpio, 'SIN BLOQUEO')
                || in_array($limpio, ['NO', 'NINGUNO', 'NINGUNA', 'N A', 'NA'], true);
        };

        $evaluarEstadoRestriccion = static function (
            mixed $textoRaw,
            mixed $flagRaw,
            mixed $detalleRaw,
            string $nombreRestriccion,
        ) use ($esSinRegistro): array {
            $texto = is_scalar($textoRaw) ? trim((string) $textoRaw) : '';
            $detalles = [];

            if (is_array($detalleRaw)) {
                foreach ($detalleRaw as $item) {
                    $linea = is_scalar($item)
                        ? trim((string) $item)
                        : (is_array($item) ? trim(implode(' · ', array_filter(array_map(
                            static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '',
                            $item,
                        )))) : '');

                    if ($linea !== '' && ! $esSinRegistro($linea)) {
                        $detalles[] = $linea;
                    }
                }
            }

            $textoIndicaSinRegistro = $texto !== '' && $esSinRegistro($texto);
            $tieneRestriccion = count($detalles) > 0
                || ($texto !== '' && ! $textoIndicaSinRegistro)
                || ($flagRaw === true && ! $textoIndicaSinRegistro);

            if ($tieneRestriccion && $detalles === [] && $texto !== '') {
                $detalles[] = $texto;
            }

            return [
                'tiene' => $tieneRestriccion,
                'estado_texto' => $texto !== ''
                    ? $texto
                    : ($tieneRestriccion ? "CON {$nombreRestriccion} VIGENTES" : 'NO TIENE REGISTRADOS.'),
                'detalle' => $detalles,
                'mensaje' => $tieneRestriccion
                    ? "¡Alerta! El CUV registra {$nombreRestriccion} vigentes sobre el vehículo."
                    : "Sin {$nombreRestriccion} vigentes registrados en el CUV.",
            ];
        };

        $alertaGravamenes = $evaluarEstadoRestriccion(
            $datosCuv['gravamenes_vigentes'] ?? null,
            $datosCuv['tiene_gravamenes'] ?? false,
            $datosCuv['detalle_gravamenes'] ?? [],
            'gravámenes',
        );
        $alertaBloqueos = $evaluarEstadoRestriccion(
            $datosCuv['bloqueos_vigentes'] ?? null,
            $datosCuv['tiene_bloqueos'] ?? false,
            $datosCuv['detalle_bloqueos'] ?? [],
            'bloqueos',
        );

        // Historia de Dominio (Propietarios históricos en el CUV)
        $historiaDominioRaw = is_array($datosCuv['historia_dominio'] ?? null) ? $datosCuv['historia_dominio'] : [];
        $historiaDominio = [];

        foreach ($historiaDominioRaw as $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $nombre = trim((string) ($fila['nombre'] ?? $fila['nombre_completo'] ?? ''));
            $docId = trim((string) ($fila['documento_identidad'] ?? $fila['doc_id'] ?? $fila['cedula'] ?? ''));
            $desde = trim((string) ($fila['desde'] ?? ''));
            $hasta = trim((string) ($fila['hasta'] ?? ''));
            $institucion = trim((string) ($fila['institucion'] ?? ''));

            if ($nombre === '' && $docId === '') {
                continue;
            }

            $historiaDominio[] = [
                'desde' => $desde ?: 'No registrado',
                'hasta' => $hasta ?: 'NO REGISTRADO',
                'documento_identidad' => $docId ?: 'S/N',
                'nombre' => $nombre ?: 'No visible',
                'institucion' => $institucion ?: 'No registrada',
            ];
        }

        $cantidadPropietariosReportada = is_numeric($datosCuv['cantidad_propietarios'] ?? null)
            ? max(0, (int) $datosCuv['cantidad_propietarios'])
            : 0;
        $cantidadPropietarios = max($cantidadPropietariosReportada, count($historiaDominio));
        if ($cantidadPropietarios === 0 && ! empty($datosCuv['propietario'])) {
            $cantidadPropietarios = 1;
        }

        $tieneMasDeUnDueno = $cantidadPropietarios > 1
            || (($datosCuv['tiene_mas_de_un_dueno'] ?? false) === true && count($historiaDominio) !== 1);

        if ($tieneMasDeUnDueno && $cantidadPropietarios <= 1) {
            $cantidadPropietarios = 2;
        }

        $alertaPropietarios = [
            'tiene_mas_de_un_dueno' => $tieneMasDeUnDueno,
            'cantidad' => $cantidadPropietarios,
            'listado' => $historiaDominio,
            'mensaje' => $tieneMasDeUnDueno
                ? "¡Alerta! El vehículo ha tenido más de un dueño ({$cantidadPropietarios} propietarios registrados en Historia de Dominio)."
                : 'Un solo dueño registrado en la Historia de Dominio del CUV.',
        ];

        $listaAlertasCuv = [];
        if ($alertaBloqueos['tiene']) {
            $alertasCriticas++;
            $listaAlertasCuv[] = $alertaBloqueos['mensaje'];
        }
        if ($alertaGravamenes['tiene']) {
            $alertasCriticas++;
            $listaAlertasCuv[] = $alertaGravamenes['mensaje'];
        }
        if ($alertaPropietarios['tiene_mas_de_un_dueno']) {
            $alertasCriticas++;
            $listaAlertasCuv[] = $alertaPropietarios['mensaje'];
        }

        $alertasCuv = [
            'tiene_alertas' => count($listaAlertasCuv) > 0,
            'mensajes' => $listaAlertasCuv,
            'bloqueos' => $alertaBloqueos,
            'gravamenes' => $alertaGravamenes,
            'propietarios' => $alertaPropietarios,
        ];

        $lugarMatriculaCuv = trim((string) ($datosCuv['lugar_matricula'] ?? '')) ?: null;
        $lugarEmisionCuv = trim((string) ($datosCuv['lugar_emision_cuv'] ?? '')) ?: null;

        $resumenCuv = [
            'ia_disponible' => true,
            'alertas_criticas' => $alertasCriticas,
            'alertas_cuv' => $alertasCuv,
            'datos_cuv' => $datosCuv,
            'lugar_matricula_cuv' => $lugarMatriculaCuv,
            'lugar_emision_cuv' => $lugarEmisionCuv,
            'comparacion' => $comparacion,
            'propietario_comparacion' => [
                'nombre_matricula' => $datosMatricula['propietario'] ?? 'No visible',
                'cedula_matricula' => $datosMatricula['cedula_propietario'] ?? 'No visible',
                'nombre_cuv' => $datosCuv['propietario'] ?? 'No visible',
                'cedula_cuv' => $datosCuv['cedula_propietario'] ?? 'No visible',
            ],
            'escaneado_en' => now()->toIso8601String(),
        ];

        DB::transaction(function () use ($validacion, $rutaCuvPersistida, $resumenCuv, $lugarMatriculaCuv, $lugarEmisionCuv): void {
            $validacionBloqueada = ValidacionDocumento::query()
                ->whereKey($validacion->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $resumenAuditoria = is_array($validacionBloqueada->resumen_auditoria)
                ? $validacionBloqueada->resumen_auditoria
                : [];
            $resumenAuditoria['cuv'] = $resumenCuv;

            $validacionBloqueada->update([
                'ruta_cuv' => $rutaCuvPersistida,
                'lugar_matricula_cuv' => $lugarMatriculaCuv,
                'lugar_emision_cuv' => $lugarEmisionCuv,
                'resumen_auditoria' => $resumenAuditoria,
            ]);
        });

        return response()->json([
            'success' => true,
            'ok' => true,
            'ia_disponible' => true,
            'cuv_ia_disponible' => true,
            'validacion_id' => $validacion->id,
            'alertas_criticas' => $alertasCriticas,
            'alertas_cuv' => $alertasCuv,
            'propietario_comparacion' => $resumenCuv['propietario_comparacion'],
            'datos_matricula' => $datosMatricula,
            'datos_cuv' => $datosCuv,
            'lugar_matricula_cuv' => $lugarMatriculaCuv,
            'lugar_emision_cuv' => $lugarEmisionCuv,
            'comparacion' => $comparacion,
            'cuv_url' => route('validacion-documentos.cuv', $validacion),
        ]);
    }

    public function decidir(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        abort_unless(
            $this->puedeAprobarORechazar($request->user()),
            403,
            'Solo el área de Administración puede aprobar o rechazar documentos.',
        );

        $esEmpresa = $validacion->categoria_ingreso === 'empresa';

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['aprobada', 'rechazada'])],
            'id_tipo_contrato' => [$esEmpresa ? 'nullable' : 'required', 'integer', 'exists:tipo_contrato,id_tipo_contrato'],
            'comentario_revision' => ['nullable', 'string', 'max:2000'],
            'documento_cuv' => [
                'nullable',
                'file',
                'extensions:pdf,jpg,jpeg,png,webp',
                'mimetypes:application/pdf,application/x-pdf,application/acrobat,applications/vnd.pdf,text/pdf,text/x-pdf,application/octet-stream,image/jpeg,image/png,image/webp',
                'max:20480',
            ],
        ]);
        if ($esEmpresa) {
            $validated['id_tipo_contrato'] = $this->resolverTipoContratoCompraVenta()->id_tipo_contrato;
        }
        $documentoCuv = $validated['documento_cuv'] ?? null;
        unset($validated['documento_cuv']);

        $rutaCuvTemporal = $documentoCuv?->store(
            "validacion-documentos/{$validacion->id}/cuv",
            config('filesystems.default', 'r2'),
        );

        if ($documentoCuv !== null && ! is_string($rutaCuvTemporal)) {
            throw ValidationException::withMessages([
                'documento_cuv' => 'No se pudo guardar el CUV. Inténtalo nuevamente.',
            ]);
        }

        $comentario = trim($validated['comentario_revision'] ?? '');
        $rutasImagenesPublicas = [];
        $rutasImagenesTemporales = [];
        $rutaCuvAnterior = $validacion->ruta_cuv;
        $advertenciaNotaria = null;
        $ordenNotariaNumero = null;

        try {
            DB::transaction(function () use (
                $request,
                $validacion,
                $validated,
                $comentario,
                $rutaCuvTemporal,
                &$rutasImagenesPublicas,
                &$rutasImagenesTemporales,
                &$advertenciaNotaria,
                &$ordenNotariaNumero,
            ): void {
                $validacionBloqueada = ValidacionDocumento::query()
                    ->whereKey($validacion->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $validacionBloqueada->estado_revision === 'pendiente',
                    409,
                    'Este expediente ya fue revisado.',
                );

                if ($rutaCuvTemporal !== null) {
                    $validacionBloqueada->update(['ruta_cuv' => $rutaCuvTemporal]);
                }

                $categoriaNormalizada = strtolower(trim((string) ($validacionBloqueada->categoria_ingreso ?? 'particular')));
                if ($categoriaNormalizada === 'particular' && empty($validacionBloqueada->ruta_cuv)) {
                    throw ValidationException::withMessages([
                        'cuv' => 'Para vehículos de categoría Particular es obligatorio subir el CUV antes de aprobar o rechazar la solicitud.',
                    ]);
                }

                $esProveedorBanco = (bool) ($this->resolverProveedorExpediente($validacionBloqueada)?->es_tipo_banco ?? false);
                $rutaMatricula = $validacionBloqueada->ruta_documento;
                $tieneMatriculaFisica = is_string($rutaMatricula)
                    && trim($rutaMatricula) !== ''
                    && (
                        Storage::disk('local')->exists($rutaMatricula)
                        || Storage::disk(config('filesystems.default', 'r2'))->exists($rutaMatricula)
                    );

                if ($categoriaNormalizada === 'empresa' && ! $esProveedorBanco && ! $tieneMatriculaFisica) {
                    throw ValidationException::withMessages([
                        'matricula' => 'Para la categoría Empresa es obligatorio subir la matrícula antes de aprobar o rechazar el expediente.',
                    ]);
                }

                if ($validated['decision'] === 'aprobada') {
                    if ($validacionBloqueada->categoria_ingreso === 'empresa') {
                        $discrepanciaPlaca = $this->evaluarDiscrepanciaPlaca($validacionBloqueada);
                        if ($discrepanciaPlaca['hay_discrepancia']) {
                            throw ValidationException::withMessages([
                                'decision' => $discrepanciaPlaca['mensaje'],
                            ]);
                        }
                    }

                    $this->validarDatosIngresoDesdeExpediente($validacionBloqueada);
                }

                $nuevoEstado = $validated['decision'] === 'aprobada'
                    ? 'pendiente_comprobante'
                    : 'rechazada';

                // Para categoría Empresa: si ya tiene comprobante/pago registrado al momento de aprobar,
                // se ingresa al inventario y pasa directo al Historial de Aprobaciones ('aprobada').
                $empresaConPagoPrevio = $validated['decision'] === 'aprobada'
                    && $validacionBloqueada->categoria_ingreso === 'empresa'
                    && (
                        $validacionBloqueada->ruta_comprobante_pago !== null
                        || $validacionBloqueada->pagos()->exists()
                        || $validacionBloqueada->credito()->exists()
                    );

                $validacionBloqueada->update([
                    'estado_revision' => $empresaConPagoPrevio ? 'aprobada' : $nuevoEstado,
                    'id_tipo_contrato' => (int) $validated['id_tipo_contrato'],
                    'comentario_revision' => $comentario === '' ? null : $comentario,
                    'revisado_por' => $request->user()->id,
                    'revisado_en' => now(),
                ]);

                if ($empresaConPagoPrevio && ! Vehiculo::query()->whereKey($validacionBloqueada->placa)->exists()) {
                    $rutasImagenesTemporales = $this->crearVehiculoDesdeExpediente(
                        $validacionBloqueada,
                        $rutasImagenesPublicas,
                    );

                    $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Ingreso a Alistamiento']);
                    Movimientos_vehiculo::create([
                        'id_vehiculo' => $validacionBloqueada->placa,
                        'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                        'id_usuario' => $request->user()->id,
                        'descripcion' => 'Documentación aprobada (Empresa con pago previo). Vehículo enviado a Alistamiento.',
                        'fecha_movimiento' => now(),
                    ]);
                }

                if ($validated['decision'] === 'aprobada') {
                    $resultadoNotaria = $this->generarOrdenPagoNotariaAlAprobar($validacionBloqueada, $request->user());
                    $advertenciaNotaria = $resultadoNotaria['advertencia'];
                    $ordenNotariaNumero = $resultadoNotaria['orden']?->numero_orden;
                }
            });
        } catch (Throwable $exception) {
            if ($rutasImagenesPublicas !== []
                && ! Storage::disk(config('filesystems.default', 'r2'))->delete($rutasImagenesPublicas)) {
                Log::error('Could not remove vehicle images after a failed review approval.', [
                    'validacion_id' => $validacion->id,
                    'image_paths' => $rutasImagenesPublicas,
                ]);
            }

            if ($rutaCuvTemporal !== null && ! Storage::disk(config('filesystems.default', 'r2'))->delete($rutaCuvTemporal)) {
                Log::warning('A newly uploaded CUV could not be removed after a failed review decision.', [
                    'validacion_id' => $validacion->id,
                    'file_path' => $rutaCuvTemporal,
                ]);
            }

            throw $exception;
        }

        if ($rutaCuvTemporal !== null
            && $rutaCuvAnterior !== null
            && $rutaCuvAnterior !== $rutaCuvTemporal
            && ! Storage::disk(config('filesystems.default', 'r2'))->delete($rutaCuvAnterior)) {
            Log::warning('A replaced CUV could not be removed from temporary storage.', [
                'validacion_id' => $validacion->id,
                'file_path' => $rutaCuvAnterior,
            ]);
        }

        if ($rutasImagenesTemporales !== []
            && ! Storage::disk(config('filesystems.default', 'r2'))->delete($rutasImagenesTemporales)) {
            Log::warning('Approved vehicle images could not be removed from temporary storage.', [
                'validacion_id' => $validacion->id,
                'image_paths' => $rutasImagenesTemporales,
            ]);
        }

        $mensaje = $validated['decision'] === 'aprobada'
            ? 'Documento aprobado. Queda pendiente subir el comprobante de pago para ingresar el vehículo al inventario.'
            : 'Documento rechazado.';

        if ($ordenNotariaNumero !== null) {
            $mensaje .= " Se generó automáticamente la orden de pago a notaría {$ordenNotariaNumero}.";
        }

        $respuesta = to_route('validacion-documentos.show', $validacion)->with('success', $mensaje);
        if ($advertenciaNotaria !== null) {
            $respuesta->with('warning', $advertenciaNotaria);
        }

        return $respuesta;
    }

    /**
     * Genera automáticamente una orden de pago pendiente a la notaría asignada al proveedor
     * cuando se aprueba un expediente con tipo de contrato y proveedor configurado.
     * Nunca bloquea la aprobación si falta notaría o tarifa; devuelve una advertencia.
     *
     * @return array{orden: ?OrdenPagoProveedor, advertencia: ?string}
     */
    private function generarOrdenPagoNotariaAlAprobar(ValidacionDocumento $validacion, User $usuario): array
    {
        if (
            ! Schema::hasTable('ordenes_pago_proveedores')
            || ! Schema::hasTable('notaria_tarifas')
            || ! Schema::hasColumn('proveedores', 'notaria_id')
        ) {
            return ['orden' => null, 'advertencia' => null];
        }

        $datosIngreso = is_array($validacion->datos_ingreso) ? $validacion->datos_ingreso : [];
        $idProveedorOrigen = ! empty($datosIngreso['id_proveedor'])
            ? (int) $datosIngreso['id_proveedor']
            : Vehiculo::query()->whereKey($validacion->placa)->value('id_proveedor');

        if (empty($idProveedorOrigen)) {
            return ['orden' => null, 'advertencia' => null];
        }

        $nombreTipoContrato = $validacion->id_tipo_contrato !== null
            ? TipoContrato::query()->whereKey($validacion->id_tipo_contrato)->value('nombre')
            : null;
        $nombreTipoContrato = is_string($nombreTipoContrato) ? trim($nombreTipoContrato) : '';

        if ($nombreTipoContrato === '') {
            return ['orden' => null, 'advertencia' => null];
        }

        $proveedorOrigen = Proveedor::query()
            ->with([
                'notaria.tarifas' => static fn ($q) => $q->where('activo', true),
            ])
            ->find((int) $idProveedorOrigen);

        if ($proveedorOrigen === null) {
            return ['orden' => null, 'advertencia' => null];
        }

        $notaria = $proveedorOrigen->notaria;
        if ($notaria === null) {
            return [
                'orden' => null,
                'advertencia' => "El expediente fue aprobado, pero el proveedor «{$proveedorOrigen->nombre}» no tiene una notaría asignada. Configúrala en Proveedores para generar la orden de pago manualmente.",
            ];
        }

        $normalizar = static fn (string $v): string => trim((string) preg_replace('/\s+/', ' ', Str::lower(Str::ascii($v))));
        $contratoNorm = $normalizar($nombreTipoContrato);

        /** @var ?NotariaTarifa $tarifa */
        $tarifa = $notaria->tarifas->first(
            static fn (NotariaTarifa $t): bool => $normalizar($t->concepto) === $contratoNorm,
        ) ?? $notaria->tarifas->first(
            static function (NotariaTarifa $t) use ($normalizar, $contratoNorm): bool {
                $c = $normalizar($t->concepto);

                return $c !== '' && (str_contains($c, $contratoNorm) || str_contains($contratoNorm, $c));
            },
        );

        $montoOrden = $tarifa !== null ? round((float) $tarifa->monto, 2) : 0.00;
        $concepto = "Notaría — {$nombreTipoContrato}";

        $yaExiste = OrdenPagoProveedor::query()
            ->where('expediente_id', $validacion->id)
            ->where('categoria_pago', OrdenPagoProveedor::CATEGORIA_NOTARIA)
            ->where('concepto', $concepto)
            ->where('estado', '!=', OrdenPagoProveedor::ESTADO_ANULADO)
            ->exists();

        if ($yaExiste) {
            return ['orden' => null, 'advertencia' => null];
        }

        $idProveedorBeneficiario = $notaria->asegurarProveedorIndependiente();

        $observacionOrden = $tarifa !== null
            ? "Generada automáticamente para expediente #{$validacion->id} (Proveedor origen: {$proveedorOrigen->nombre})."
            : "Generada automáticamente en \$0.00 para expediente #{$validacion->id} (sin tarifa fija para «{$nombreTipoContrato}»; pendiente editar monto según factura de notaría).";

        $ahora = now();
        $orden = OrdenPagoProveedor::query()->create([
            'numero_orden' => OrdenPagoProveedor::generarNumeroOrden(),
            'vehiculo_id' => $validacion->placa,
            'expediente_id' => $validacion->id,
            'proveedor_id' => $idProveedorBeneficiario,
            'notaria_id' => $notaria->id,
            'proveedor_origen_id' => $proveedorOrigen->id_proveedor,
            'tipo_contrato' => $nombreTipoContrato,
            'concepto' => $concepto,
            'subtotal' => $montoOrden,
            'iva' => 0,
            'retencion' => 0,
            'categoria_pago' => OrdenPagoProveedor::CATEGORIA_NOTARIA,
            'monto' => $montoOrden,
            'monto_referencia' => $montoOrden,
            'estado' => OrdenPagoProveedor::ESTADO_PENDIENTE,
            'fecha_emision' => $ahora,
            'observaciones' => $observacionOrden,
            'creado_por' => $usuario->id,
        ]);

        // Registrar obligación pendiente (CxP) en Módulo Contable centralizado
        app(ContabilidadService::class)->registrarDesdeModulo([
            'tipo_movimiento' => 'cxp',
            'origen_modulo' => 'Pago a Proveedores',
            'referencia_tabla' => 'ordenes_pago_proveedores',
            'referencia_id' => $orden->id,
            'id_vehiculo' => $orden->vehiculo_id,
            'id_proveedor' => $orden->proveedor_id,
            'aplicar_retencion_proveedor_default' => false,
            'user_id' => $usuario->id,
            'fecha_emision_factura' => $ahora->toDateString(),
            'razon_social_emisor' => $notaria->nombre,
            'total_factura' => (float) $orden->monto,
            'beneficiario' => $notaria->nombre,
            'estado' => 'pendiente',
        ]);

        if (
            is_string($validacion->placa)
            && $validacion->placa !== ''
            && Vehiculo::query()->whereKey($validacion->placa)->exists()
        ) {
            $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Orden de Pago a Notaría']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $validacion->placa,
                'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                'id_usuario' => $usuario->id,
                'descripcion' => sprintf(
                    'Orden de pago automática %s emitida a notaría «%s» por %s ($%s) en expediente #%d.',
                    $orden->numero_orden,
                    $notaria->nombre,
                    $nombreTipoContrato,
                    number_format((float) $orden->monto, 2),
                    $validacion->id,
                ),
                'fecha_movimiento' => $ahora,
            ]);
        }

        $advertenciaSinTarifa = $tarifa === null
            ? "La notaría «{$notaria->nombre}» no tiene tarifa fija para «{$nombreTipoContrato}». Se generó la orden {$orden->numero_orden} con monto \$0.00 para editarla cuando llegue la factura."
            : null;

        return ['orden' => $orden, 'advertencia' => $advertenciaSinTarifa];
    }

    public function comprobante(Request $request, ValidacionDocumento $validacion): StreamedResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);

        $ruta = $validacion->ruta_comprobante_pago;
        abort_unless(is_string($ruta) && $ruta !== '', 404);

        $disk = Storage::disk('local')->exists($ruta)
            ? Storage::disk('local')
            : Storage::disk(config('filesystems.default', 'r2'));

        abort_unless($disk->exists($ruta), 404);

        $extension = pathinfo($ruta, PATHINFO_EXTENSION);
        $nombreDescarga = $extension !== ''
            ? "comprobante-{$validacion->placa}.{$extension}"
            : "comprobante-{$validacion->placa}";

        if ($request->boolean('inline')) {
            return $disk->response($ruta, null, [
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return $disk->download(
            $ruta,
            $nombreDescarga,
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }

    public function subirComprobante(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);
        $this->asegurarChecklistRecepcionCompletadoSiParticular($validacion);

        $categoria = strtolower(trim((string) ($validacion->categoria_ingreso ?? 'particular')));
        $esEmpresaNoLote = $categoria === 'empresa' && $validacion->es_ingreso_lote === false;

        if ($categoria === 'empresa' && ! $esEmpresaNoLote) {
            throw ValidationException::withMessages([
                'documento_comprobante' => 'Los vehículos categoría Empresa ingresados por lote requieren subir la factura para ingresar al inventario.',
            ]);
        }

        $validatedComprobante = $request->validate([
            'documento_comprobante' => ['required', 'file', 'extensions:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'monto' => ['nullable', 'numeric', 'gt:0', 'max:999999999999.99'],
            'fecha_comprobante' => ['nullable', 'date'],
            'nombre_pagador' => ['nullable', 'string', 'max:180'],
            'beneficiario' => ['nullable', 'string', 'max:180'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'banco_comprobante' => ['nullable', 'string', 'max:120'],
            'lectura_manual_forzada' => ['nullable', 'boolean'],
            'datos_ocr_comprobante' => ['nullable', 'string', 'max:4000'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ], [
            'documento_comprobante.required' => 'Debes adjuntar el comprobante de pago (PDF o imagen).',
            'documento_comprobante.extensions' => 'El comprobante de pago debe ser un PDF o imagen (JPG, JPEG, PNG o WebP).',
            'documento_comprobante.max' => 'El comprobante de pago no debe superar los 10 MB.',
            'monto.gt' => 'El monto pagado debe ser mayor a $0.00.',
        ]);

        $discoComprobante = $esEmpresaNoLote ? 'local' : config('filesystems.default', 'r2');
        $rutaComprobante = $request->file('documento_comprobante')->store(
            "validacion-documentos/{$validacion->id}/comprobante",
            $discoComprobante,
        );

        if ($rutaComprobante === false) {
            throw new RuntimeException('No se pudo almacenar el comprobante de pago.');
        }

        $rutaComprobanteAnterior = null;
        $rutasImagenesPublicas = [];
        $rutasImagenesTemporales = [];

        try {
            DB::transaction(function () use (
                $request,
                $validacion,
                $validatedComprobante,
                $rutaComprobante,
                $esEmpresaNoLote,
                &$rutaComprobanteAnterior,
                &$rutasImagenesPublicas,
                &$rutasImagenesTemporales,
            ): void {
                $validacionBloqueada = ValidacionDocumento::query()
                    ->whereKey($validacion->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $estadosPermitidos = $esEmpresaNoLote
                    ? ['pendiente_comprobante', 'aprobada']
                    : ['pendiente_comprobante'];

                abort_unless(
                    in_array($validacionBloqueada->estado_revision, $estadosPermitidos, true),
                    409,
                    'Este expediente no está habilitado para registrar comprobante de pago.',
                );

                $rutaComprobanteAnterior = $validacionBloqueada->ruta_comprobante_pago;
                $tieneFactura = is_string($validacionBloqueada->ruta_factura) && trim($validacionBloqueada->ruta_factura) !== '';
                $ahora = now();

                $datosActualizarExp = [
                    'ruta_comprobante_pago' => $rutaComprobante,
                ];
                if ($esEmpresaNoLote) {
                    $datosActualizarExp['factura_pendiente'] = ! $tieneFactura;
                }
                $validacionBloqueada->update($datosActualizarExp);

                $vehiculoExistente = Vehiculo::query()
                    ->whereKey($validacionBloqueada->placa)
                    ->lockForUpdate()
                    ->first();

                if ($vehiculoExistente !== null) {
                    $cambiosVeh = [
                        'facturado' => true,
                        'fecha_facturacion' => $vehiculoExistente->fecha_facturacion ?? $ahora,
                    ];
                    if ($esEmpresaNoLote) {
                        $cambiosVeh['factura_pendiente'] = ! $tieneFactura;
                        $cambiosVeh['estado_pago_proveedor'] = LoteProveedor::ESTADO_PAGADO;
                    }
                    if ($validacionBloqueada->id_tipo_contrato !== null) {
                        $cambiosVeh['id_tipo_contrato'] = $validacionBloqueada->id_tipo_contrato;
                    }
                    $vehiculoExistente->update($cambiosVeh);

                    if ($validacionBloqueada->ruta_documento !== null || $validacionBloqueada->ruta_cuv !== null) {
                        Documentos_vehiculo::query()->updateOrCreate(
                            ['id_vehiculo' => $vehiculoExistente->id_vehiculo],
                            array_filter([
                                'ruta_matricula' => $validacionBloqueada->ruta_documento,
                                'ruta_cuv' => $validacionBloqueada->ruta_cuv,
                            ], static fn (mixed $v): bool => is_string($v) && $v !== ''),
                        );
                    }
                } else {
                    $rutasImagenesTemporales = $this->crearVehiculoDesdeExpediente(
                        $validacionBloqueada,
                        $rutasImagenesPublicas,
                    );

                    if ($esEmpresaNoLote) {
                        Vehiculo::query()
                            ->whereKey($validacionBloqueada->placa)
                            ->update([
                                'facturado' => true,
                                'fecha_facturacion' => $ahora,
                                'factura_pendiente' => ! $tieneFactura,
                                'estado_pago_proveedor' => LoteProveedor::ESTADO_PAGADO,
                            ]);
                    }
                }

                if ($esEmpresaNoLote) {
                    $datosIngresoExp = is_array($validacionBloqueada->datos_ingreso) ? $validacionBloqueada->datos_ingreso : [];
                    $idProveedorExp = isset($datosIngresoExp['id_proveedor']) && is_numeric($datosIngresoExp['id_proveedor'])
                        ? (int) $datosIngresoExp['id_proveedor']
                        : ($vehiculoExistente?->id_proveedor ? (int) $vehiculoExistente->id_proveedor : null);
                    $costoAdquisicionExp = round((float) ($datosIngresoExp['costo_adquisicion'] ?? $vehiculoExistente?->costo_adquisicion ?? 0), 2);
                    $montoPagado = isset($validatedComprobante['monto']) && $validatedComprobante['monto'] !== ''
                        ? round((float) $validatedComprobante['monto'], 2)
                        : max(0.01, $costoAdquisicionExp);
                    $fechaComprobante = ! empty($validatedComprobante['fecha_comprobante'])
                        ? (string) $validatedComprobante['fecha_comprobante']
                        : $ahora->toDateString();
                    $nombrePagador = isset($validatedComprobante['nombre_pagador']) && trim((string) $validatedComprobante['nombre_pagador']) !== ''
                        ? trim((string) $validatedComprobante['nombre_pagador'])
                        : null;
                    $beneficiario = isset($validatedComprobante['beneficiario']) && trim((string) $validatedComprobante['beneficiario']) !== ''
                        ? trim((string) $validatedComprobante['beneficiario'])
                        : null;
                    $numeroComprobante = isset($validatedComprobante['numero_comprobante']) && trim((string) $validatedComprobante['numero_comprobante']) !== ''
                        ? trim((string) $validatedComprobante['numero_comprobante'])
                        : null;
                    $bancoComprobante = isset($validatedComprobante['banco_comprobante']) && trim((string) $validatedComprobante['banco_comprobante']) !== ''
                        ? trim((string) $validatedComprobante['banco_comprobante'])
                        : null;
                    $observacionesComprobante = isset($validatedComprobante['observaciones']) && trim((string) $validatedComprobante['observaciones']) !== ''
                        ? trim((string) $validatedComprobante['observaciones'])
                        : null;
                    $datosOcrDecoded = null;
                    if (! empty($validatedComprobante['datos_ocr_comprobante'])) {
                        $decoded = json_decode((string) $validatedComprobante['datos_ocr_comprobante'], true);
                        if (is_array($decoded)) {
                            $datosOcrDecoded = $decoded;
                        }
                    }

                    PagoVehiculo::query()->updateOrCreate(
                        [
                            'validacion_documento_id' => $validacionBloqueada->id,
                            'tipo_pago' => 'empresa_individual',
                        ],
                        [
                            'id_vehiculo' => $validacionBloqueada->placa,
                            'ruta_comprobante' => $rutaComprobante,
                            'monto' => $montoPagado,
                            'fecha_pago' => $fechaComprobante,
                            'fecha_comprobante' => $fechaComprobante,
                            'nombre_pagador' => $nombrePagador,
                            'beneficiario' => $beneficiario,
                            'numero_comprobante' => $numeroComprobante,
                            'banco_comprobante' => $bancoComprobante,
                            'lectura_manual_forzada' => (bool) ($validatedComprobante['lectura_manual_forzada'] ?? false),
                            'datos_ocr_comprobante' => $datosOcrDecoded,
                            'registrado_por' => $request->user()->id,
                        ],
                    );

                    // Sincronizar con Módulo Contable (`asientos_contables`) sin duplicar cuando se suba la factura después
                    if (Schema::hasTable('asientos_contables')) {
                        $asientoExistente = AsientoContable::query()
                            ->where('referencia_tabla', 'validacion_documentos')
                            ->where('referencia_id', $validacionBloqueada->id)
                            ->lockForUpdate()
                            ->first();

                        if ($asientoExistente !== null && $tieneFactura) {
                            // La factura ya existía: complementar únicamente los datos del comprobante de pago sin alterar desglose fiscal
                            $asientoExistente->update([
                                'tipo_movimiento' => AsientoContable::TIPO_EGRESO,
                                'estado' => AsientoContable::ESTADO_PAGADO,
                                'numero_comprobante' => $numeroComprobante ?? $asientoExistente->numero_comprobante,
                                'fecha_hora_comprobante' => $fechaComprobante,
                                'nombre_pagador' => $nombrePagador ?? $asientoExistente->nombre_pagador,
                                'beneficiario' => $beneficiario ?? $asientoExistente->beneficiario,
                                'ruta_comprobante' => $rutaComprobante,
                            ]);
                        } else {
                            $notasPartes = ['Pago registrado con comprobante (Empresa - Ingreso individual / No lote).'];
                            if (! $tieneFactura) {
                                $notasPartes[] = 'Factura pendiente de carga posterior.';
                            }
                            if ($bancoComprobante !== null) {
                                $notasPartes[] = "Banco: {$bancoComprobante}.";
                            }
                            if ($observacionesComprobante !== null) {
                                $notasPartes[] = $observacionesComprobante;
                            }

                            app(ContabilidadService::class)->registrarDesdeModulo([
                                'tipo_movimiento' => 'egreso',
                                'origen_modulo' => 'Validacion Documentos',
                                'referencia_tabla' => 'validacion_documentos',
                                'referencia_id' => $validacionBloqueada->id,
                                'id_vehiculo' => $validacionBloqueada->placa,
                                'id_proveedor' => $idProveedorExp,
                                'aplicar_retencion_proveedor_default' => false,
                                'user_id' => $request->user()->id,
                                'fecha_emision_factura' => $fechaComprobante,
                                'total_factura' => $montoPagado,
                                'numero_comprobante' => $numeroComprobante,
                                'fecha_hora_comprobante' => $fechaComprobante,
                                'nombre_pagador' => $nombrePagador,
                                'beneficiario' => $beneficiario,
                                'ruta_comprobante' => $rutaComprobante,
                                'estado' => 'pagado',
                                'observaciones' => implode(' ', $notasPartes),
                                'datos_ocr_json' => $datosOcrDecoded,
                            ]);
                        }
                    }
                }

                $esEmpresaONuevo = in_array($validacionBloqueada->categoria_ingreso, ['empresa', 'nuevos'], true);
                $tipoMovimiento = Tipo_movimiento::firstOrCreate([
                    'nombre' => $esEmpresaONuevo ? 'Registro de Comprobante de Pago' : 'Ingreso a Alistamiento',
                ]);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $validacionBloqueada->placa,
                    'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                    'id_usuario' => $request->user()->id,
                    'descripcion' => $esEmpresaNoLote
                        ? ($tieneFactura
                            ? 'Comprobante de pago registrado en ingreso individual (Empresa - No lote).'
                            : 'Comprobante de pago registrado en ingreso individual (Empresa - No lote). Vehículo habilitado en Inventario con factura pendiente.')
                        : ($esEmpresaONuevo
                            ? 'Documentación aprobada y comprobante de pago registrado. Pendiente confirmación manual de Listo para Retirar.'
                            : 'Documentación aprobada y comprobante registrado. Vehículo enviado a Alistamiento.'),
                    'fecha_movimiento' => $ahora,
                ]);

                $validacionBloqueada->update([
                    'estado_revision' => 'aprobada',
                    'revisado_por' => $validacionBloqueada->revisado_por ?? $request->user()->id,
                    'revisado_en' => $validacionBloqueada->revisado_en ?? $ahora,
                ]);
            });
        } catch (Throwable $exception) {
            if ($rutasImagenesPublicas !== []
                && ! Storage::disk(config('filesystems.default', 'r2'))->delete($rutasImagenesPublicas)) {
                Log::error('Could not remove vehicle images after a failed payment receipt upload.', [
                    'validacion_id' => $validacion->id,
                    'image_paths' => $rutasImagenesPublicas,
                ]);
            }

            if (! Storage::disk($discoComprobante)->delete($rutaComprobante)) {
                Log::warning('A newly uploaded payment receipt could not be removed after a failed upload.', [
                    'validacion_id' => $validacion->id,
                    'file_path' => $rutaComprobante,
                ]);
            }

            throw $exception;
        }

        if ($rutaComprobanteAnterior !== null && $rutaComprobanteAnterior !== $rutaComprobante) {
            if (Storage::disk($discoComprobante)->exists($rutaComprobanteAnterior)) {
                Storage::disk($discoComprobante)->delete($rutaComprobanteAnterior);
            } elseif (Storage::disk(config('filesystems.default', 'r2'))->exists($rutaComprobanteAnterior)) {
                Storage::disk(config('filesystems.default', 'r2'))->delete($rutaComprobanteAnterior);
            }
        }

        if ($rutasImagenesTemporales !== []
            && ! Storage::disk(config('filesystems.default', 'r2'))->delete($rutasImagenesTemporales)) {
            Log::warning('Approved vehicle images could not be removed from temporary storage.', [
                'validacion_id' => $validacion->id,
                'image_paths' => $rutasImagenesTemporales,
            ]);
        }

        $mensajeExito = $esEmpresaNoLote
            ? "Comprobante de pago registrado y vehículo {$validacion->placa} habilitado en inventario. La factura queda marcada como pendiente para subirse después."
            : "Comprobante de pago registrado y vehículo {$validacion->placa} incorporado al inventario. Ahora puedes generar la constancia.";

        return back()->with('success', $mensajeExito);
    }

    public function subirFacturaEmpresa(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion, true);

        abort_unless(
            in_array(strtolower(trim((string) $validacion->categoria_ingreso)), ['empresa', 'nuevos'], true),
            403,
            'La subida directa de factura sin pago aplica únicamente para categorías Empresa y Nuevos.',
        );

        $request->validate([
            'documento_factura' => ['required_without:archivo_factura', 'nullable', 'file', 'extensions:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'archivo_factura' => ['required_without:documento_factura', 'nullable', 'file', 'extensions:jpg,jpeg,png,webp,pdf', 'max:10240'],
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
            'datos_ocr_json' => ['nullable', 'string'],
        ], [
            'documento_factura.required_without' => 'Debes adjuntar el archivo de la factura (PDF o imagen).',
            'archivo_factura.required_without' => 'Debes adjuntar el archivo de la factura (PDF o imagen).',
        ]);

        $archivoFactura = $request->file('archivo_factura') ?? $request->file('documento_factura');
        $rutaFactura = $archivoFactura->store(
            "validacion-documentos/{$validacion->id}/factura",
            'local',
        );

        if (! is_string($rutaFactura)) {
            throw new RuntimeException('No se pudo almacenar la factura en almacenamiento privado.');
        }

        $rutaFacturaAnterior = null;
        $rutasImagenesPublicas = [];
        $rutasImagenesTemporales = [];
        $ingresoAlInventario = false;

        try {
            DB::transaction(function () use (
                $request,
                $validacion,
                $rutaFactura,
                &$rutaFacturaAnterior,
                &$rutasImagenesPublicas,
                &$rutasImagenesTemporales,
                &$ingresoAlInventario,
            ): void {
                $validacionBloqueada = ValidacionDocumento::query()
                    ->whereKey($validacion->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    in_array($validacionBloqueada->estado_revision, ['pendiente_comprobante', 'aprobada'], true),
                    409,
                    'Debes aprobar el expediente en el Paso 2 antes de subir la factura.',
                );

                $rutaFacturaAnterior = $validacionBloqueada->ruta_factura;
                $esIngresoLoteExp = $validacionBloqueada->categoria_ingreso !== 'empresa'
                    || (bool) ($validacionBloqueada->es_ingreso_lote ?? true);

                $validacionBloqueada->update([
                    'ruta_factura' => $rutaFactura,
                    'factura_pendiente' => false,
                ]);

                $vehiculoExistente = Vehiculo::query()
                    ->whereKey($validacionBloqueada->placa)
                    ->lockForUpdate()
                    ->first();

                $marcoFacturadoAhora = false;
                $ahoraFacturacion = now();

                if ($vehiculoExistente !== null) {
                    $cambiosVehiculo = ['factura_pendiente' => false];
                    if (! (bool) $vehiculoExistente->facturado) {
                        $cambiosVehiculo['facturado'] = true;
                        $cambiosVehiculo['fecha_facturacion'] = $ahoraFacturacion;
                        $marcoFacturadoAhora = true;
                        $ingresoAlInventario = true;
                    } elseif ($vehiculoExistente->fecha_facturacion === null) {
                        $cambiosVehiculo['fecha_facturacion'] = $ahoraFacturacion;
                    }

                    if ($validacionBloqueada->id_tipo_contrato !== null) {
                        $cambiosVehiculo['id_tipo_contrato'] = $validacionBloqueada->id_tipo_contrato;
                    }
                    if (is_string($validacionBloqueada->lugar_matricula) && trim($validacionBloqueada->lugar_matricula) !== '') {
                        $cambiosVehiculo['lugar_matricula'] = trim($validacionBloqueada->lugar_matricula);
                    }
                    if ($validacionBloqueada->lugar_matricula_cuv !== null) {
                        $cambiosVehiculo['lugar_matricula_cuv'] = $validacionBloqueada->lugar_matricula_cuv;
                    }
                    if ($validacionBloqueada->lugar_emision_cuv !== null) {
                        $cambiosVehiculo['lugar_emision_cuv'] = $validacionBloqueada->lugar_emision_cuv;
                    }

                    if ($cambiosVehiculo !== []) {
                        $vehiculoExistente->update($cambiosVehiculo);
                    }

                    if ($validacionBloqueada->ruta_documento !== null || $validacionBloqueada->ruta_cuv !== null) {
                        Documentos_vehiculo::query()->updateOrCreate(
                            ['id_vehiculo' => $vehiculoExistente->id_vehiculo],
                            array_filter([
                                'ruta_matricula' => $validacionBloqueada->ruta_documento,
                                'ruta_cuv' => $validacionBloqueada->ruta_cuv,
                            ], static fn (mixed $v): bool => is_string($v) && $v !== ''),
                        );
                    }

                    if ($esIngresoLoteExp && ! empty($vehiculoExistente->id_proveedor)) {
                        LoteProveedor::registrarVehiculoEnLote(
                            (int) $vehiculoExistente->id_proveedor,
                            $validacionBloqueada->created_at ?? $ahoraFacturacion,
                            $vehiculoExistente,
                            $validacionBloqueada,
                            $request->user(),
                        );
                    }
                } elseif ($validacionBloqueada->estado_revision === 'pendiente_comprobante') {
                    $rutasImagenesTemporales = $this->crearVehiculoDesdeExpediente(
                        $validacionBloqueada,
                        $rutasImagenesPublicas,
                    );
                    Vehiculo::query()
                        ->whereKey($validacionBloqueada->placa)
                        ->update([
                            'facturado' => true,
                            'factura_pendiente' => false,
                            'fecha_facturacion' => $ahoraFacturacion,
                        ]);
                    $marcoFacturadoAhora = true;
                    $ingresoAlInventario = true;
                }

                if ($marcoFacturadoAhora || $validacionBloqueada->estado_revision === 'pendiente_comprobante') {
                    $tipoMovimiento = Tipo_movimiento::firstOrCreate([
                        'nombre' => 'Registro de Factura (Empresa / Nuevos)',
                    ]);
                    Movimientos_vehiculo::create([
                        'id_vehiculo' => $validacionBloqueada->placa,
                        'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                        'id_usuario' => $request->user()->id,
                        'descripcion' => 'Factura registrada. Vehículo marcado como facturado y habilitado en Inventario.',
                        'fecha_movimiento' => $ahoraFacturacion,
                    ]);
                }

                if ($validacionBloqueada->estado_revision === 'pendiente_comprobante') {
                    $validacionBloqueada->update([
                        'estado_revision' => 'aprobada',
                        'revisado_por' => $validacionBloqueada->revisado_por ?? $request->user()->id,
                        'revisado_en' => $validacionBloqueada->revisado_en ?? $ahoraFacturacion,
                    ]);
                }

                // Sincronizar factura en el Módulo Contable centralizado (CxP pendiente — pago por Lote en Pago a Proveedores)
                $datosIngresoExp = is_array($validacionBloqueada->datos_ingreso) ? $validacionBloqueada->datos_ingreso : [];
                $idProveedorExp = $request->filled('id_proveedor')
                    ? (int) $request->input('id_proveedor')
                    : (isset($datosIngresoExp['id_proveedor']) && is_numeric($datosIngresoExp['id_proveedor'])
                        ? (int) $datosIngresoExp['id_proveedor']
                        : null);
                $costoAdquisicionExp = round((float) ($datosIngresoExp['costo_adquisicion'] ?? 0), 2);
                $totalFacturaExp = $request->filled('total_factura') && (float) $request->input('total_factura') > 0
                    ? round((float) $request->input('total_factura'), 2)
                    : $costoAdquisicionExp;

                $datosOcrFactura = null;
                if (is_string($request->input('datos_ocr_json')) && trim((string) $request->input('datos_ocr_json')) !== '') {
                    $decodedOcr = json_decode((string) $request->input('datos_ocr_json'), true);
                    if (is_array($decodedOcr)) {
                        $datosOcrFactura = $decodedOcr;
                    }
                }

                $requiereRevisionManual = is_array($datosOcrFactura)
                    && (
                        ($datosOcrFactura['ocr_fallido'] ?? false) === true
                        || ($datosOcrFactura['requiere_revision_manual'] ?? false) === true
                        || ($datosOcrFactura['success'] ?? true) === false
                    );

                $yaTieneComprobanteNoLote = ! $esIngresoLoteExp
                    && is_string($validacionBloqueada->ruta_comprobante_pago)
                    && trim($validacionBloqueada->ruta_comprobante_pago) !== '';

                $pagoComprobanteNoLote = $yaTieneComprobanteNoLote
                    ? PagoVehiculo::query()
                        ->where('validacion_documento_id', $validacionBloqueada->id)
                        ->where('tipo_pago', 'empresa_individual')
                        ->latest('id_pago')
                        ->first()
                    : null;

                $asientoCreado = app(ContabilidadService::class)->registrarDesdeModulo([
                    'tipo_movimiento' => $yaTieneComprobanteNoLote ? 'egreso' : 'cxp',
                    'origen_modulo' => 'Validacion Documentos',
                    'referencia_tabla' => 'validacion_documentos',
                    'referencia_id' => $validacionBloqueada->id,
                    'id_vehiculo' => $validacionBloqueada->placa,
                    'id_proveedor' => $idProveedorExp,
                    'user_id' => $request->user()->id,
                    'numero_factura' => $request->input('numero_factura') ?: null,
                    'clave_acceso_sri' => $request->input('clave_acceso_sri') ?: null,
                    'fecha_emision_factura' => $request->input('fecha_emision_factura') ?: now()->toDateString(),
                    'ruc_emisor' => $request->input('ruc_emisor') ?: null,
                    'razon_social_emisor' => $request->input('razon_social_emisor') ?: null,
                    'subtotal_0' => $request->filled('subtotal_0') ? (float) $request->input('subtotal_0') : null,
                    'subtotal_iva' => $request->filled('subtotal_iva') ? (float) $request->input('subtotal_iva') : null,
                    'porcentaje_iva' => $request->filled('porcentaje_iva') ? (float) $request->input('porcentaje_iva') : null,
                    'valor_iva' => $request->filled('valor_iva') ? (float) $request->input('valor_iva') : null,
                    'total_factura' => $totalFacturaExp,
                    'retencion_ir_id' => $request->filled('retencion_ir_id') ? (int) $request->input('retencion_ir_id') : null,
                    'retencion_iva_id' => $request->filled('retencion_iva_id') ? (int) $request->input('retencion_iva_id') : null,
                    'numero_comprobante' => $pagoComprobanteNoLote?->numero_comprobante,
                    'fecha_hora_comprobante' => $pagoComprobanteNoLote?->fecha_comprobante?->toDateString()
                        ?? $pagoComprobanteNoLote?->fecha_pago?->toDateString(),
                    'nombre_pagador' => $pagoComprobanteNoLote?->nombre_pagador,
                    'beneficiario' => $pagoComprobanteNoLote?->beneficiario,
                    'ruta_factura' => $rutaFactura,
                    'ruta_comprobante' => $yaTieneComprobanteNoLote ? $validacionBloqueada->ruta_comprobante_pago : null,
                    'estado' => $yaTieneComprobanteNoLote ? 'pagado' : 'pendiente',
                    'observaciones' => $requiereRevisionManual
                        ? 'Factura cargada con respaldo manual (lectura IA omitida o fallida — pendiente revisión contable).'
                        : ($yaTieneComprobanteNoLote ? 'Factura fiscal vinculada al comprobante de pago previo (sin duplicar egreso).' : null),
                    'datos_ocr_json' => $datosOcrFactura,
                ]);

                // Generar/actualizar únicamente la línea de Impuestos SRI (Fin de mes) si aplica.
                // El pago al proveedor del vehículo se gestiona exclusivamente por Lotes de Proveedores (sin duplicar en ordenes_pago_proveedores).
                if (Schema::hasTable('ordenes_pago_proveedores')) {
                    $subtotalDesglose = round(
                        (float) ($asientoCreado->subtotal_0 ?? 0) + (float) ($asientoCreado->subtotal_iva ?? 0),
                        2,
                    );
                    $ivaDesglose = round((float) ($asientoCreado->valor_iva ?? 0), 2);
                    $retencionDesglose = round(
                        (float) ($asientoCreado->valor_retencion_ir ?? 0) + (float) ($asientoCreado->valor_retencion_iva ?? 0),
                        2,
                    );
                    $totalBaseFactura = round(
                        (float) ($asientoCreado->total_factura ?? $totalFacturaExp),
                        2,
                    );

                    if ($subtotalDesglose <= 0 && $totalBaseFactura > 0) {
                        $subtotalDesglose = max(0.0, round($totalBaseFactura - $ivaDesglose, 2));
                    }

                    $numFacturaEtiqueta = trim((string) ($asientoCreado->numero_factura ?? ''));
                    $sufijoFactura = $numFacturaEtiqueta !== '' ? "Factura {$numFacturaEtiqueta}" : 'Factura de adquisición';

                    // El IVA en compras es crédito tributario (no una deuda al SRI); al SRI solo se enteran las retenciones practicadas (IR + IVA retenido).
                    $montoImpuestosSri = round($retencionDesglose, 2);
                    $ordenSriExistente = OrdenPagoProveedor::query()
                        ->where('expediente_id', $validacionBloqueada->id)
                        ->where('categoria_pago', OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI)
                        ->lockForUpdate()
                        ->first();

                    if ($montoImpuestosSri > 0) {
                        $datosOrdenSri = [
                            'vehiculo_id' => $validacionBloqueada->placa,
                            'asiento_contable_id' => $asientoCreado->id,
                            'proveedor_id' => null,
                            'notaria_id' => null,
                            'proveedor_origen_id' => $idProveedorExp,
                            'concepto' => "SRI / Retenciones Mensuales — {$sufijoFactura} ({$validacionBloqueada->placa})",
                            'subtotal' => $subtotalDesglose,
                            'iva' => $ivaDesglose,
                            'retencion' => $retencionDesglose,
                            'categoria_pago' => OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI,
                            'monto' => $montoImpuestosSri,
                            'observaciones' => sprintf(
                                'Retenciones practicadas (IR + IVA retenido): $%s · IVA compra informativo: $%s (Liquidación mensual SRI)',
                                number_format($retencionDesglose, 2),
                                number_format($ivaDesglose, 2),
                            ),
                        ];

                        if ($ordenSriExistente !== null) {
                            if ($ordenSriExistente->estado === OrdenPagoProveedor::ESTADO_PENDIENTE) {
                                $ordenSriExistente->update($datosOrdenSri);
                            }
                        } else {
                            OrdenPagoProveedor::create(array_merge($datosOrdenSri, [
                                'numero_orden' => OrdenPagoProveedor::generarNumeroOrden(),
                                'expediente_id' => $validacionBloqueada->id,
                                'estado' => OrdenPagoProveedor::ESTADO_PENDIENTE,
                                'fecha_emision' => now(),
                                'creado_por' => $request->user()->id,
                            ]));
                        }
                    } elseif ($ordenSriExistente !== null && $ordenSriExistente->estado === OrdenPagoProveedor::ESTADO_PENDIENTE) {
                        $ordenSriExistente->delete();
                    }
                }

                // Garantizar de forma idempotente la orden de pago a notaría (con tarifa fija o en $0.00 si no tiene tarifa fija) al subir la factura del vehículo
                $this->generarOrdenPagoNotariaAlAprobar($validacionBloqueada, $request->user());

                if ($request->boolean('actualizar_retencion_proveedor') && $idProveedorExp !== null) {
                    Proveedor::query()
                        ->where('id_proveedor', $idProveedorExp)
                        ->update([
                            'retencion_ir_id' => $request->filled('retencion_ir_id') ? (int) $request->input('retencion_ir_id') : null,
                            'retencion_iva_id' => $request->filled('retencion_iva_id') ? (int) $request->input('retencion_iva_id') : null,
                        ]);
                }
            });

            if (
                is_string($rutaFacturaAnterior)
                && $rutaFacturaAnterior !== ''
                && $rutaFacturaAnterior !== $rutaFactura
                && Storage::disk('local')->exists($rutaFacturaAnterior)
            ) {
                Storage::disk('local')->delete($rutaFacturaAnterior);
            }
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($rutaFactura);
            if ($rutasImagenesPublicas !== []) {
                Storage::disk(config('filesystems.default', 'r2'))->delete($rutasImagenesPublicas);
            }
            throw $exception;
        }

        if ($rutasImagenesTemporales !== []) {
            Storage::disk(config('filesystems.default', 'r2'))->delete($rutasImagenesTemporales);
        }

        $mensaje = $ingresoAlInventario
            ? 'Factura registrada correctamente. El vehículo ingresó al inventario y su pago se gestionará por Lote en Pago a Proveedores.'
            : 'Factura actualizada correctamente en almacenamiento privado.';

        return to_route('validacion-documentos.show', $validacion)->with('success', $mensaje);
    }

    public function descargarFacturaEmpresa(Request $request, ValidacionDocumento $validacion): StreamedResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);

        $ruta = $validacion->ruta_factura;
        abort_unless(
            is_string($ruta) && $ruta !== '' && Storage::disk('local')->exists($ruta),
            404,
        );

        if ($request->boolean('download')) {
            $ext = pathinfo($ruta, PATHINFO_EXTENSION) ?: 'pdf';

            return Storage::disk('local')->download(
                $ruta,
                "factura-{$validacion->placa}.{$ext}",
                ['X-Content-Type-Options' => 'nosniff'],
            );
        }

        return Storage::disk('local')->response($ruta, null, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function registrarFormaPago(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);

        if (in_array(strtolower(trim((string) $validacion->categoria_ingreso)), ['empresa', 'nuevos'], true)) {
            throw ValidationException::withMessages([
                'forma_pago' => 'El pago de vehículos categoría Empresa / Nuevos se gestiona por Lote en el módulo Pago a Proveedores. Sube únicamente la factura en este paso.',
            ]);
        }

        $this->asegurarChecklistRecepcionCompletadoSiParticular($validacion);

        $datosIngreso = is_array($validacion->datos_ingreso) ? $validacion->datos_ingreso : [];
        $costoAdquisicion = round((float) ($datosIngreso['costo_adquisicion'] ?? 0), 2);

        $formaPagoSolicitada = $request->validate([
            'forma_pago' => ['required', Rule::in(['contado', 'cuotas', 'cuotas_contado', 'credito'])],
        ])['forma_pago'];
        $formaPago = $formaPagoSolicitada === 'cuotas_contado' ? 'cuotas' : $formaPagoSolicitada;

        $creditoNormalizado = $formaPago === 'credito' && $request->filled('modalidad_credito');
        $modalidadCredito = (string) $request->input('modalidad_credito', '');

        $reglasCredito = ['observaciones' => ['nullable', 'string', 'max:1000']];
        if ($creditoNormalizado) {
            $reglasCredito['modalidad_credito'] = ['required', Rule::in(['abierto', 'mayor_6_meses'])];
            $reglasCredito['id_tasa_interes'] = ['nullable', 'integer', 'exists:tasas_interes,id_tasa_interes'];
            $reglasCredito['monto_inicial'] = ['nullable', 'numeric', 'min:0', 'max:999999999999.99'];
            $reglasCredito['comprobante_inicial'] = ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'];

            if ($modalidadCredito === 'mayor_6_meses') {
                $reglasCredito['cuota_mensual'] = ['nullable', 'numeric', 'gt:0', 'max:999999999999.99'];
                $reglasCredito['meses_credito'] = ['required', 'integer', 'min:7', 'max:120'];
                $reglasCredito['fecha_siguiente_pago'] = ['required', 'date', 'after_or_equal:today'];
            } else {
                $reglasCredito['cuotas_credito'] = ['required', 'array', 'min:1', 'max:120'];
                $reglasCredito['cuotas_credito.*.monto'] = ['required', 'numeric', 'gt:0', 'max:999999999999.99'];
                $reglasCredito['cuotas_credito.*.fecha_vencimiento'] = ['required', 'date'];
            }
        } else {
            // Compatibilidad: crédito simple con una única fecha de vencimiento.
            $reglasCredito['fecha_vencimiento'] = ['required', 'date'];
        }

        $reglasEspecificas = match ($formaPago) {
            'credito' => $reglasCredito,
            'contado' => [
                'documento_comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
                'monto' => ['nullable', 'numeric', 'gt:0'],
                'fecha_pago' => ['nullable', 'date'],
                'fecha_comprobante' => ['nullable', 'date'],
                'nombre_pagador' => ['nullable', 'string', 'max:180'],
                'beneficiario' => ['nullable', 'string', 'max:180'],
                'numero_comprobante' => ['nullable', 'string', 'max:100'],
                'banco_comprobante' => ['nullable', 'string', 'max:120'],
                'lectura_manual_forzada' => ['nullable', 'boolean'],
                'datos_ocr_comprobante' => ['nullable', 'string', 'max:4000'],
            ],
            'cuotas' => [
                'cuotas' => ['required', 'array', 'min:1'],
                'cuotas.*.comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
                'cuotas.*.monto' => ['required', 'numeric', 'gt:0'],
                'cuotas.*.fecha_pago' => ['nullable', 'date'],
                'cuotas.*.fecha_comprobante' => ['nullable', 'date'],
                'cuotas.*.nombre_pagador' => ['nullable', 'string', 'max:180'],
                'cuotas.*.beneficiario' => ['nullable', 'string', 'max:180'],
                'cuotas.*.numero_comprobante' => ['nullable', 'string', 'max:100'],
                'cuotas.*.banco_comprobante' => ['nullable', 'string', 'max:120'],
                'cuotas.*.lectura_manual_forzada' => ['nullable', 'boolean'],
                'cuotas.*.datos_ocr_comprobante' => ['nullable', 'string', 'max:4000'],
            ],
        };

        $validated = array_merge(
            ['forma_pago' => $formaPago],
            $request->validate($reglasEspecificas),
        );

        $rutasSubidas = [];
        $pagosPreparados = [];
        $planCredito = null;

        if ($formaPago === 'credito' && $creditoNormalizado) {
            $montoInicialCredito = round((float) ($validated['monto_inicial'] ?? 0), 2);
            if ($costoAdquisicion > 0 && $montoInicialCredito >= $costoAdquisicion - 0.009) {
                throw ValidationException::withMessages([
                    'monto_inicial' => 'La entrada / monto inicial debe ser menor al costo de adquisición.',
                ]);
            }

            $planCredito = $this->construirPlanCreditoAdquisicion($validated, $costoAdquisicion, $montoInicialCredito);

            if ($montoInicialCredito > 0 && $request->hasFile('comprobante_inicial')) {
                $rutaInicial = $request->file('comprobante_inicial')->store("validacion-documentos/{$validacion->id}/pagos", config('filesystems.default', 'r2'));
                if (! is_string($rutaInicial)) {
                    throw ValidationException::withMessages([
                        'comprobante_inicial' => 'No se pudo almacenar el comprobante de entrada en el disco privado.',
                    ]);
                }

                $rutasSubidas[] = $rutaInicial;
                $pagosPreparados[] = [
                    'ruta_comprobante' => $rutaInicial,
                    'monto' => $montoInicialCredito,
                    'tipo_pago' => 'entrada',
                    'fecha_pago' => now()->format('Y-m-d'),
                ];
            }
        }

        if ($formaPago === 'cuotas') {
            $sumaCuotas = round(
                array_reduce(
                    $validated['cuotas'],
                    static fn (float $carry, array $item): float => $carry + (float) $item['monto'],
                    0.0,
                ),
                2,
            );

            if ($costoAdquisicion > 0 && $sumaCuotas > ($costoAdquisicion + 0.01)) {
                throw ValidationException::withMessages([
                    'cuotas' => 'La suma de las cuotas ($'.number_format($sumaCuotas, 2).') no puede exceder el costo de adquisición ($'.number_format($costoAdquisicion, 2).').',
                ]);
            }

            foreach ($validated['cuotas'] as $index => $cuota) {
                $archivoCuota = $request->file("cuotas.{$index}.comprobante");
                $ruta = $archivoCuota->store("validacion-documentos/{$validacion->id}/pagos", config('filesystems.default', 'r2'));
                if ($ruta === false) {
                    Storage::disk(config('filesystems.default', 'r2'))->delete($rutasSubidas);
                    throw new RuntimeException('No se pudo almacenar uno de los comprobantes de cuota.');
                }

                $rutasSubidas[] = $ruta;
                $datosOcrCuota = null;
                if (is_string($cuota['datos_ocr_comprobante'] ?? null) && trim($cuota['datos_ocr_comprobante']) !== '') {
                    $dec = json_decode($cuota['datos_ocr_comprobante'], true);
                    if (is_array($dec)) {
                        $datosOcrCuota = $dec;
                    }
                }
                $fechaCompCuota = ! empty($cuota['fecha_comprobante']) ? (string) $cuota['fecha_comprobante'] : null;
                $fechaPagoCuota = $fechaCompCuota ?: (! empty($cuota['fecha_pago']) ? (string) $cuota['fecha_pago'] : now()->format('Y-m-d'));

                $pagosPreparados[] = [
                    'ruta_comprobante' => $ruta,
                    'monto' => round((float) $cuota['monto'], 2),
                    'tipo_pago' => 'cuota',
                    'fecha_pago' => $fechaPagoCuota,
                    'fecha_comprobante' => $fechaCompCuota ?? $fechaPagoCuota,
                    'nombre_pagador' => trim((string) ($cuota['nombre_pagador'] ?? '')) ?: null,
                    'beneficiario' => trim((string) ($cuota['beneficiario'] ?? '')) ?: null,
                    'numero_comprobante' => trim((string) ($cuota['numero_comprobante'] ?? '')) ?: null,
                    'banco_comprobante' => trim((string) ($cuota['banco_comprobante'] ?? '')) ?: null,
                    'lectura_manual_forzada' => (bool) ($cuota['lectura_manual_forzada'] ?? false),
                    'datos_ocr_comprobante' => $datosOcrCuota,
                ];
            }
        } elseif ($formaPago === 'contado') {
            $archivoContado = $request->file('documento_comprobante');
            $ruta = $archivoContado->store("validacion-documentos/{$validacion->id}/pagos", config('filesystems.default', 'r2'));
            if ($ruta === false) {
                throw new RuntimeException('No se pudo almacenar el comprobante de pago de contado.');
            }

            $rutasSubidas[] = $ruta;
            $datosOcrContado = null;
            if (is_string($validated['datos_ocr_comprobante'] ?? null) && trim($validated['datos_ocr_comprobante']) !== '') {
                $dec = json_decode($validated['datos_ocr_comprobante'], true);
                if (is_array($dec)) {
                    $datosOcrContado = $dec;
                }
            }
            $fechaCompContado = ! empty($validated['fecha_comprobante']) ? (string) $validated['fecha_comprobante'] : null;
            $fechaPagoContado = $fechaCompContado ?: (! empty($validated['fecha_pago']) ? (string) $validated['fecha_pago'] : now()->format('Y-m-d'));
            $montoContado = isset($validated['monto']) && (float) $validated['monto'] > 0
                ? round((float) $validated['monto'], 2)
                : $costoAdquisicion;

            $pagosPreparados[] = [
                'ruta_comprobante' => $ruta,
                'monto' => $montoContado,
                'tipo_pago' => 'contado',
                'fecha_pago' => $fechaPagoContado,
                'fecha_comprobante' => $fechaCompContado ?? $fechaPagoContado,
                'nombre_pagador' => trim((string) ($validated['nombre_pagador'] ?? '')) ?: null,
                'beneficiario' => trim((string) ($validated['beneficiario'] ?? '')) ?: null,
                'numero_comprobante' => trim((string) ($validated['numero_comprobante'] ?? '')) ?: null,
                'banco_comprobante' => trim((string) ($validated['banco_comprobante'] ?? '')) ?: null,
                'lectura_manual_forzada' => (bool) ($validated['lectura_manual_forzada'] ?? false),
                'datos_ocr_comprobante' => $datosOcrContado,
            ];
        }

        $rutasImagenesPublicas = [];
        $rutasImagenesTemporales = [];

        try {
            DB::transaction(function () use (
                $request,
                $validacion,
                $formaPago,
                $validated,
                $costoAdquisicion,
                $pagosPreparados,
                $planCredito,
                &$rutasImagenesPublicas,
                &$rutasImagenesTemporales,
            ): void {
                $validacionBloqueada = ValidacionDocumento::query()
                    ->whereKey($validacion->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $validacionBloqueada->estado_revision === 'pendiente_comprobante',
                    409,
                    'Este expediente no está pendiente de registro de forma de pago.',
                );

                if ($pagosPreparados !== []) {
                    $validacionBloqueada->update([
                        'ruta_comprobante_pago' => $pagosPreparados[0]['ruta_comprobante'],
                    ]);
                }

                $rutasImagenesTemporales = $this->crearVehiculoDesdeExpediente(
                    $validacionBloqueada,
                    $rutasImagenesPublicas,
                );

                $estadoDestinoNombre = $validacionBloqueada->categoria_ingreso === 'nuevos'
                    ? 'Disponible'
                    : 'En Alistamiento';
                $estadoDestino = EstadoVehiculo::firstOrCreate(['nombre' => $estadoDestinoNombre]);
                Vehiculo::query()
                    ->whereKey($validacionBloqueada->placa)
                    ->update(['id_estado' => $estadoDestino->id_estado]);

                if ($formaPago === 'credito' && $planCredito !== null) {
                    $this->persistirCreditoAdquisicion(
                        $validacionBloqueada,
                        $planCredito,
                        $costoAdquisicion,
                        trim((string) ($validated['observaciones'] ?? '')) ?: null,
                        (int) $request->user()->id,
                    );
                } elseif ($formaPago === 'credito') {
                    $creditoCreado = Credito::create([
                        'validacion_documento_id' => $validacionBloqueada->id,
                        'id_vehiculo' => $validacionBloqueada->placa,
                        'monto_total' => $costoAdquisicion,
                        'fecha_vencimiento' => $validated['fecha_vencimiento'],
                        'estado' => 'pendiente',
                        'observaciones' => trim((string) ($validated['observaciones'] ?? '')) ?: null,
                        'registrado_por' => $request->user()->id,
                    ]);

                    app(ContabilidadService::class)->registrarDesdeModulo([
                        'tipo_movimiento' => 'cxp',
                        'origen_modulo' => 'Validacion Documentos',
                        'referencia_tabla' => 'creditos',
                        'referencia_id' => $creditoCreado->id_credito,
                        'id_vehiculo' => $validacionBloqueada->placa,
                        'user_id' => $request->user()->id,
                        'fecha_emision_factura' => now()->toDateString(),
                        'total_factura' => $costoAdquisicion,
                        'estado' => 'pendiente',
                    ]);
                }

                if ($formaPago !== 'credito' || $pagosPreparados !== []) {
                    $vehiculoParaCosto = Vehiculo::query()->find($validacionBloqueada->placa);
                    foreach ($pagosPreparados as $pagoData) {
                        $pagoCreado = PagoVehiculo::create([
                            'validacion_documento_id' => $validacionBloqueada->id,
                            'id_vehiculo' => $validacionBloqueada->placa,
                            'ruta_comprobante' => $pagoData['ruta_comprobante'],
                            'monto' => $pagoData['monto'],
                            'tipo_pago' => $pagoData['tipo_pago'],
                            'fecha_pago' => $pagoData['fecha_pago'],
                            'fecha_comprobante' => $pagoData['fecha_comprobante'] ?? $pagoData['fecha_pago'],
                            'nombre_pagador' => $pagoData['nombre_pagador'] ?? null,
                            'beneficiario' => $pagoData['beneficiario'] ?? null,
                            'numero_comprobante' => $pagoData['numero_comprobante'] ?? null,
                            'banco_comprobante' => $pagoData['banco_comprobante'] ?? null,
                            'lectura_manual_forzada' => (bool) ($pagoData['lectura_manual_forzada'] ?? false),
                            'datos_ocr_comprobante' => $pagoData['datos_ocr_comprobante'] ?? null,
                            'registrado_por' => $request->user()->id,
                        ]);

                        if ($vehiculoParaCosto !== null) {
                            CostoVehiculoService::registrarDesdePagoAdquisicion($vehiculoParaCosto, $pagoCreado);
                        }

                        app(ContabilidadService::class)->registrarDesdeModulo([
                            'tipo_movimiento' => 'egreso',
                            'origen_modulo' => 'Validacion Documentos',
                            'referencia_tabla' => 'pagos_vehiculos',
                            'referencia_id' => $pagoCreado->id_pago,
                            'id_vehiculo' => $validacionBloqueada->placa,
                            'user_id' => $request->user()->id,
                            'fecha_emision_factura' => $pagoCreado->fecha_pago,
                            'total_factura' => (float) $pagoCreado->monto,
                            'numero_comprobante' => $pagoCreado->numero_comprobante,
                            'fecha_hora_comprobante' => $pagoCreado->fecha_comprobante ?? $pagoCreado->fecha_pago,
                            'nombre_pagador' => $pagoCreado->nombre_pagador,
                            'beneficiario' => $pagoCreado->beneficiario,
                            'ruta_comprobante' => $pagoCreado->ruta_comprobante,
                            'estado' => 'pagado',
                            'datos_ocr_json' => is_array($pagoCreado->datos_ocr_comprobante) ? $pagoCreado->datos_ocr_comprobante : null,
                        ]);
                    }
                }

                $esEmpresaONuevo = in_array($validacionBloqueada->categoria_ingreso, ['empresa', 'nuevos'], true);
                $tipoMovimiento = Tipo_movimiento::firstOrCreate([
                    'nombre' => $esEmpresaONuevo
                        ? 'Registro de Comprobante de Pago'
                        : ($estadoDestinoNombre === 'En Alistamiento'
                            ? 'Ingreso a Alistamiento'
                            : 'Ingreso a Inventario'),
                ]);
                $etiquetaPago = match ($formaPago) {
                    'contado' => 'Contado',
                    'cuotas' => 'Cuotas ('.count($pagosPreparados).' abono(s))',
                    'credito' => $planCredito !== null
                        ? sprintf(
                            '%s (%d cuotas · primer vencimiento %s) · Pendiente de aprobación',
                            $planCredito['modalidad'] === 'mayor_6_meses' ? 'Crédito > 6 meses' : 'Crédito personalizado',
                            $planCredito['meses'],
                            $planCredito['fecha_siguiente_pago'],
                        )
                        : 'Crédito (vence '.$validated['fecha_vencimiento'].')',
                };

                $vehiculoIngresado = Vehiculo::query()
                    ->with(['clienteVendedor', 'proveedor'])
                    ->find($validacionBloqueada->placa);
                $detalleVendedor = $vehiculoIngresado?->clienteVendedor !== null
                    ? sprintf(
                        ' · Vendedor: %s (CI: %s)',
                        $vehiculoIngresado->clienteVendedor->nombre_completo,
                        $vehiculoIngresado->clienteVendedor->cedula,
                    )
                    : '';
                $detalleProveedor = $vehiculoIngresado?->proveedor !== null
                    ? sprintf(
                        ' · Proveedor: %s (%s)',
                        $vehiculoIngresado->proveedor->nombre,
                        $vehiculoIngresado->proveedor->ruc_cedula ?? $vehiculoIngresado->proveedor->cedula ?? 'S/N',
                    )
                    : '';
                $detalleRetiro = is_string($vehiculoIngresado?->lugar_retiro) && trim($vehiculoIngresado->lugar_retiro) !== ''
                    ? sprintf(' · Lugar de retiro: %s', trim($vehiculoIngresado->lugar_retiro))
                    : '';

                Movimientos_vehiculo::create([
                    'id_vehiculo' => $validacionBloqueada->placa,
                    'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                    'id_usuario' => $request->user()->id,
                    'descripcion' => $esEmpresaONuevo
                        ? sprintf(
                            'Documentación aprobada y pago registrado (pendiente confirmación manual de Listo para Retirar) · Forma de pago: %s · Costo de adquisición: $%s%s%s%s.',
                            $etiquetaPago,
                            number_format($costoAdquisicion, 2, '.', ','),
                            $detalleVendedor,
                            $detalleProveedor,
                            $detalleRetiro,
                        )
                        : sprintf(
                            'Documentación aprobada y enviada a %s · Forma de pago: %s · Costo de adquisición: $%s%s%s%s.',
                            $estadoDestinoNombre === 'En Alistamiento' ? 'Alistamiento' : 'Inventario',
                            $etiquetaPago,
                            number_format($costoAdquisicion, 2, '.', ','),
                            $detalleVendedor,
                            $detalleProveedor,
                            $detalleRetiro,
                        ),
                    'fecha_movimiento' => now(),
                ]);

                $validacionBloqueada->update([
                    'estado_revision' => 'aprobada',
                    'forma_pago' => $formaPago,
                    'revisado_por' => $validacionBloqueada->revisado_por ?? $request->user()->id,
                    'revisado_en' => $validacionBloqueada->revisado_en ?? now(),
                ]);
            });
        } catch (Throwable $exception) {
            if ($rutasImagenesPublicas !== []) {
                Storage::disk(config('filesystems.default', 'r2'))->delete($rutasImagenesPublicas);
            }

            if ($rutasSubidas !== []) {
                Storage::disk(config('filesystems.default', 'r2'))->delete($rutasSubidas);
            }

            throw $exception;
        }

        if ($rutasImagenesTemporales !== []
            && ! Storage::disk(config('filesystems.default', 'r2'))->delete($rutasImagenesTemporales)) {
            Log::warning('Approved vehicle images could not be removed from temporary storage.', [
                'validacion_id' => $validacion->id,
                'image_paths' => $rutasImagenesTemporales,
            ]);
        }

        return back()->with(
            'success',
            "Forma de pago registrada ({$formaPago}), vehículo {$validacion->placa} incorporado al inventario y movimiento asentado en Kardex.",
        );
    }

    public function guardarChecklistRecepcion(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        abort_unless(
            $request->user()->hasAnyRole(['Vendedor', 'Administrador']),
            403,
            'Solo los roles Vendedor o Administrador pueden completar el Checklist de Recepción.',
        );

        $categoria = strtolower(trim((string) ($validacion->categoria_ingreso ?? 'particular')));
        abort_unless(
            $categoria === 'particular' && in_array($validacion->estado_revision, ['pendiente_comprobante', 'aprobada'], true),
            409,
            'El Checklist de Recepción previo a comprobantes aplica únicamente a expedientes Particular aprobados.',
        );

        $validated = $request->validate([
            'checklist_sencillo' => ['required', 'array'],
            'checklist_sencillo.gata' => ['required', 'string', Rule::in(['presente', 'faltante'])],
            'checklist_sencillo.gata_observacion' => ['nullable', 'string', 'max:250'],
            'checklist_sencillo.llave_ruedas' => ['required', 'string', Rule::in(['presente', 'faltante'])],
            'checklist_sencillo.llave_ruedas_observacion' => ['nullable', 'string', 'max:250'],
            'checklist_sencillo.palancas' => ['nullable', 'string', Rule::in(['presente', 'faltante', 'no_aplica'])],
            'checklist_sencillo.palancas_observacion' => ['nullable', 'string', 'max:250'],
            'checklist_sencillo.tapacubos' => ['required', 'string', Rule::in(['presente', 'faltante', 'no_aplica'])],
            'checklist_sencillo.tapacubos_observacion' => ['nullable', 'string', 'max:250'],
            'checklist_sencillo.estado_llanta_emergencia' => ['required', 'string', Rule::in(['buen_estado', 'desgastada', 'mal_estado', 'no_tiene'])],
            'checklist_sencillo.llanta_emergencia_observacion' => ['nullable', 'string', 'max:250'],
            'checklist_sencillo.todo_electrico_ok' => ['required', 'boolean'],
            'checklist_sencillo.fallos_electricos' => ['nullable', 'array'],
            'checklist_sencillo.fallos_electricos.*' => ['string', 'max:100'],
            'checklist_sencillo.fallos_electricos_detalle' => ['nullable', 'string', 'max:500'],
            'checklist_sencillo.todo_mecanico_ok' => ['required', 'boolean'],
            'checklist_sencillo.fallos_mecanicos' => ['nullable', 'array'],
            'checklist_sencillo.fallos_mecanicos.*' => ['string', 'max:100'],
            'checklist_sencillo.fallos_mecanicos_detalle' => ['nullable', 'string', 'max:500'],
            'checklist_documentacion' => ['nullable', 'array'],
            'checklist_documentacion.tiene_matricula' => ['nullable', 'boolean'],
            'checklist_documentacion.tiene_rtv' => ['nullable', 'boolean'],
            'checklist_documentacion.tiene_llaves' => ['nullable', 'boolean'],
            'checklist_documentacion.cantidad_llaves_recibidas' => ['nullable', 'integer', 'min:1', 'max:10'],
            'checklist_documentacion.recibio_duplicado' => ['nullable', 'boolean'],
            'checklist_documentacion.tiene_segunda_llave' => ['nullable', 'boolean'],
            'checklist_documentacion.observacion' => ['nullable', 'string', 'max:500'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ]);

        $usuario = $request->user();
        $ahora = now();
        $docChecklist = is_array($validated['checklist_documentacion'] ?? null)
            ? $validated['checklist_documentacion']
            : [];
        $documentosRecibidosAsesor = [];
        if ((bool) ($docChecklist['tiene_matricula'] ?? false)) {
            $documentosRecibidosAsesor[] = 'Matrícula física';
        }
        if ((bool) ($docChecklist['tiene_rtv'] ?? false)) {
            $documentosRecibidosAsesor[] = 'Certificado RTV';
        }
        $estadoLlaves = AlistamientoVehiculo::resolverEstadoDuplicadoLlave($docChecklist);
        $tieneLlavesAsesor = $estadoLlaves['tiene_llaves'];
        $llavesRecibidasAsesor = $estadoLlaves['cantidad_llaves'];
        $docChecklist['tiene_llaves'] = $tieneLlavesAsesor;
        $docChecklist['cantidad_llaves_recibidas'] = $llavesRecibidasAsesor;
        $docChecklist['recibio_duplicado'] = $estadoLlaves['recibio_duplicado'];
        $docChecklist['tiene_segunda_llave'] = $estadoLlaves['tiene_segunda_llave'];
        $docChecklist['estado_duplicado_llave'] = $estadoLlaves['estado_duplicado_llave'];
        if ($tieneLlavesAsesor) {
            $documentosRecibidosAsesor[] = "Llaves del vehículo ({$llavesRecibidasAsesor})";
        }

        $observacionGeneral = trim((string) ($validated['observaciones'] ?? '')) ?: null;
        $datosChecklist = [
            'checklist_sencillo' => $validated['checklist_sencillo'],
            'checklist_documentacion' => $docChecklist,
            'documentos_recibidos_asesor' => $documentosRecibidosAsesor,
            'llaves_recibidas_asesor' => $llavesRecibidasAsesor,
            'observaciones' => $observacionGeneral,
        ];

        $claseTexto = mb_strtolower(trim((string) (
            $validacion->datos_documento['clase']
            ?? $validacion->datos_oficiales['clase']
            ?? ''
        )), 'UTF-8');
        $requierePalancas = str_contains($claseTexto, 'camion');
        $itemsFaltantesCompras = AlistamientoVehiculo::extraerItemsFaltantesParaCompras(
            $validated['checklist_sencillo'],
            [],
            $requierePalancas,
        );

        $resultadoCompras = ['total' => 0, 'nombres' => []];

        DB::transaction(function () use (
            $validacion,
            $usuario,
            $ahora,
            $datosChecklist,
            $docChecklist,
            $documentosRecibidosAsesor,
            $llavesRecibidasAsesor,
            $estadoLlaves,
            $itemsFaltantesCompras,
            $observacionGeneral,
            &$resultadoCompras,
        ): void {
            $bloqueada = ValidacionDocumento::query()
                ->whereKey($validacion->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $bloqueada->update([
                'checklist_recepcion_completado' => true,
                'checklist_recepcion_at' => $ahora,
                'checklist_recepcion_user_id' => $usuario->id,
                'checklist_recepcion_datos' => $datosChecklist,
                'cantidad_llaves_confirmadas' => max($llavesRecibidasAsesor, (int) ($bloqueada->cantidad_llaves_confirmadas ?? 0)),
                'recibio_duplicado' => $estadoLlaves['recibio_duplicado'],
                'tiene_segunda_llave' => $estadoLlaves['tiene_segunda_llave'],
                'estado_duplicado_llave' => $estadoLlaves['estado_duplicado_llave'],
            ]);

            $vehiculoExistente = Vehiculo::query()->find($bloqueada->placa);
            if ($vehiculoExistente !== null) {
                $vehiculoExistente->update([
                    'llaves_recibidas_asesor' => $llavesRecibidasAsesor,
                    'cantidad_llaves_fisicas' => max($llavesRecibidasAsesor, (int) ($vehiculoExistente->cantidad_llaves_fisicas ?? 0)),
                    'cantidad_llaves_confirmadas' => max($llavesRecibidasAsesor, (int) ($vehiculoExistente->cantidad_llaves_confirmadas ?? 0)),
                    'recibio_duplicado' => $estadoLlaves['recibio_duplicado'],
                    'tiene_segunda_llave' => $estadoLlaves['tiene_segunda_llave'],
                    'estado_duplicado_llave' => $estadoLlaves['estado_duplicado_llave'],
                    'documentos_recibidos_asesor' => $documentosRecibidosAsesor,
                    'checklist_recepcion_asesor_user_id' => $usuario->id,
                    'checklist_recepcion_asesor_at' => $ahora,
                ]);

                app(CustodiaDocumentosService::class)->registrarRecepcionDesdeChecklistVendedor(
                    $vehiculoExistente,
                    $usuario,
                    $docChecklist,
                    $ahora,
                );
            }

            $ordenExistente = AlistamientoVehiculo::query()
                ->where('validacion_documento_id', $bloqueada->id)
                ->orWhere('id_vehiculo', $bloqueada->placa)
                ->first();

            if ($ordenExistente !== null) {
                $ordenExistente->update([
                    'checklist_sencillo' => $datosChecklist['checklist_sencillo'],
                    'observaciones' => $observacionGeneral ?? $ordenExistente->observaciones,
                ]);
            }

            // Construir descripción legible del vehículo desde el expediente (aunque aún no exista en tabla vehiculos)
            $datosIngresoExp = is_array($bloqueada->datos_ingreso) ? $bloqueada->datos_ingreso : [];
            $datosDocExp = is_array($bloqueada->datos_documento) ? $bloqueada->datos_documento : [];
            $datosOficExp = is_array($bloqueada->datos_oficiales) ? $bloqueada->datos_oficiales : [];

            $marcaDesc = $vehiculoExistente?->marca?->nombre
                ?? ($datosIngresoExp['marca_nombre'] ?? null)
                ?? ($datosDocExp['marca'] ?? null)
                ?? ($datosOficExp['marca'] ?? null);
            if (($marcaDesc === null || trim((string) $marcaDesc) === '') && ! empty($datosIngresoExp['id_marca'])) {
                $marcaDesc = DB::table('marca_vehiculos')
                    ->where('id_marca', (int) $datosIngresoExp['id_marca'])
                    ->value('nombre');
            }
            $modeloDesc = $vehiculoExistente?->modelo
                ?? ($datosIngresoExp['modelo'] ?? null)
                ?? ($datosDocExp['modelo'] ?? null)
                ?? ($datosOficExp['modelo'] ?? null);
            $anioDesc = $vehiculoExistente?->anio
                ?? ($datosIngresoExp['anio'] ?? null)
                ?? ($datosDocExp['anio'] ?? null)
                ?? ($datosOficExp['anio'] ?? null);

            $vehiculoDescripcion = trim(implode(' ', array_filter([
                trim((string) ($marcaDesc ?? '')),
                trim((string) ($modeloDesc ?? '')),
                $anioDesc !== null && trim((string) $anioDesc) !== '' ? (string) $anioDesc : null,
            ]))) ?: null;

            // Conexión automática inmediata con el módulo de Compras (sin esperar ingreso a tabla vehiculos)
            $resultadoCompras = SolicitudCompraAlistamiento::sincronizarDesdeChecklistVendedor(
                $usuario,
                (string) $bloqueada->placa,
                $vehiculoExistente,
                $ordenExistente,
                $itemsFaltantesCompras,
                $observacionGeneral,
                $bloqueada,
                $vehiculoDescripcion,
            );

            if ($vehiculoExistente !== null) {
                $tipoMovimiento = Tipo_movimiento::firstOrCreate([
                    'nombre' => 'Checklist de Recepción (Vendedor)',
                ]);

                $detalleComprasTexto = $resultadoCompras['total'] > 0
                    ? ' | Enviados a Compras ('.$resultadoCompras['total'].'): '.implode(', ', $resultadoCompras['nombres'])
                    : '';

                Movimientos_vehiculo::create([
                    'id_vehiculo' => $bloqueada->placa,
                    'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => "Checklist de recepción (herramientas y estado general) completado por el Vendedor {$usuario->name} previo a carga de comprobantes. Documentos: ".($documentosRecibidosAsesor !== [] ? implode(', ', $documentosRecibidosAsesor) : 'Ninguno')." | Llaves: {$llavesRecibidasAsesor}.{$detalleComprasTexto}",
                    'fecha_movimiento' => $ahora,
                ]);
            }
        });

        if ($resultadoCompras['total'] > 0) {
            NotificacionService::enviarARol(
                ['Compras', 'Administrador'],
                [
                    'categoria' => 'compras_solicitud',
                    'prioridad' => 'media',
                    'titulo' => "Nueva solicitud a Compras desde Checklist Vendedor ({$validacion->placa})",
                    'mensaje' => "El Vendedor {$usuario->name} reportó {$resultadoCompras['total']} ítem(s) faltante(s) o con fallo en {$validacion->placa}: ".implode(', ', $resultadoCompras['nombres']).'.',
                    'url_accion' => '/compras',
                    'referencia_placa' => $validacion->placa,
                    'actor_nombre' => $usuario->name,
                ],
                $usuario->id,
            );
        }

        $mensajeExito = 'Checklist de recepción guardado: documentación y llaves registradas para Entrega-Recepción en Inventario, y comprobantes de pago habilitados.';
        if ($resultadoCompras['total'] > 0) {
            $mensajeExito .= " Se enviaron automáticamente {$resultadoCompras['total']} herramienta(s)/repuesto(s) faltante(s) al módulo de Compras para la placa {$validacion->placa}: ".implode(', ', $resultadoCompras['nombres']).'.';
        }

        return back()->with('success', $mensajeExito);
    }

    /**
     * @return array{
     *     enviado: bool,
     *     enviado_at: string|null,
     *     enviado_por: string|null,
     *     observacion: string,
     *     todos_recibidos: bool,
     *     alguno_recibido: bool,
     *     items: list<array{key: string, label: string, marcado: bool, estado: string, recibido_por: string|null, recibido_en: string|null}>,
     * }
     */
    private function construirResumenDocsFisicosAdmin(ValidacionDocumento $validacion): array
    {
        $datos = is_array($validacion->checklist_docs_fisicos_datos)
            ? $validacion->checklist_docs_fisicos_datos
            : [];

        $custodiasPorItem = collect();
        if (is_string($validacion->placa) && $validacion->placa !== '') {
            $custodiasPorItem = CustodiaDocumentoVehiculo::query()
                ->with('usuarioRecepcion:id,name')
                ->where('id_vehiculo', $validacion->placa)
                ->whereIn('item', array_keys(CustodiaDocumentoVehiculo::ITEMS_DOCS_FISICOS_ADMIN))
                ->orderByDesc('id_custodia')
                ->get()
                ->unique('item')
                ->keyBy('item');
        }

        $items = [];
        $todosRecibidos = true;
        $algunoRecibido = false;

        foreach (CustodiaDocumentoVehiculo::ITEMS_DOCS_FISICOS_ADMIN as $clave => $etiqueta) {
            /** @var CustodiaDocumentoVehiculo|null $custodia */
            $custodia = $custodiasPorItem->get($clave);
            $marcado = (bool) ($datos[$clave] ?? false) || $custodia !== null;
            $estado = $custodia?->estado ?? ($marcado && (bool) $validacion->checklist_docs_fisicos_enviado ? 'pendiente_recepcion' : 'sin_enviar');

            if ($estado === 'recibido') {
                $algunoRecibido = true;
            } else {
                $todosRecibidos = false;
            }

            $items[] = [
                'key' => $clave,
                'label' => $etiqueta,
                'marcado' => $marcado,
                'estado' => $estado,
                'recibido_por' => $custodia?->usuarioRecepcion?->name,
                'recibido_en' => $custodia?->recibido_en?->toIso8601String(),
            ];
        }

        $enviadoPorNombre = $validacion->checklist_docs_fisicos_enviado_user_id
            ? User::query()->whereKey($validacion->checklist_docs_fisicos_enviado_user_id)->value('name')
            : null;

        return [
            'enviado' => (bool) $validacion->checklist_docs_fisicos_enviado,
            'enviado_at' => $validacion->checklist_docs_fisicos_enviado_at?->toIso8601String(),
            'enviado_por' => is_string($enviadoPorNombre) ? $enviadoPorNombre : null,
            'observacion' => is_string($datos['observacion'] ?? null) ? $datos['observacion'] : '',
            'todos_recibidos' => $todosRecibidos,
            'alguno_recibido' => $algunoRecibido,
            'items' => $items,
        ];
    }

    public function enviarDocsFisicosAdmin(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);

        $categoria = strtolower(trim((string) ($validacion->categoria_ingreso ?? 'particular')));
        abort_unless(
            $categoria === 'particular',
            409,
            'El Paso 4 de entrega de documentos físicos a Administración aplica únicamente a expedientes de categoría Particular.',
        );

        $validated = $request->validate([
            'acta_entrega' => ['required', 'boolean'],
            'uafe' => ['required', 'boolean'],
            'constancia_firmada' => ['required', 'boolean'],
            'observacion' => ['nullable', 'string', 'max:500'],
        ]);

        $marcados = [];
        foreach (CustodiaDocumentoVehiculo::ITEMS_DOCS_FISICOS_ADMIN as $clave => $etiqueta) {
            if ((bool) $validated[$clave]) {
                $marcados[] = $etiqueta;
            }
        }

        if ($marcados === []) {
            throw ValidationException::withMessages([
                'acta_entrega' => 'Debes marcar al menos un documento físico para enviar a Administración.',
            ]);
        }

        $usuario = $request->user();
        $ahora = now();
        $observacion = isset($validated['observacion']) && trim((string) $validated['observacion']) !== ''
            ? trim((string) $validated['observacion'])
            : null;

        DB::transaction(function () use ($validacion, $validated, $marcados, $usuario, $ahora, $observacion): void {
            $bloqueada = ValidacionDocumento::query()
                ->whereKey($validacion->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $datosGuardar = [
                'acta_entrega' => (bool) $validated['acta_entrega'],
                'uafe' => (bool) $validated['uafe'],
                'constancia_firmada' => (bool) $validated['constancia_firmada'],
                'observacion' => $observacion,
            ];

            $bloqueada->update([
                'checklist_docs_fisicos_enviado' => true,
                'checklist_docs_fisicos_enviado_at' => $ahora,
                'checklist_docs_fisicos_enviado_user_id' => $usuario?->id,
                'checklist_docs_fisicos_datos' => $datosGuardar,
            ]);

            $vehiculo = Vehiculo::query()->find($bloqueada->placa);
            if ($vehiculo !== null) {
                app(CustodiaDocumentosService::class)->sincronizarDocsFisicosParticularHaciaAdmin(
                    $vehiculo,
                    $usuario,
                    $datosGuardar,
                    $observacion,
                    $ahora,
                );

                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Entrega de Documentos Físicos']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario?->id,
                    'descripcion' => sprintf(
                        'Documentos físicos (%s) enviados a Administración para recepción en Inventario por %s.',
                        implode(', ', $marcados),
                        $usuario?->name ?? 'Usuario',
                    ),
                    'fecha_movimiento' => $ahora,
                ]);
            }
        });

        NotificacionService::enviarARol(
            ['Administracion', 'Administración', 'Administrativo', 'Administrador'],
            [
                'categoria' => 'custodia_documentos',
                'prioridad' => 'media',
                'titulo' => "Documentos físicos enviados a Administración ({$validacion->placa})",
                'mensaje' => ($usuario?->name ?? 'Un usuario').' envió desde el Paso 4: '.implode(', ', $marcados).'. Confirma su recepción en Inventario.',
                'url_accion' => '/vehiculos/inventario',
                'referencia_placa' => $validacion->placa,
                'actor_nombre' => $usuario?->name ?? 'Usuario',
            ],
            $usuario?->id,
        );

        return back()->with('success', 'Documentos físicos enviados a Administración para confirmación de recepción en Inventario: '.implode(', ', $marcados).'.');
    }

    private function asegurarChecklistRecepcionCompletadoSiParticular(ValidacionDocumento $validacion): void
    {
        $categoria = strtolower(trim((string) ($validacion->categoria_ingreso ?? 'particular')));
        if ($categoria === 'particular' && ! (bool) $validacion->checklist_recepcion_completado) {
            throw ValidationException::withMessages([
                'checklist_recepcion' => 'El Vendedor debe completar primero el Checklist de Recepción del vehículo (herramientas y estado general) antes de habilitar la carga de comprobantes de pago.',
            ]);
        }
    }

    public function descargarComprobantePago(Request $request, ValidacionDocumento $validacion, PagoVehiculo $pago): StreamedResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);

        abort_unless($pago->validacion_documento_id === $validacion->id, 404);

        $disk = Storage::disk('local')->exists($pago->ruta_comprobante)
            ? Storage::disk('local')
            : Storage::disk(config('filesystems.default', 'r2'));

        abort_unless($disk->exists($pago->ruta_comprobante), 404);

        $extension = pathinfo($pago->ruta_comprobante, PATHINFO_EXTENSION);
        $nombreDescarga = $extension !== ''
            ? "comprobante-pago-{$validacion->placa}-{$pago->id_pago}.{$extension}"
            : "comprobante-pago-{$validacion->placa}-{$pago->id_pago}";

        return $disk->download(
            $pago->ruta_comprobante,
            $nombreDescarga,
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }

    public function registrarAbonoCuota(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);

        abort_unless(
            $validacion->estado_revision === 'aprobada',
            409,
            'Solo se pueden agregar cuotas adicionales en expedientes ya ingresados al inventario.',
        );

        $validated = $request->validate([
            'comprobante' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'monto' => ['required', 'numeric', 'gt:0'],
            'fecha_pago' => ['nullable', 'date'],
            'fecha_comprobante' => ['nullable', 'date'],
            'nombre_pagador' => ['nullable', 'string', 'max:180'],
            'beneficiario' => ['nullable', 'string', 'max:180'],
            'numero_comprobante' => ['nullable', 'string', 'max:100'],
            'banco_comprobante' => ['nullable', 'string', 'max:120'],
            'lectura_manual_forzada' => ['nullable', 'boolean'],
            'datos_ocr_comprobante' => ['nullable', 'string', 'max:4000'],
        ]);

        $datosIngreso = is_array($validacion->datos_ingreso) ? $validacion->datos_ingreso : [];
        $costoAdquisicion = round((float) ($datosIngreso['costo_adquisicion'] ?? 0), 2);
        $montoNuevo = round((float) $validated['monto'], 2);

        $ruta = $request->file('comprobante')->store("validacion-documentos/{$validacion->id}/pagos", config('filesystems.default', 'r2'));
        if ($ruta === false) {
            throw new RuntimeException('No se pudo almacenar el comprobante de la cuota.');
        }

        try {
            DB::transaction(function () use ($request, $validacion, $validated, $costoAdquisicion, $montoNuevo, $ruta): void {
                $validacionBloqueada = ValidacionDocumento::query()
                    ->whereKey($validacion->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $pagadoActual = round((float) PagoVehiculo::query()
                    ->where(function ($q) use ($validacionBloqueada): void {
                        $q->where('validacion_documento_id', $validacionBloqueada->id)
                            ->orWhere('id_vehiculo', $validacionBloqueada->placa);
                    })
                    ->sum('monto'), 2);

                if ($costoAdquisicion > 0 && ($pagadoActual + $montoNuevo) > ($costoAdquisicion + 0.01)) {
                    $saldo = max(0, round($costoAdquisicion - $pagadoActual, 2));
                    throw ValidationException::withMessages([
                        'monto' => 'El abono ($'.number_format($montoNuevo, 2).') excede el saldo pendiente ($'.number_format($saldo, 2).').',
                    ]);
                }

                $datosOcrAbono = null;
                if (is_string($validated['datos_ocr_comprobante'] ?? null) && trim($validated['datos_ocr_comprobante']) !== '') {
                    $dec = json_decode($validated['datos_ocr_comprobante'], true);
                    if (is_array($dec)) {
                        $datosOcrAbono = $dec;
                    }
                }
                $fechaCompAbono = ! empty($validated['fecha_comprobante']) ? (string) $validated['fecha_comprobante'] : null;
                $fechaPagoAbono = $fechaCompAbono ?: (! empty($validated['fecha_pago']) ? (string) $validated['fecha_pago'] : now()->format('Y-m-d'));

                $pagoCreado = PagoVehiculo::create([
                    'validacion_documento_id' => $validacionBloqueada->id,
                    'id_vehiculo' => $validacionBloqueada->placa,
                    'ruta_comprobante' => $ruta,
                    'monto' => $montoNuevo,
                    'tipo_pago' => 'cuota',
                    'fecha_pago' => $fechaPagoAbono,
                    'fecha_comprobante' => $fechaCompAbono ?? $fechaPagoAbono,
                    'nombre_pagador' => trim((string) ($validated['nombre_pagador'] ?? '')) ?: null,
                    'beneficiario' => trim((string) ($validated['beneficiario'] ?? '')) ?: null,
                    'numero_comprobante' => trim((string) ($validated['numero_comprobante'] ?? '')) ?: null,
                    'banco_comprobante' => trim((string) ($validated['banco_comprobante'] ?? '')) ?: null,
                    'lectura_manual_forzada' => (bool) ($validated['lectura_manual_forzada'] ?? false),
                    'datos_ocr_comprobante' => $datosOcrAbono,
                    'registrado_por' => $request->user()->id,
                ]);

                $vehiculoExistente = Vehiculo::query()->find($validacionBloqueada->placa);
                if ($vehiculoExistente !== null) {
                    CostoVehiculoService::registrarDesdePagoAdquisicion($vehiculoExistente, $pagoCreado);
                }

                app(ContabilidadService::class)->registrarDesdeModulo([
                    'tipo_movimiento' => 'egreso',
                    'origen_modulo' => 'Validacion Documentos',
                    'referencia_tabla' => 'pagos_vehiculos',
                    'referencia_id' => $pagoCreado->id_pago,
                    'id_vehiculo' => $validacionBloqueada->placa,
                    'user_id' => $request->user()->id,
                    'fecha_emision_factura' => $pagoCreado->fecha_pago,
                    'total_factura' => (float) $pagoCreado->monto,
                    'numero_comprobante' => $pagoCreado->numero_comprobante,
                    'fecha_hora_comprobante' => $pagoCreado->fecha_comprobante ?? $pagoCreado->fecha_pago,
                    'nombre_pagador' => $pagoCreado->nombre_pagador,
                    'beneficiario' => $pagoCreado->beneficiario,
                    'ruta_comprobante' => $pagoCreado->ruta_comprobante,
                    'estado' => 'pagado',
                    'datos_ocr_json' => is_array($pagoCreado->datos_ocr_comprobante) ? $pagoCreado->datos_ocr_comprobante : null,
                ]);

                if ($costoAdquisicion > 0 && ($pagadoActual + $montoNuevo) >= ($costoAdquisicion - 0.01)) {
                    Credito::query()
                        ->where('id_vehiculo', $validacionBloqueada->placa)
                        ->where('estado', 'pendiente')
                        ->update(['estado' => 'pagado']);
                }

                if (Vehiculo::query()->whereKey($validacionBloqueada->placa)->exists()) {
                    $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Abono de Pago']);
                    Movimientos_vehiculo::create([
                        'id_vehiculo' => $validacionBloqueada->placa,
                        'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                        'id_usuario' => $request->user()->id,
                        'descripcion' => sprintf(
                            'Registro de cuota/abono por $%s (acumulado: $%s / $%s).',
                            number_format($montoNuevo, 2, '.', ','),
                            number_format($pagadoActual + $montoNuevo, 2, '.', ','),
                            number_format($costoAdquisicion, 2, '.', ','),
                        ),
                        'fecha_movimiento' => now(),
                    ]);
                }
            });
        } catch (Throwable $exception) {
            Storage::disk(config('filesystems.default', 'r2'))->delete($ruta);
            throw $exception;
        }

        return back()->with('success', 'Cuota y comprobante registrados correctamente.');
    }

    public function escanearCedula(Request $request, ValidacionDocumento $validacion): JsonResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);

        if ($validacion->categoria_ingreso === 'empresa') {
            return response()->json([
                'success' => false,
                'message' => 'Datos respaldados por el Proveedor registrado. No aplica subida de cédula del vendedor para categoría Empresa.',
            ], 422);
        }
        set_time_limit(120);

        $request->validate([
            'documento_cedula' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);

        $archivo = $request->file('documento_cedula');
        $mimeType = $archivo->getMimeType() ?: 'image/jpeg';
        $archivoBytes = file_get_contents($archivo->getRealPath());

        if ($archivoBytes === false) {
            return response()->json([
                'success' => false,
                'message' => 'No se pudo leer el archivo de la cédula cargado.',
            ], 422);
        }

        $rutaAnterior = $validacion->ruta_cedula_cliente;
        $rutaCedula = $archivo->store('documentos/cedulas', config('filesystems.default', 'r2'));

        if ($rutaCedula === false) {
            return response()->json([
                'success' => false,
                'message' => 'No se pudo almacenar la cédula escaneada.',
            ], 500);
        }

        // Persistimos siempre el archivo privado en el expediente, incluso si Gemini falla
        $validacion->update([
            'ruta_cedula_cliente' => $rutaCedula,
        ]);

        if ($rutaAnterior !== null && $rutaAnterior !== $rutaCedula && Storage::disk(config('filesystems.default', 'r2'))->exists($rutaAnterior)) {
            Storage::disk(config('filesystems.default', 'r2'))->delete($rutaAnterior);
        }

        $cedulaUrl = route('validacion-documentos.cedula', $validacion);
        $respuestaSinOcr = static fn (string $motivo): JsonResponse => response()->json([
            'success' => true,
            'cedula_guardada' => true,
            'ocr_fallo' => true,
            'warning' => "{$motivo} El archivo de la cédula sí se almacenó correctamente en el sistema; puedes completar los datos manualmente para generar la constancia.",
            'ruta_cedula_cliente' => $rutaCedula,
            'cedula_url' => $cedulaUrl,
        ]);

        $apiKey = config('services.gemini.api_key');
        if (! is_string($apiKey) || trim($apiKey) === '') {
            return $respuestaSinOcr('Gemini no está configurado (GEMINI_API_KEY ausente).');
        }

        $base64Data = null;
        if (str_starts_with($mimeType, 'image/') && function_exists('imagecreatefromstring')) {
            $imgRaw = @imagecreatefromstring($archivoBytes);
            if ($imgRaw !== false) {
                $ancho = imagesx($imgRaw);
                $alto = imagesy($imgRaw);
                if ($ancho > 1800) {
                    $nuevoAncho = 1800;
                    $nuevoAlto = (int) floor(($alto / $ancho) * $nuevoAncho);
                    $imgResized = imagecreatetruecolor($nuevoAncho, $nuevoAlto);
                    imagecopyresampled($imgResized, $imgRaw, 0, 0, 0, 0, $nuevoAncho, $nuevoAlto, $ancho, $alto);
                    imagedestroy($imgRaw);
                    $imgRaw = $imgResized;
                }

                ob_start();
                imagejpeg($imgRaw, null, 92);
                $jpegNitido = ob_get_clean();
                imagedestroy($imgRaw);

                if ($jpegNitido) {
                    $base64Data = base64_encode($jpegNitido);
                    $mimeType = 'image/jpeg';
                }
            }
        }

        if ($base64Data === null) {
            $base64Data = base64_encode($archivoBytes);
        }

        $prompt = 'Analiza esta cédula de identidad de Ecuador (anverso y/o reverso). '
            .'Extrae únicamente los datos visibles del titular; no inventes ni deduzcas información que no aparezca. '
            .'Devuelve únicamente un objeto JSON válido con estas claves exactas: '
            .'{"nombre_completo": "", "cedula": "", "estado_civil": "", "es_casado": false, "nombre_conyuge": ""}. '
            .'En "nombre_completo" coloca nombres y apellidos completos en mayúsculas tal como figuran en la cédula. '
            .'En "cedula" coloca el número de cédula de 10 dígitos sin espacios ni guiones. '
            .'En "estado_civil" coloca el estado civil exacto (ej. SOLTERO, CASADO, DIVORCIADO, VIUDO, UNIÓN DE HECHO). '
            .'Pon "es_casado" en true únicamente si el estado civil es CASADO o UNIÓN DE HECHO (en caso contrario false). '
            .'En "nombre_conyuge" coloca el nombre completo del cónyuge si aparece visible en la cédula; si no aparece o no aplica, devuelve cadena vacía.';

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt],
                        [
                            'inline_data' => [
                                'mime_type' => $mimeType,
                                'data' => $base64Data,
                            ],
                        ],
                    ],
                ],
            ],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'temperature' => 0.0,
            ],
        ];

        try {
            $respuestaGemini = $this->ejecutarEscaneoGemini($apiKey, $payload);
        } catch (Throwable $exception) {
            Log::warning('Error al escanear cédula con escanear_gemini.cjs (archivo conservado en disco privado).', [
                'validacion_id' => $validacion->id,
                'exception' => $exception->getMessage(),
            ]);

            return $respuestaSinOcr('Gemini no respondió al intentar analizar la cédula ('.$exception->getMessage().').');
        }

        if (isset($respuestaGemini['error']['message'])) {
            return $respuestaSinOcr('Gemini devolvió un error al analizar la cédula ('.$respuestaGemini['error']['message'].').');
        }

        $textoJson = $respuestaGemini['candidates'][0]['content']['parts'][0]['text'] ?? null;
        if (! is_string($textoJson) || trim($textoJson) === '') {
            return $respuestaSinOcr('Gemini no devolvió datos legibles de la cédula.');
        }

        $textoLimpio = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($textoJson)) ?? trim($textoJson);
        $datosExtraidos = json_decode($textoLimpio, true);

        if (! is_array($datosExtraidos)) {
            return $respuestaSinOcr('La respuesta de Gemini no tuvo un formato JSON válido.');
        }

        $estadoCivil = strtoupper(trim((string) ($datosExtraidos['estado_civil'] ?? '')));
        $esCasado = filter_var($datosExtraidos['es_casado'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || str_contains($estadoCivil, 'CASAD')
            || str_contains($estadoCivil, 'UNION');

        $datosCedula = [
            'nombre_completo' => strtoupper(trim((string) ($datosExtraidos['nombre_completo'] ?? ''))),
            'cedula' => preg_replace('/[^0-9]/', '', (string) ($datosExtraidos['cedula'] ?? '')) ?? '',
            'estado_civil' => $estadoCivil,
            'es_casado' => $esCasado,
            'nombre_conyuge' => $esCasado ? strtoupper(trim((string) ($datosExtraidos['nombre_conyuge'] ?? ''))) : '',
            'cedula_conyuge' => '',
        ];

        if ($datosCedula['nombre_completo'] === '' && $datosCedula['cedula'] === '') {
            return $respuestaSinOcr('Gemini no pudo extraer el nombre ni el número de cédula del documento.');
        }

        $validacion->update([
            'datos_cedula_cliente' => $datosCedula,
        ]);

        return response()->json([
            'success' => true,
            'cedula_guardada' => true,
            'ocr_fallo' => false,
            'ruta_cedula_cliente' => $rutaCedula,
            'datos_cedula_cliente' => $datosCedula,
            'cedula_url' => $cedulaUrl,
        ]);
    }

    public function generarConstancia(Request $request, ValidacionDocumento $validacion): JsonResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);

        if ($validacion->categoria_ingreso === 'empresa') {
            return response()->json([
                'success' => false,
                'message' => 'Datos respaldados por el Proveedor registrado. No aplica generación de constancia para categoría Empresa.',
            ], 422);
        }
        abort_unless(
            $validacion->estado_revision === 'aprobada',
            409,
            'Debes subir el comprobante de pago antes de generar la constancia.',
        );

        $validated = $request->validate([
            'nombre_completo' => ['required', 'string', 'max:200'],
            'cedula' => ['required', 'string', 'max:30'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'direccion' => ['nullable', 'string', 'max:200'],
            'estado_civil' => ['nullable', 'string', 'max:60'],
            'es_casado' => ['required', 'boolean'],
            'nombre_conyuge' => ['nullable', 'string', 'max:200', 'required_if:es_casado,true'],
            'cedula_conyuge' => ['nullable', 'string', 'max:30'],
        ]);

        $plantilla = storage_path('app/plantillas/Contrato_compra_venta_vehiculo_editable.docx');
        if (! is_file($plantilla)) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró la plantilla Contrato_compra_venta_vehiculo_editable.docx en storage/app/plantillas/.',
            ], 500);
        }

        $validacion->loadMissing(['pagos', 'credito']);
        $vehiculoDatos = $this->resolverDatosVehiculoContrato($validacion);
        $descuentoMultasInfo = $this->resolverDescuentoMultasExpediente($validacion);
        $tieneDescuentoMultas = $descuentoMultasInfo['tiene_descuento_multas'] && $descuentoMultasInfo['descuento_multas'] > 0;
        $descuentoMultas = $tieneDescuentoMultas ? $descuentoMultasInfo['descuento_multas'] : 0.0;

        $nombreCompleto = mb_strtoupper(trim($validated['nombre_completo']), 'UTF-8');
        $cedula = trim($validated['cedula']);
        $estadoCivil = mb_strtoupper(trim((string) ($validated['estado_civil'] ?? '')), 'UTF-8');
        $esCasado = (bool) $validated['es_casado'];
        $nombreConyuge = $esCasado ? mb_strtoupper(trim((string) ($validated['nombre_conyuge'] ?? '')), 'UTF-8') : '';
        $cedulaConyuge = $esCasado ? trim((string) ($validated['cedula_conyuge'] ?? '')) : '';

        $ahora = Carbon::now();
        $meses = [
            1 => 'enero',
            2 => 'febrero',
            3 => 'marzo',
            4 => 'abril',
            5 => 'mayo',
            6 => 'junio',
            7 => 'julio',
            8 => 'agosto',
            9 => 'septiembre',
            10 => 'octubre',
            11 => 'noviembre',
            12 => 'diciembre',
        ];
        $diaNum = (int) $ahora->format('j');
        $anioNum = (int) $ahora->format('Y');
        $mesNombre = $meses[(int) $ahora->format('n')] ?? $ahora->format('F');

        $costoAdquisicion = (float) ($vehiculoDatos['costo_adquisicion'] ?? 0);
        $costoFormateado = number_format($costoAdquisicion, 2, '.', ',');
        $costoLetras = $this->montoALetras($costoAdquisicion);

        $rutaRelativa = sprintf(
            'documentos/contratos/Constancia_de_compra_%s_%s.docx',
            preg_replace('/[^A-Z0-9]/i', '', $validacion->placa) ?: $validacion->id,
            $ahora->format('Ymd_His'),
        );

        try {
            $template = new TemplateProcessor($plantilla);
            $template->setValue('dia_letras', $this->numeroALetras($diaNum));
            $template->setValue('dia', (string) $diaNum);
            $template->setValue('mes', $mesNombre);
            $template->setValue('anio_letra', $this->numeroALetras($anioNum));
            $template->setValue('anio', (string) $anioNum);

            $template->setValue('cliente', $nombreCompleto);
            $template->setValue('ci_cliente', $cedula);

            // Primera ocurrencia (cláusula PRIMERA) y segunda ocurrencia (bloque de firma del cónyuge)
            $textoConyugeClausula = $esCasado && $nombreConyuge !== '' ? "y su cónyuge {$nombreConyuge}" : '';
            $textoConyugeFirma = $esCasado ? $nombreConyuge : '';
            $template->setValue('esta_casado', $textoConyugeClausula, 1);
            $template->setValue('esta_casado', $textoConyugeFirma, 1);
            $template->setValue('ci_esta_casado', $esCasado ? $cedulaConyuge : '');

            $template->setValue('marca_vehiculo', (string) ($vehiculoDatos['marca'] ?? ''));
            $template->setValue('modelo_vehiculo ', (string) ($vehiculoDatos['modelo'] ?? ''));
            $template->setValue('modelo_vehiculo', (string) ($vehiculoDatos['modelo'] ?? ''));
            $template->setValue('anio_vehiculo ', (string) ($vehiculoDatos['anio'] ?? ''));
            $template->setValue('anio_vehiculo', (string) ($vehiculoDatos['anio'] ?? ''));
            $template->setValue('color_vehiculo ', (string) ($vehiculoDatos['color'] ?? ''));
            $template->setValue('color_vehiculo', (string) ($vehiculoDatos['color'] ?? ''));
            $template->setValue('chasis_vehiculo ', (string) ($vehiculoDatos['chasis'] ?? ''));
            $template->setValue('chasis_vehiculo', (string) ($vehiculoDatos['chasis'] ?? ''));
            $template->setValue('motor_vehiculo ', (string) ($vehiculoDatos['motor'] ?? ''));
            $template->setValue('motor_vehiculo', (string) ($vehiculoDatos['motor'] ?? ''));
            $template->setValue('id_vehiculo', (string) ($vehiculoDatos['id_vehiculo'] ?? $validacion->placa));

            $template->setValue('costo_adquisicion', $costoFormateado);
            $template->setValue('costo_letras', $costoLetras);

            $clausulasPagos = $this->construirClausulasPagoConstancia(
                $validacion,
                $costoAdquisicion,
                $tieneDescuentoMultas,
                $descuentoMultas,
                $nombreCompleto,
            );
            $debeInyectarDetallePagos = $validacion->pagos->isNotEmpty()
                || $validacion->credito !== null
                || $tieneDescuentoMultas;

            $tempFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'Constancia_de_compra_'.bin2hex(random_bytes(8)).'.docx';
            try {
                $template->saveAs($tempFile);
                if ($debeInyectarDetallePagos && $clausulasPagos !== []) {
                    $this->inyectarClausulasPagosEnDocx($tempFile, $clausulasPagos);
                }
                $contenidoDocx = file_get_contents($tempFile);
                if (! is_string($contenidoDocx) || $contenidoDocx === '') {
                    throw new RuntimeException('No se pudo leer el archivo temporal del contrato generado.');
                }
                if (! Storage::disk(config('filesystems.default', 'r2'))->put($rutaRelativa, $contenidoDocx)) {
                    throw new RuntimeException('No se pudo almacenar el contrato en el disco configurado.');
                }
            } finally {
                @unlink($tempFile);
            }
        } catch (Throwable $exception) {
            Log::error('Error al generar contrato Word con PhpWord.', [
                'validacion_id' => $validacion->id,
                'exception' => $exception->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'No se pudo generar el documento Word del contrato: '.$exception->getMessage(),
            ], 500);
        }

        $rutaAnterior = $validacion->ruta_contrato_generado;
        $telefono = trim((string) ($validated['telefono'] ?? ''));
        $direccion = trim((string) ($validated['direccion'] ?? ''));

        $datosCedulaActualizados = [
            'nombre_completo' => $nombreCompleto,
            'cedula' => $cedula,
            'telefono' => $telefono,
            'direccion' => $direccion,
            'estado_civil' => $estadoCivil,
            'es_casado' => $esCasado,
            'nombre_conyuge' => $nombreConyuge,
            'cedula_conyuge' => $cedulaConyuge,
        ];

        $validacion->update([
            'datos_cedula_cliente' => $datosCedulaActualizados,
            'ruta_contrato_generado' => $rutaRelativa,
        ]);

        // Sincroniza al cliente vendedor en `clientes` (Vendedor / Ambos) y lo enlaza al vehículo
        $clienteVendedor = Cliente::sincronizarConRol(
            $cedula,
            [
                'nombre_completo' => $nombreCompleto,
                'telefono' => $telefono,
                'direccion' => $direccion,
                'ruta_cedula' => is_string($validacion->ruta_cedula_cliente) ? $validacion->ruta_cedula_cliente : '',
            ],
            TipoCliente::VENDEDOR,
        );

        Vehiculo::query()
            ->whereKey($validacion->placa)
            ->update(['id_cliente_vendedor' => $clienteVendedor->id_cliente]);

        // Registra únicamente la Constancia de compra (nunca sobreescribe el Contrato legal en ruta_contrato)
        Documentos_vehiculo::query()
            ->where('id_vehiculo', $validacion->placa)
            ->update([
                'ruta_constancia' => $rutaRelativa,
            ]);

        if ($rutaAnterior !== null && $rutaAnterior !== $rutaRelativa) {
            Storage::disk(config('filesystems.default', 'r2'))->delete($rutaAnterior);
        }

        return response()->json([
            'success' => true,
            'ruta_contrato_generado' => $rutaRelativa,
            'contrato_url' => route('validacion-documentos.contrato', $validacion),
            'datos_cedula_cliente' => $datosCedulaActualizados,
        ]);
    }

    public function descargarContrato(Request $request, ValidacionDocumento $validacion): StreamedResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);

        abort_unless(
            $validacion->ruta_contrato_generado !== null
                && Storage::disk(config('filesystems.default', 'r2'))->exists($validacion->ruta_contrato_generado),
            404,
        );

        return Storage::disk(config('filesystems.default', 'r2'))->download(
            $validacion->ruta_contrato_generado,
            "Constancia_de_compra_{$validacion->placa}.docx",
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }

    public function descargarCedula(Request $request, ValidacionDocumento $validacion): StreamedResponse
    {
        $this->asegurarAccesoExpediente($request->user(), $validacion);

        abort_unless(
            $validacion->ruta_cedula_cliente !== null
                && Storage::disk(config('filesystems.default', 'r2'))->exists($validacion->ruta_cedula_cliente),
            404,
        );

        $extension = pathinfo($validacion->ruta_cedula_cliente, PATHINFO_EXTENSION);
        $nombreDescarga = $extension !== ''
            ? "cedula-cliente-{$validacion->placa}.{$extension}"
            : "cedula-cliente-{$validacion->placa}";

        return Storage::disk(config('filesystems.default', 'r2'))->download(
            $validacion->ruta_cedula_cliente,
            $nombreDescarga,
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }

    private function puedeAprobarCredito(User $user): bool
    {
        return $user->hasAnyRole(['Administrador', 'Administracion', 'Administración', 'Administrativo']);
    }

    /**
     * Construye el plan de cuotas del crédito de adquisición (misma estructura que MisVentas).
     *
     * @param  array<string, mixed>  $validated
     * @return array{modalidad: string, plan: list<array<string, mixed>>, meses: int, fecha_siguiente_pago: string, fecha_final: string, monto_inicial: float, monto_financiado: float, id_tasa_interes: int|null}
     */
    private function construirPlanCreditoAdquisicion(array $validated, float $costoAdquisicion, float $montoInicial): array
    {
        $montoFinanciado = max(0.0, round($costoAdquisicion - $montoInicial, 2));
        $modalidad = (string) $validated['modalidad_credito'];
        $idTasa = null;
        $plan = [];

        if ($modalidad === 'mayor_6_meses') {
            $meses = (int) $validated['meses_credito'];
            $fechaBase = Carbon::parse($validated['fecha_siguiente_pago']);
            $cuotaMensual = isset($validated['cuota_mensual']) && $validated['cuota_mensual'] !== ''
                ? round((float) $validated['cuota_mensual'], 2)
                : null;

            $tasaBasePct = 1.7;
            $tasaMes13Pct = 1.5;
            if ($cuotaMensual === null && Schema::hasTable('tasas_interes')) {
                $tasa = ! empty($validated['id_tasa_interes'])
                    ? TasaInteres::query()->find((int) $validated['id_tasa_interes'])
                    : TasaInteres::query()->where('activo', true)->orderBy('id_tasa_interes')->first();
                if ($tasa !== null) {
                    $idTasa = $tasa->id_tasa_interes;
                    if ((float) $tasa->tasa_mensual > 0) {
                        $tasaBasePct = (float) $tasa->tasa_mensual;
                    }
                    if ($tasa->tasa_mensual_desde_mes_13 !== null) {
                        $tasaMes13Pct = (float) $tasa->tasa_mensual_desde_mes_13;
                    }
                }
            }

            if ($cuotaMensual !== null && $montoFinanciado > 0 && round($cuotaMensual * $meses, 2) < $montoFinanciado - 0.009) {
                throw ValidationException::withMessages([
                    'cuota_mensual' => sprintf(
                        'La cuota mensual × meses ($%s) no cubre el saldo a financiar ($%s).',
                        number_format($cuotaMensual * $meses, 2, '.', ','),
                        number_format($montoFinanciado, 2, '.', ','),
                    ),
                ]);
            }

            $capitalBase = round($montoFinanciado / $meses, 2);
            for ($i = 0; $i < $meses; $i++) {
                $numero = $i + 1;
                $capital = ($i === $meses - 1)
                    ? max(0.0, round($montoFinanciado - ($capitalBase * ($meses - 1)), 2))
                    : $capitalBase;

                if ($cuotaMensual !== null) {
                    $valor = $cuotaMensual;
                    $interes = max(0.0, round($valor - $capital, 2));
                } else {
                    $tasaAplicada = $numero <= 12 ? $tasaBasePct : $tasaMes13Pct;
                    $interes = round($montoFinanciado * ($tasaAplicada / 100), 2);
                    $valor = round($capital + $interes, 2);
                }

                $plan[] = [
                    'numero' => $numero,
                    'monto' => $valor,
                    'monto_capital' => $capital,
                    'monto_interes' => $interes,
                    'fecha_vencimiento' => $fechaBase->copy()->addMonthsNoOverflow($i)->toDateString(),
                ];
            }
        } else {
            $suma = 0.0;
            foreach (array_values($validated['cuotas_credito']) as $idx => $item) {
                $monto = round((float) $item['monto'], 2);
                $suma = round($suma + $monto, 2);
                $plan[] = [
                    'numero' => $idx + 1,
                    'monto' => $monto,
                    'fecha_vencimiento' => Carbon::parse($item['fecha_vencimiento'])->toDateString(),
                ];
            }

            if ($montoFinanciado > 0 && abs($suma - $montoFinanciado) > 0.009) {
                throw ValidationException::withMessages([
                    'cuotas_credito' => sprintf(
                        'La suma de las cuotas del crédito ($%s) debe coincidir exactamente con el saldo a financiar ($%s).',
                        number_format($suma, 2, '.', ','),
                        number_format($montoFinanciado, 2, '.', ','),
                    ),
                ]);
            }
        }

        $fechas = array_column($plan, 'fecha_vencimiento');
        sort($fechas);

        return [
            'modalidad' => $modalidad,
            'plan' => $plan,
            'meses' => count($plan),
            'fecha_siguiente_pago' => (string) $fechas[0],
            'fecha_final' => (string) $fechas[count($fechas) - 1],
            'monto_inicial' => $montoInicial,
            'monto_financiado' => $montoFinanciado,
            'id_tasa_interes' => $idTasa,
        ];
    }

    /**
     * Crea la cabecera en `creditos` y sus `cuotas_credito` en estado pendiente de aprobación.
     *
     * @param  array<string, mixed>  $planCredito
     */
    private function persistirCreditoAdquisicion(
        ValidacionDocumento $validacion,
        array $planCredito,
        float $costoAdquisicion,
        ?string $observaciones,
        int $userId,
    ): Credito {
        $totalPlan = round(array_reduce(
            $planCredito['plan'],
            static fn (float $acc, array $item): float => $acc + (float) $item['monto'],
            0.0,
        ), 2);

        $datos = [
            'validacion_documento_id' => $validacion->id,
            'id_vehiculo' => $validacion->placa,
            'modalidad' => $planCredito['modalidad'] === 'mayor_6_meses' ? 'credito_mayor_6_meses' : 'credito',
            'id_tasa_interes' => $planCredito['id_tasa_interes'],
            'user_id' => $userId,
            'monto_total' => $costoAdquisicion,
            'monto_inicial' => $planCredito['monto_inicial'],
            'monto_financiado' => $planCredito['monto_financiado'],
            'saldo_pendiente' => $totalPlan,
            'numero_cuotas' => $planCredito['meses'],
            'fecha_inicio' => now()->toDateString(),
            'fecha_vencimiento' => $planCredito['fecha_final'],
            'fecha_vencimiento_final' => $planCredito['fecha_final'],
            'estado' => 'pendiente_aprobacion_credito',
            'observaciones' => $observaciones,
            'registrado_por' => $userId,
        ];

        $datos = array_filter(
            $datos,
            static fn (string $columna): bool => Schema::hasColumn('creditos', $columna),
            ARRAY_FILTER_USE_KEY,
        );

        $credito = Credito::create($datos);

        app(ContabilidadService::class)->registrarDesdeModulo([
            'tipo_movimiento' => 'cxp',
            'origen_modulo' => 'Validacion Documentos',
            'referencia_tabla' => 'creditos',
            'referencia_id' => $credito->id_credito,
            'id_vehiculo' => $validacion->placa,
            'user_id' => $userId,
            'fecha_emision_factura' => now()->toDateString(),
            'total_factura' => round((float) $planCredito['monto_financiado'], 2),
            'estado' => 'pendiente',
        ]);

        $tieneIdVenta = Schema::hasColumn('cuotas_credito', 'id_venta');
        $interesTotal = max(0.0, round($totalPlan - $planCredito['monto_financiado'], 2));
        $interesRestante = $interesTotal;
        $numeroCuotas = max(1, count($planCredito['plan']));

        foreach (array_values($planCredito['plan']) as $idx => $item) {
            $valorCuota = round((float) $item['monto'], 2);

            if (isset($item['monto_capital'], $item['monto_interes'])) {
                $capital = round((float) $item['monto_capital'], 2);
                $interes = round((float) $item['monto_interes'], 2);
            } elseif ($interesTotal <= 0.009) {
                $interes = 0.0;
                $capital = $valorCuota;
            } elseif ($idx === $numeroCuotas - 1) {
                $interes = max(0.0, round($interesRestante, 2));
                $capital = max(0.0, round($valorCuota - $interes, 2));
            } else {
                $proporcion = $totalPlan > 0 ? ($valorCuota / $totalPlan) : (1 / $numeroCuotas);
                $interes = min($valorCuota, round($interesTotal * $proporcion, 2));
                $capital = max(0.0, round($valorCuota - $interes, 2));
                $interesRestante = round($interesRestante - $interes, 2);
            }

            $datosCuota = [
                'id_credito' => $credito->id_credito,
                'numero_cuota' => (int) ($item['numero'] ?? ($idx + 1)),
                'fecha_vencimiento' => $item['fecha_vencimiento'],
                'monto_capital' => $capital,
                'monto_interes' => $interes,
                'monto_mora' => 0.0,
                'valor_cuota' => $valorCuota,
                'monto_pagado' => 0.0,
                'fecha_pago_real' => null,
                'estado' => 'pendiente',
            ];
            if ($tieneIdVenta) {
                $datosCuota['id_venta'] = null;
            }

            CuotaCredito::create($datosCuota);
        }

        return $credito;
    }

    /**
     * Aprueba o rechaza el crédito de adquisición pendiente y lo registra en el Kardex.
     */
    public function decidirCredito(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        abort_unless(
            $this->puedeAprobarCredito($request->user()),
            403,
            'Solo el área Administrativa o el Administrador puede aprobar o rechazar solicitudes de crédito.',
        );

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['aprobado', 'rechazado'])],
            'comentario_aprobacion_credito' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $validacion, $validated): void {
            $credito = Credito::query()
                ->where('validacion_documento_id', $validacion->id)
                ->where('estado', 'pendiente_aprobacion_credito')
                ->latest('id_credito')
                ->lockForUpdate()
                ->first();

            abort_if($credito === null, 409, 'No existe un crédito pendiente de aprobación para este expediente.');

            $esAprobado = $validated['decision'] === 'aprobado';
            $comentario = trim((string) ($validated['comentario_aprobacion_credito'] ?? ''));

            $credito->update([
                'estado' => $esAprobado ? 'activo' : 'cancelado',
                'user_id' => $request->user()->id,
            ]);

            $etiqueta = $credito->modalidad === 'credito_mayor_6_meses'
                ? 'Crédito > 6 meses'
                : 'Crédito personalizado';

            $tipoMovimiento = Tipo_movimiento::firstOrCreate([
                'nombre' => $esAprobado ? "Aprobación de {$etiqueta}" : "Rechazo de {$etiqueta}",
            ]);

            Movimientos_vehiculo::create([
                'id_vehiculo' => $credito->id_vehiculo ?? $validacion->placa,
                'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                'id_usuario' => $request->user()->id,
                'descripcion' => sprintf(
                    '%s de adquisición %s por %s.%s',
                    $etiqueta,
                    $esAprobado ? 'aprobado' : 'rechazado',
                    $request->user()->name,
                    $comentario !== '' ? ' Comentario: '.$comentario : '',
                ),
                'fecha_movimiento' => now(),
            ]);
        });

        return back()->with(
            'success',
            $validated['decision'] === 'aprobado' ? 'Crédito aprobado correctamente.' : 'Crédito rechazado.',
        );
    }

    private function resolverProveedorExpediente(ValidacionDocumento $validacion): ?Proveedor
    {
        $datosIngreso = is_array($validacion->datos_ingreso) ? $validacion->datos_ingreso : [];
        $idProveedor = isset($datosIngreso['id_proveedor']) && is_numeric($datosIngreso['id_proveedor'])
            ? (int) $datosIngreso['id_proveedor']
            : null;

        if ($idProveedor === null && $validacion->loteProveedor?->id_proveedor !== null) {
            $idProveedor = (int) $validacion->loteProveedor->id_proveedor;
        }

        if ($idProveedor === null && is_string($validacion->placa) && $validacion->placa !== '') {
            $idProveedorVeh = Vehiculo::query()
                ->whereKey($validacion->placa)
                ->value('id_proveedor');
            if (is_numeric($idProveedorVeh)) {
                $idProveedor = (int) $idProveedorVeh;
            }
        }

        if ($idProveedor === null) {
            return null;
        }

        $columnas = ['id_proveedor', 'nombre'];
        if (Schema::hasColumn('proveedores', 'es_tipo_banco')) {
            $columnas[] = 'es_tipo_banco';
        }

        return Proveedor::query()
            ->where('id_proveedor', $idProveedor)
            ->first($columnas);
    }

    private function asegurarAccesoExpediente(
        ?User $user,
        ValidacionDocumento $validacion,
        bool $requiereGestionAdmin = false,
    ): void {
        abort_unless($user !== null, 403, 'No autorizado.');
        abort_unless($validacion->estado_revision !== 'borrador', 404);

        if (
            $this->debeOcultarEmpresaParaUsuario($user)
            && strtolower(trim((string) ($validacion->categoria_ingreso ?? 'particular'))) === 'empresa'
        ) {
            abort(403, 'No autorizado.');
        }

        if ($requiereGestionAdmin && ! $this->puedeAprobarORechazar($user)) {
            abort(403, 'Solo Administración o Administrador puede realizar esta acción.');
        }
    }

    private function debeOcultarEmpresaParaUsuario(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->hasRole('Vendedor')
            && ! $user->hasAnyRole(array_merge(self::ROLES_ADMINISTRATIVOS, ['Documentacion', 'Documentación']));
    }

    private function puedeAprobarORechazar(User $user): bool
    {
        return $user->hasAnyRole(self::ROLES_ADMINISTRATIVOS)
            || $user->can('aprobar o rechazar solicitudes de compra');
    }

    private function puedeMarcarListoParaRetirar(User $user): bool
    {
        return $user->hasAnyRole(self::ROLES_ADMINISTRATIVOS)
            || $user->can('aprobar o rechazar solicitudes de compra');
    }

    public function marcarListoParaRetirar(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        abort_unless(
            $this->puedeMarcarListoParaRetirar($request->user()),
            403,
            'Solo Administración o Administrador puede marcar el vehículo como Listo para retirar.',
        );

        abort_unless(
            in_array($validacion->categoria_ingreso, ['empresa', 'nuevos'], true),
            422,
            'Esta acción aplica únicamente a expedientes de categoría Empresa o Nuevos.',
        );

        if ($validacion->categoria_ingreso !== 'empresa') {
            $tienePagoRegistrado = $validacion->ruta_comprobante_pago !== null
                || (is_string($validacion->ruta_factura) && trim($validacion->ruta_factura) !== '')
                || $validacion->pagos()->exists()
                || $validacion->credito()->exists();

            if ($validacion->estado_revision !== 'aprobada' || ! $tienePagoRegistrado) {
                throw ValidationException::withMessages([
                    'listo_para_retirar' => 'Disponible después de aprobar el expediente y registrar el comprobante de pago o la factura correspondiente.',
                ]);
            }
        }

        $yaExistia = false;
        $usuarioId = $request->user()->id;
        $ahora = now();

        DB::transaction(function () use ($validacion, $usuarioId, $ahora, &$yaExistia): void {
            $validacionBloqueada = ValidacionDocumento::query()
                ->whereKey($validacion->id)
                ->lockForUpdate()
                ->firstOrFail();

            $ordenExistente = AlistamientoVehiculo::query()
                ->where('validacion_documento_id', $validacionBloqueada->id)
                ->lockForUpdate()
                ->first();

            if ($ordenExistente !== null && $ordenExistente->estado !== 'pendiente_validacion_documental') {
                $yaExistia = true;

                return;
            }

            $datosIngreso = is_array($validacionBloqueada->datos_ingreso) ? $validacionBloqueada->datos_ingreso : [];
            $lugarRetiro = $validacionBloqueada->lugar_retiro
                ?? (is_string($datosIngreso['lugar_retiro'] ?? null) ? trim($datosIngreso['lugar_retiro']) : null);
            $idVehiculoExistente = Vehiculo::query()->whereKey($validacionBloqueada->placa)->value('id_vehiculo');

            if ($ordenExistente !== null) {
                $ordenExistente->update([
                    'id_vehiculo' => $ordenExistente->id_vehiculo ?? (is_string($idVehiculoExistente) ? $idVehiculoExistente : null),
                    'placa_referencia' => $validacionBloqueada->placa,
                    'lugar_retiro' => ($lugarRetiro !== null && $lugarRetiro !== '') ? $lugarRetiro : $ordenExistente->lugar_retiro,
                    'estado' => 'listo_para_retirar',
                    'fecha_inicio' => $ahora,
                ]);
            } else {
                AlistamientoVehiculo::create([
                    'validacion_documento_id' => $validacionBloqueada->id,
                    'id_vehiculo' => is_string($idVehiculoExistente) ? $idVehiculoExistente : null,
                    'placa_referencia' => $validacionBloqueada->placa,
                    'conductor_user_id' => null,
                    'user_id' => null,
                    'lugar_retiro' => $lugarRetiro !== '' ? $lugarRetiro : null,
                    'estado' => 'listo_para_retirar',
                    'fecha_inicio' => $ahora,
                ]);
            }

            $validacionBloqueada->update([
                'listo_retiro_confirmado_por' => $usuarioId,
                'listo_retiro_confirmado_en' => $ahora,
            ]);

            if (is_string($idVehiculoExistente)) {
                $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Listo para Retirar']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $idVehiculoExistente,
                    'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                    'id_usuario' => $usuarioId,
                    'descripcion' => 'Confirmado manualmente como Listo para Retirar y enviado a Alistamiento para asignar Conductor.',
                    'fecha_movimiento' => $ahora,
                ]);
            }
        });

        if (! $yaExistia) {
            NotificacionService::enviarARol(
                ['Alistamiento', 'Jefe de Alistamiento'],
                [
                    'categoria' => 'alistamiento_retiro',
                    'prioridad' => 'alta',
                    'titulo' => "Vehículo listo para retirar ({$validacion->placa})",
                    'mensaje' => "El expediente #{$validacion->id} fue confirmado como Listo para retirar. Asigna un Conductor en Alistamiento.",
                    'url_accion' => '/alistamiento',
                    'referencia_placa' => $validacion->placa,
                    'actor_nombre' => $request->user()->name,
                ],
                $request->user()->id,
            );
        }

        return back()->with(
            'success',
            $yaExistia
                ? "El vehículo {$validacion->placa} ya fue enviado a Alistamiento en estado Listo para retirar."
                : "Vehículo {$validacion->placa} marcado como Listo para retirar y enviado a Alistamiento para asignar Conductor.",
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function ejecutarEscaneoGemini(string $apiKey, array $payload): array
    {
        $scriptPath = base_path('escanear_gemini.cjs');
        if (! is_file($scriptPath)) {
            throw new RuntimeException('No se encontró el script escanear_gemini.cjs en la raíz del proyecto.');
        }

        $token = bin2hex(random_bytes(12));
        $archivoEntrada = storage_path("app/gemini_in_{$token}.json");
        $archivoSalida = storage_path("app/gemini_out_{$token}.json");

        try {
            $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);
            if ($jsonPayload === false || file_put_contents($archivoEntrada, $jsonPayload) === false) {
                throw new RuntimeException('No se pudo crear el archivo temporal de entrada para Gemini.');
            }

            $comando = sprintf(
                'node %s %s %s %s 2>&1',
                escapeshellarg($scriptPath),
                escapeshellarg($apiKey),
                escapeshellarg($archivoEntrada),
                escapeshellarg($archivoSalida),
            );

            $salida = [];
            $codigo = 0;
            exec($comando, $salida, $codigo);

            if (! is_file($archivoSalida)) {
                throw new RuntimeException(
                    'escanear_gemini.cjs no generó archivo de salida (código '.$codigo.').',
                );
            }

            $contenido = file_get_contents($archivoSalida);
            $decodificado = is_string($contenido) ? json_decode($contenido, true) : null;

            if (! is_array($decodificado)) {
                throw new RuntimeException('La salida de escanear_gemini.cjs no es un JSON válido.');
            }

            return $decodificado;
        } finally {
            @unlink($archivoEntrada);
            @unlink($archivoSalida);
        }
    }

    /**
     * @param  array<string, mixed>|null  $datosIngresoParaVista
     * @return array<string, mixed>
     */
    private function resolverDatosVehiculoContrato(
        ValidacionDocumento $validacion,
        ?array $datosIngresoParaVista = null,
    ): array {
        $vehiculo = Vehiculo::query()
            ->with(['marca', 'color'])
            ->find($validacion->placa);

        if ($vehiculo !== null) {
            return [
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'marca' => $vehiculo->marca?->nombre ?? '',
                'modelo' => $vehiculo->modelo ?? '',
                'anio' => $vehiculo->anio ?? '',
                'color' => $vehiculo->color?->nombre ?? '',
                'chasis' => $vehiculo->chasis ?? '',
                'motor' => $vehiculo->motor ?? '',
                'costo_adquisicion' => $vehiculo->costo_adquisicion ?? 0,
                'tiene_descuento_multas' => (bool) ($vehiculo->tiene_descuento_multas ?? false),
                'descuento_multas' => round((float) ($vehiculo->descuento_multas ?? 0), 2),
            ];
        }

        $datosIngreso = is_array($validacion->datos_ingreso) ? $validacion->datos_ingreso : [];
        $marca = $datosIngresoParaVista['id_marca']
            ?? (isset($datosIngreso['id_marca']) ? DB::table('marca_vehiculos')->where('id_marca', $datosIngreso['id_marca'])->value('nombre') : null)
            ?? ($validacion->datos_documento['marca'] ?? '');
        $color = $datosIngresoParaVista['id_color']
            ?? (isset($datosIngreso['id_color']) ? DB::table('color_vehiculos')->where('id_color', $datosIngreso['id_color'])->value('nombre') : null)
            ?? ($validacion->datos_documento['color'] ?? '');

        return [
            'id_vehiculo' => $datosIngreso['id_vehiculo'] ?? $validacion->placa,
            'marca' => (string) $marca,
            'modelo' => (string) ($datosIngreso['modelo'] ?? $validacion->datos_documento['modelo'] ?? ''),
            'anio' => (string) ($datosIngreso['anio'] ?? $validacion->datos_documento['anio'] ?? ''),
            'color' => (string) $color,
            'chasis' => (string) ($datosIngreso['chasis'] ?? $validacion->datos_documento['chasis'] ?? ''),
            'motor' => (string) ($datosIngreso['motor'] ?? $validacion->datos_documento['motor'] ?? ''),
            'costo_adquisicion' => (float) ($datosIngreso['costo_adquisicion'] ?? 0),
            'tiene_descuento_multas' => (bool) ($datosIngreso['tiene_descuento_multas'] ?? false),
            'descuento_multas' => round((float) ($datosIngreso['descuento_multas'] ?? 0), 2),
        ];
    }

    /**
     * @return array{tiene_descuento_multas: bool, descuento_multas: float}
     */
    private function resolverDescuentoMultasExpediente(ValidacionDocumento $validacion): array
    {
        $vehiculo = Vehiculo::query()->find($validacion->placa);
        $datosIngreso = is_array($validacion->datos_ingreso) ? $validacion->datos_ingreso : [];

        $tiene = $vehiculo !== null
            ? (bool) ($vehiculo->tiene_descuento_multas ?? false)
            : (bool) ($datosIngreso['tiene_descuento_multas'] ?? false);

        $monto = $vehiculo !== null
            ? round((float) ($vehiculo->descuento_multas ?? 0), 2)
            : round((float) ($datosIngreso['descuento_multas'] ?? 0), 2);

        if (! $tiene || $monto <= 0) {
            return [
                'tiene_descuento_multas' => false,
                'descuento_multas' => 0.0,
            ];
        }

        return [
            'tiene_descuento_multas' => true,
            'descuento_multas' => $monto,
        ];
    }

    /**
     * @return list<array{entidad: string, concepto: string, fecha: string, valor: float}>
     */
    private function extraerDetalleMultasAuditoria(ValidacionDocumento $validacion): array
    {
        $resumen = is_array($validacion->resumen_auditoria) ? $validacion->resumen_auditoria : [];
        $fuentes = [
            'multas' => 'Autority / ANT',
            'cte' => 'CTE',
            'amt' => 'AMT Quito',
            'atm' => 'ATM Guayaquil',
        ];

        $resultado = [];

        foreach ($fuentes as $clave => $etiqueta) {
            $bloque = $resumen[$clave] ?? null;
            if (! is_array($bloque)) {
                continue;
            }

            $listado = $bloque['listado'] ?? [];
            if (! is_array($listado)) {
                continue;
            }

            foreach ($listado as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $entidad = trim((string) ($item['entidad'] ?? $item['institucion'] ?? $etiqueta)) ?: $etiqueta;
                $concepto = trim((string) (
                    $item['descripcion']
                    ?? $item['infraccion']
                    ?? $item['concepto']
                    ?? $item['articulo']
                    ?? $item['numero_citacion']
                    ?? 'Citación de tránsito'
                ));
                $fecha = trim((string) ($item['fecha'] ?? $item['fecha_emision'] ?? ''));
                $valor = round((float) ($item['valor'] ?? $item['total'] ?? $item['monto'] ?? 0), 2);

                $resultado[] = [
                    'entidad' => $entidad,
                    'concepto' => $concepto,
                    'fecha' => $fecha,
                    'valor' => $valor,
                ];
            }
        }

        return $resultado;
    }

    /**
     * @return list<array{
     *     ordinal: string,
     *     tipo: string,
     *     concepto: string,
     *     monto: float,
     *     monto_formateado: string,
     *     monto_letras: string,
     *     texto_clausula: string
     * }>
     */
    private function construirClausulasPagoConstancia(
        ValidacionDocumento $validacion,
        float $costoAdquisicion,
        bool $tieneDescuentoMultas,
        float $descuentoMultas,
        ?string $nombreVendedorRespaldo = null,
    ): array {
        $items = [];
        $indice = 1;

        $vendedorRespaldo = trim((string) (
            $nombreVendedorRespaldo
            ?? ($validacion->datos_cedula_cliente['nombre_completo'] ?? '')
            ?? ($validacion->datos_ingreso['vendedor_nombre'] ?? '')
        ));
        if ($vendedorRespaldo === '') {
            $vendedorRespaldo = trim((string) ($validacion->datos_ingreso['vendedor_nombre'] ?? ''));
        }
        if ($vendedorRespaldo === '') {
            $vendedorRespaldo = 'EL VENDEDOR';
        }

        $pagos = $validacion->relationLoaded('pagos')
            ? $validacion->pagos
            : $validacion->pagos()->get();

        foreach ($pagos as $pago) {
            $monto = round((float) $pago->monto, 2);
            if ($monto <= 0) {
                continue;
            }

            $ordinal = $this->ordinalPagoEnLetras($indice++);
            $montoFormateado = number_format($monto, 2, '.', ',');
            $montoLetras = $this->montoALetras($monto);
            $tipoEtiqueta = $pago->tipo_pago === 'contado' ? 'Pago de contado' : 'Abono / cuota de contado';
            $beneficiario = trim((string) ($pago->beneficiario ?? '')) ?: $vendedorRespaldo;
            $numeroComprobante = trim((string) ($pago->numero_comprobante ?? ''));
            $refComprobante = $numeroComprobante !== ''
                ? "mediante comprobante/transferencia Nro. {$numeroComprobante}"
                : 'mediante comprobante/transferencia bancaria';

            $items[] = [
                'ordinal' => $ordinal,
                'tipo' => 'pago',
                'tipo_pago' => (string) ($pago->tipo_pago ?? 'contado'),
                'concepto' => $tipoEtiqueta,
                'beneficiario' => $beneficiario,
                'numero_comprobante' => $numeroComprobante !== '' ? $numeroComprobante : 'S/N',
                'monto' => $monto,
                'monto_formateado' => $montoFormateado,
                'monto_letras' => $montoLetras,
                'texto_clausula' => "{$ordinal}. - La suma de {$montoLetras} DÓLARES DE LOS ESTADOS UNIDOS DE AMÉRICA USD ($ {$montoFormateado}), cancelada a favor de {$beneficiario} {$refComprobante}.",
            ];
        }

        $credito = $validacion->relationLoaded('credito')
            ? $validacion->credito
            : $validacion->credito()->first();

        if ($credito !== null && (float) $credito->monto_total > 0) {
            $montoCredito = round((float) $credito->monto_total, 2);
            $ordinal = $this->ordinalPagoEnLetras($indice++);
            $montoFormateado = number_format($montoCredito, 2, '.', ',');
            $montoLetras = $this->montoALetras($montoCredito);
            $fechaVenc = $credito->fecha_vencimiento?->format('Y-m-d') ?? 'según acuerdo';

            $items[] = [
                'ordinal' => $ordinal,
                'tipo' => 'credito',
                'concepto' => "Crédito directo (vencimiento: {$fechaVenc})",
                'monto' => $montoCredito,
                'monto_formateado' => $montoFormateado,
                'monto_letras' => $montoLetras,
                'texto_clausula' => "{$ordinal}. - La suma de {$montoLetras} DÓLARES DE LOS ESTADOS UNIDOS DE AMÉRICA USD ($ {$montoFormateado}), acordada a crédito con fecha de vencimiento {$fechaVenc}.",
            ];
        }

        if ($items === [] && $costoAdquisicion > 0) {
            $saldoNeto = $tieneDescuentoMultas
                ? max(0.0, round($costoAdquisicion - $descuentoMultas, 2))
                : round($costoAdquisicion, 2);

            if ($saldoNeto > 0) {
                $ordinal = $this->ordinalPagoEnLetras($indice++);
                $montoFormateado = number_format($saldoNeto, 2, '.', ',');
                $montoLetras = $this->montoALetras($saldoNeto);

                $items[] = [
                    'ordinal' => $ordinal,
                    'tipo' => 'pago',
                    'concepto' => 'Saldo neto a cancelar de contado al vendedor',
                    'monto' => $saldoNeto,
                    'monto_formateado' => $montoFormateado,
                    'monto_letras' => $montoLetras,
                    'texto_clausula' => "{$ordinal}. - La suma de {$montoLetras} DÓLARES DE LOS ESTADOS UNIDOS DE AMÉRICA USD ($ {$montoFormateado}), cancelada de contado al vendedor.",
                ];
            }
        }

        if ($tieneDescuentoMultas && $descuentoMultas > 0) {
            $ordinal = $this->ordinalPagoEnLetras($indice);
            $montoMultasFormateado = number_format($descuentoMultas, 2, '.', ',');
            $montoMultasLetras = $this->montoALetras($descuentoMultas);

            $items[] = [
                'ordinal' => $ordinal,
                'tipo' => 'descuento_multas',
                'concepto' => 'Descuento / Retención por Multas de Tránsito',
                'monto' => round($descuentoMultas, 2),
                'monto_formateado' => $montoMultasFormateado,
                'monto_letras' => $montoMultasLetras,
                'texto_clausula' => "{$ordinal}. - La suma de {$montoMultasLetras} DÓLARES DE LOS ESTADOS UNIDOS DE AMÉRICA USD ($ {$montoMultasFormateado}), corresponde a retención por concepto de descuento de multas de tránsito pendientes registradas sobre el vehículo, valor que se descuenta directamente del precio de adquisición pactado.",
            ];
        }

        return $items;
    }

    private function ordinalPagoEnLetras(int $numero): string
    {
        return match ($numero) {
            1 => 'Uno',
            2 => 'Dos',
            3 => 'Tres',
            4 => 'Cuatro',
            5 => 'Cinco',
            6 => 'Seis',
            7 => 'Siete',
            8 => 'Ocho',
            9 => 'Nueve',
            10 => 'Diez',
            default => ucfirst($this->numeroALetras($numero)),
        };
    }

    /**
     * Inyecta las cláusulas de pago (incluyendo el descuento por multas) justo después del párrafo CUARTA del .docx.
     *
     * @param  list<array{texto_clausula: string}>  $clausulasPagos
     */
    private function inyectarClausulasPagosEnDocx(string $rutaDocx, array $clausulasPagos): void
    {
        $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $zip = new ZipArchive;
        if ($zip->open($rutaDocx) !== true) {
            throw new RuntimeException('No se pudo abrir el archivo .docx generado para insertar el detalle de pagos.');
        }

        try {
            $xml = $zip->getFromName('word/document.xml');
            if (! is_string($xml) || $xml === '') {
                return;
            }

            $dom = new DOMDocument('1.0', 'UTF-8');
            $dom->preserveWhiteSpace = true;
            $dom->formatOutput = false;
            if (! @$dom->loadXML($xml)) {
                return;
            }

            $xpath = new DOMXPath($dom);
            $xpath->registerNamespace('w', $wordNs);

            $parrafoCuarta = null;
            foreach ($xpath->query('//w:body/w:p') ?: [] as $nodo) {
                if (! $nodo instanceof DOMElement) {
                    continue;
                }
                $texto = trim(preg_replace('/\s+/u', ' ', $nodo->textContent) ?? '');
                if (preg_match('/^CUARTA\b/iu', $texto)) {
                    $parrafoCuarta = $nodo;
                    break;
                }
            }

            if (! $parrafoCuarta instanceof DOMElement || $parrafoCuarta->parentNode === null) {
                return;
            }

            // Clona estilo de párrafo y de run de CUARTA para mantener tipografía consistente
            $pPrOriginal = $xpath->query('./w:pPr', $parrafoCuarta)?->item(0);
            $rPrOriginal = $xpath->query('.//w:rPr', $parrafoCuarta)?->item(0);

            // Actualiza encabezado de CUARTA conservando estilo
            while ($parrafoCuarta->firstChild !== null) {
                $parrafoCuarta->removeChild($parrafoCuarta->firstChild);
            }
            if ($pPrOriginal instanceof DOMElement) {
                $parrafoCuarta->appendChild($pPrOriginal->cloneNode(true));
            }
            $runCabecera = $dom->createElementNS($wordNs, 'w:r');
            if ($rPrOriginal instanceof DOMElement) {
                $runCabecera->appendChild($rPrOriginal->cloneNode(true));
            }
            $tCabecera = $dom->createElementNS($wordNs, 'w:t', 'CUARTA: En la siguiente forma:');
            $tCabecera->setAttribute('xml:space', 'preserve');
            $runCabecera->appendChild($tCabecera);
            $parrafoCuarta->appendChild($runCabecera);

            $nodoReferencia = $parrafoCuarta->nextSibling;
            foreach ($clausulasPagos as $clausula) {
                $nuevoP = $dom->createElementNS($wordNs, 'w:p');
                if ($pPrOriginal instanceof DOMElement) {
                    $nuevoP->appendChild($pPrOriginal->cloneNode(true));
                }
                $nuevoR = $dom->createElementNS($wordNs, 'w:r');
                if ($rPrOriginal instanceof DOMElement) {
                    $nuevoR->appendChild($rPrOriginal->cloneNode(true));
                }
                $nuevoT = $dom->createElementNS($wordNs, 'w:t', $clausula['texto_clausula']);
                $nuevoT->setAttribute('xml:space', 'preserve');
                $nuevoR->appendChild($nuevoT);
                $nuevoP->appendChild($nuevoR);

                if ($nodoReferencia !== null) {
                    $parrafoCuarta->parentNode->insertBefore($nuevoP, $nodoReferencia);
                } else {
                    $parrafoCuarta->parentNode->appendChild($nuevoP);
                }
            }

            $xmlActualizado = $dom->saveXML();
            if (is_string($xmlActualizado) && $xmlActualizado !== '') {
                $zip->addFromString('word/document.xml', $xmlActualizado);
            }
        } finally {
            $zip->close();
        }
    }

    private function montoALetras(float $monto): string
    {
        $entero = (int) floor($monto);
        $centavos = (int) round(($monto - $entero) * 100);
        if ($centavos >= 100) {
            $entero++;
            $centavos = 0;
        }

        $textoEntero = mb_strtoupper($this->numeroALetras($entero), 'UTF-8');

        return $centavos > 0
            ? sprintf('%s CON %02d/100', $textoEntero, $centavos)
            : $textoEntero;
    }

    private function numeroALetras(int $numero): string
    {
        if ($numero === 0) {
            return 'cero';
        }

        $unidades = [
            '', 'uno', 'dos', 'tres', 'cuatro', 'cinco', 'seis', 'siete', 'ocho', 'nueve',
            'diez', 'once', 'doce', 'trece', 'catorce', 'quince', 'dieciséis', 'diecisiete', 'dieciocho', 'diecinueve',
            'veinte', 'veintiuno', 'veintidós', 'veintitrés', 'veinticuatro', 'veinticinco', 'veintiséis', 'veintisiete', 'veintiocho', 'veintinueve',
        ];
        $decenas = ['', '', 'veinte', 'treinta', 'cuarenta', 'cincuenta', 'sesenta', 'setenta', 'ochenta', 'noventa'];
        $centenas = ['', 'ciento', 'doscientos', 'trescientos', 'cuatrocientos', 'quinientos', 'seiscientos', 'setecientos', 'ochocientos', 'novecientos'];

        if ($numero < 30) {
            return $unidades[$numero];
        }

        if ($numero < 100) {
            $d = intdiv($numero, 10);
            $u = $numero % 10;

            return $u === 0 ? $decenas[$d] : "{$decenas[$d]} y {$unidades[$u]}";
        }

        if ($numero === 100) {
            return 'cien';
        }

        if ($numero < 1000) {
            $c = intdiv($numero, 100);
            $r = $numero % 100;

            return $r === 0 ? $centenas[$c] : "{$centenas[$c]} {$this->numeroALetras($r)}";
        }

        if ($numero < 1000000) {
            $miles = intdiv($numero, 1000);
            $r = $numero % 1000;
            $prefijo = $miles === 1 ? 'mil' : $this->numeroALetras($miles).' mil';
            $prefijo = preg_replace('/uno mil$/', 'un mil', $prefijo) ?? $prefijo;

            return $r === 0 ? $prefijo : "{$prefijo} {$this->numeroALetras($r)}";
        }

        $millones = intdiv($numero, 1000000);
        $r = $numero % 1000000;
        $prefijo = $millones === 1 ? 'un millón' : $this->numeroALetras($millones).' millones';

        return $r === 0 ? $prefijo : "{$prefijo} {$this->numeroALetras($r)}";
    }

    public function reenviar(Request $request, ValidacionDocumento $validacion): RedirectResponse
    {
        abort_unless($validacion->subido_por === $request->user()->id, 404);
        abort_unless($validacion->estado_revision === 'rechazada', 409, 'Solo se pueden reenviar solicitudes rechazadas.');

        $validated = $request->validate([
            'comentario_reenvio' => ['required', 'string', 'max:2000'],
        ]);
        $comentario = trim($validated['comentario_reenvio']);

        if ($comentario === '') {
            throw ValidationException::withMessages([
                'comentario_reenvio' => 'Escribe un comentario antes de reenviar la solicitud.',
            ]);
        }

        DB::transaction(function () use ($request, $validacion, $comentario): void {
            $validacionBloqueada = ValidacionDocumento::query()
                ->whereKey($validacion->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($validacionBloqueada->subido_por === $request->user()->id, 404);
            abort_unless(
                $validacionBloqueada->estado_revision === 'rechazada',
                409,
                'Solo se pueden reenviar solicitudes rechazadas.',
            );

            $validacionBloqueada->update([
                'estado_revision' => 'pendiente',
                'comentario_reenvio' => $comentario,
                'revisado_por' => null,
                'revisado_en' => null,
            ]);
        });

        return to_route('validacion-documentos.show', $validacion)
            ->with('success', 'Solicitud reenviada a revisión.');
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string>}
     */
    private function validarDatosIngresoDesdeExpediente(ValidacionDocumento $validacion): array
    {
        $datosIngreso = $validacion->datos_ingreso;
        if (! is_array($datosIngreso)) {
            throw ValidationException::withMessages([
                'decision' => 'El expediente no contiene los datos necesarios para ingresar el vehículo al inventario.',
            ]);
        }

        $vehiculoYaIngresadoPorConductor = AlistamientoVehiculo::query()
            ->where('validacion_documento_id', $validacion->id)
            ->whereNotNull('id_vehiculo')
            ->value('id_vehiculo');

        if (! is_string($vehiculoYaIngresadoPorConductor) && $validacion->categoria_ingreso === 'empresa') {
            $vehiculoYaIngresadoPorConductor = Vehiculo::query()
                ->whereKey($validacion->placa)
                ->value('id_vehiculo');
        }

        $uniquePlaca = is_string($vehiculoYaIngresadoPorConductor)
            ? Rule::unique('vehiculos', 'id_vehiculo')->ignore($vehiculoYaIngresadoPorConductor, 'id_vehiculo')
            : 'unique:vehiculos,id_vehiculo';
        $uniqueMotor = is_string($vehiculoYaIngresadoPorConductor)
            ? Rule::unique('vehiculos', 'motor')->ignore($vehiculoYaIngresadoPorConductor, 'id_vehiculo')
            : 'unique:vehiculos,motor';
        $uniqueChasis = is_string($vehiculoYaIngresadoPorConductor)
            ? Rule::unique('vehiculos', 'chasis')->ignore($vehiculoYaIngresadoPorConductor, 'id_vehiculo')
            : 'unique:vehiculos,chasis';

        $datosValidados = Validator::make($datosIngreso, [
            'id_vehiculo' => ['required', 'string', 'max:20', $uniquePlaca],
            'id_marca' => ['required', 'exists:marca_vehiculos,id_marca'],
            'id_clase' => ['required', 'exists:clase_vehiculos,id_clase'],
            'id_pais' => ['required', 'exists:paises,id_pais'],
            'id_color' => ['required', 'exists:color_vehiculos,id_color'],
            'id_tipo_combustible' => ['required', 'exists:tipo_combustibles,id_tipo_combustible'],
            'id_transmision' => ['required', 'exists:transmisiones,id_transmision'],
            'id_patio' => ['nullable', 'exists:patios,id_patio'],
            'id_proveedor' => ['nullable', 'exists:proveedores,id_proveedor'],
            'lugar_retiro' => ['nullable', 'string', 'max:255'],
            'cantidad_llaves_confirmadas' => ['nullable', 'integer', 'min:0', 'max:10'],
            'modelo' => ['required', 'string', 'max:100'],
            'anio' => ['required', 'integer', 'min:1980', 'max:'.(date('Y') + 1)],
            'motor' => ['required', 'string', 'max:100', $uniqueMotor],
            'chasis' => ['required', 'string', 'max:100', $uniqueChasis],
            'cilindraje' => ['required', 'string', 'max:100'],
            'servicio' => ['nullable', 'string', 'max:100'],
            'tipo_vehiculo' => ['nullable', 'string', 'max:100'],
            'ultima_fecha_revision' => ['nullable', 'date_format:d-m-Y H:i:s'],
            'fecha_caducidad_revision' => ['nullable', 'date_format:Y-m-d'],
            'lugar_revision' => ['nullable', 'string', 'max:150'],
            'kilometraje' => ['nullable', 'integer', 'min:0'],
            'costo_adquisicion' => ['required', 'numeric', 'min:0'],
            'tiene_descuento_multas' => ['nullable', 'boolean'],
            'descuento_multas' => ['nullable', 'numeric', 'min:0', 'lte:costo_adquisicion'],
            'precio_venta' => ['nullable', 'numeric', 'min:0', 'gte:costo_adquisicion'],
            'vendedor_cedula' => ['nullable', 'string', 'max:30'],
            'vendedor_nombre' => ['nullable', 'string', 'max:200'],
            'vendedor_telefono' => ['nullable', 'string', 'max:30'],
            'vendedor_direccion' => ['nullable', 'string', 'max:200'],
            'vendedor_correo' => ['nullable', 'email', 'max:120'],
            'imagenes' => ['nullable', 'array', 'max:10'],
            'imagenes.*' => ['required', 'string', 'max:255'],
        ])->validate();

        if ($datosValidados['id_vehiculo'] !== $validacion->placa) {
            throw ValidationException::withMessages([
                'decision' => 'La placa de los datos de adquisición no coincide con la matrícula auditada.',
            ]);
        }

        $rutasImagenesTemporales = $datosValidados['imagenes'] ?? [];
        $prefijoImagenesTemporales = "validacion-documentos/{$validacion->id}/imagenes/";

        foreach ($rutasImagenesTemporales as $rutaImagenTemporal) {
            if (! str_starts_with($rutaImagenTemporal, $prefijoImagenesTemporales)
                || ! Storage::disk(config('filesystems.default', 'r2'))->exists($rutaImagenTemporal)) {
                throw ValidationException::withMessages([
                    'decision' => 'No se encontró una imagen temporal del vehículo. Reenvía el expediente.',
                ]);
            }
        }

        return [$datosIngreso, $datosValidados, $rutasImagenesTemporales];
    }

    /**
     * @param  array<string>  $rutasImagenesPublicas
     * @return array<string>
     */
    private function crearVehiculoDesdeExpediente(
        ValidacionDocumento $validacion,
        array &$rutasImagenesPublicas,
    ): array {
        [$datosIngreso, $datosValidados, $rutasImagenesTemporales] = $this->validarDatosIngresoDesdeExpediente($validacion);

        $tipoVehiculo = $datosValidados['tipo_vehiculo'] ?? null;
        $servicio = $datosValidados['servicio'] ?? null;
        $fechaRevision = $datosValidados['ultima_fecha_revision'] ?? null;
        $atributosVehiculo = Arr::except($datosValidados, [
            'imagenes',
            'tipo_vehiculo',
            'servicio',
            'ultima_fecha_revision',
            'lugar_revision',
            'vendedor_cedula',
            'vendedor_nombre',
            'vendedor_telefono',
            'vendedor_direccion',
            'vendedor_correo',
        ]);
        $atributosVehiculo['tiene_descuento_multas'] = (bool) ($datosValidados['tiene_descuento_multas'] ?? false);
        $atributosVehiculo['descuento_multas'] = $atributosVehiculo['tiene_descuento_multas']
            ? round((float) ($datosValidados['descuento_multas'] ?? 0), 2)
            : 0.00;
        $atributosVehiculo['contrato_en_posesion'] = (bool) $validacion->contrato_en_oficina;
        $atributosVehiculo['contrato_posesion_at'] = $validacion->contrato_en_oficina ? $validacion->contrato_posesion_at : null;
        $atributosVehiculo['contrato_posesion_user_id'] = $validacion->contrato_en_oficina ? $validacion->contrato_posesion_user_id : null;
        if ((bool) $validacion->checklist_recepcion_completado) {
            $datosCheck = is_array($validacion->checklist_recepcion_datos) ? $validacion->checklist_recepcion_datos : [];
            $atributosVehiculo['llaves_recibidas_asesor'] = (int) ($datosCheck['llaves_recibidas_asesor'] ?? 0);
            $atributosVehiculo['documentos_recibidos_asesor'] = is_array($datosCheck['documentos_recibidos_asesor'] ?? null)
                ? $datosCheck['documentos_recibidos_asesor']
                : [];
            $atributosVehiculo['checklist_recepcion_asesor_user_id'] = $validacion->checklist_recepcion_user_id;
            $atributosVehiculo['checklist_recepcion_asesor_at'] = $validacion->checklist_recepcion_at;
        }

        $vendedorCedula = trim((string) (
            $datosValidados['vendedor_cedula']
            ?? ($validacion->datos_cedula_cliente['cedula'] ?? '')
        ));
        if ($vendedorCedula !== '') {
            $clienteVendedor = Cliente::sincronizarConRol(
                $vendedorCedula,
                [
                    'nombre_completo' => $datosValidados['vendedor_nombre']
                        ?? ($validacion->datos_cedula_cliente['nombre_completo'] ?? ''),
                    'telefono' => $datosValidados['vendedor_telefono'] ?? '',
                    'direccion' => $datosValidados['vendedor_direccion'] ?? '',
                    'correo' => $datosValidados['vendedor_correo'] ?? '',
                    'ruta_cedula' => is_string($validacion->ruta_cedula_cliente) ? $validacion->ruta_cedula_cliente : '',
                ],
                TipoCliente::VENDEDOR,
            );
            $atributosVehiculo['id_cliente_vendedor'] = $clienteVendedor->id_cliente;
        }
        $metodoIngreso = strtolower(trim((string) ($validacion->categoria_ingreso ?? 'particular'))) ?: 'particular';
        $estadoInicial = $metodoIngreso === 'nuevos' ? 'Disponible' : 'En Alistamiento';
        $atributosVehiculo['id_estado'] = EstadoVehiculo::firstOrCreate(['nombre' => $estadoInicial])->id_estado;
        if ($metodoIngreso === 'particular') {
            $patioAlistamiento = Patio::firstOrCreate(['nombre' => 'Alistamiento']);
            $atributosVehiculo['id_patio'] = $patioAlistamiento->id_patio;
        }
        $atributosVehiculo['id_tipo_vehiculo'] = $tipoVehiculo === null
            ? null
            : TipoVehiculo::firstOrCreate(['nombre' => $tipoVehiculo])->id_tipo_vehiculo;
        $atributosVehiculo['id_servicio'] = $servicio === null
            ? null
            : Servicio::firstOrCreate(['nombre' => $servicio])->id_servicio;
        if ((bool) $validacion->generar_matricula_saldada) {
            $idTipoContratoFinal = TipoContrato::firstOrCreate(
                ['nombre' => 'Propio'],
                ['requiere_documento' => false, 'cantidad_documentos' => 0],
            )->id_tipo_contrato;
        } else {
            $idTipoContratoFinal = $metodoIngreso === 'empresa'
                ? $this->resolverTipoContratoCompraVenta()->id_tipo_contrato
                : $validacion->id_tipo_contrato;
        }

        $atributosVehiculo['id_tipo_contrato'] = $idTipoContratoFinal;
        $atributosVehiculo['metodo_ingreso'] = $metodoIngreso;
        $atributosVehiculo['fecha_revision'] = $fechaRevision !== null
            ? Carbon::createFromFormat('d-m-Y H:i:s', $fechaRevision)->format('Y-m-d H:i:s')
            : ($validacion->fecha_ultima_revision_manual !== null
                ? $validacion->fecha_ultima_revision_manual->format('Y-m-d 00:00:00')
                : null);
        $atributosVehiculo['fecha_caducidad_revision'] = $datosValidados['fecha_caducidad_revision']
            ?? AxisCloudService::normalizarFechaMysql(
                $validacion->datos_oficiales['fecha_caducidad_revision']
                    ?? $validacion->datos_oficiales['fecha_ultima_revision_hasta']
                    ?? null,
            );
        $atributosVehiculo['lugar_revision'] = $datosValidados['lugar_revision'] ?? null;
        $atributosVehiculo['lugar_matricula'] = $validacion->lugar_matricula
            ?: (trim((string) ($validacion->datos_documento['lugar_matricula'] ?? '')) ?: null);
        $atributosVehiculo['lugar_matricula_cuv'] = $validacion->lugar_matricula_cuv;
        $atributosVehiculo['lugar_emision_cuv'] = $validacion->lugar_emision_cuv;
        $atributosVehiculo['lugar_retiro'] = $datosValidados['lugar_retiro'] ?? $validacion->lugar_retiro;
        $atributosVehiculo['usuario_conductor_id'] = $validacion->usuario_conductor_id
            ?? ($datosValidados['usuario_conductor_id'] ?? null);
        $atributosVehiculo['usuario_alistamiento_id'] = $validacion->usuario_alistamiento_id
            ?? ($datosValidados['usuario_alistamiento_id'] ?? null);
        $atributosVehiculo['cantidad_llaves_confirmadas'] = $validacion->cantidad_llaves_confirmadas !== null
            ? (int) $validacion->cantidad_llaves_confirmadas
            : (int) ($datosValidados['cantidad_llaves_confirmadas'] ?? 0);
        if ($validacion->estado_duplicado_llave !== null) {
            $atributosVehiculo['recibio_duplicado'] = (bool) $validacion->recibio_duplicado;
            $atributosVehiculo['tiene_segunda_llave'] = (bool) $validacion->tiene_segunda_llave;
            $atributosVehiculo['estado_duplicado_llave'] = $validacion->estado_duplicado_llave;
            if ($atributosVehiculo['cantidad_llaves_confirmadas'] <= 0) {
                $atributosVehiculo['cantidad_llaves_confirmadas'] = (bool) $validacion->recibio_duplicado ? 2 : 1;
            }
        }
        if (in_array($atributosVehiculo['metodo_ingreso'], ['empresa', 'nuevos'], true)) {
            $atributosVehiculo['llaves_en_posesion'] = false;
            $atributosVehiculo['cantidad_llaves_fisicas'] = 0;
        }

        if ((bool) $validacion->generar_matricula_saldada && $validacion->monto_generar_matricula !== null) {
            $atributosVehiculo['ultimo_anio_matricula_pagada'] = (int) ($validacion->generar_matricula_saldada_en?->year ?? now()->year);
            $atributosVehiculo['matricula_pagada_en'] = $validacion->generar_matricula_saldada_en ?? now();
        }

        if (in_array($metodoIngreso, ['empresa', 'nuevos'], true) && Schema::hasColumn('vehiculos', 'id_lote_proveedor')) {
            if ($validacion->id_lote_proveedor !== null) {
                $atributosVehiculo['id_lote_proveedor'] = $validacion->id_lote_proveedor;
            }
            if (Schema::hasColumn('vehiculos', 'estado_pago_proveedor')) {
                $atributosVehiculo['estado_pago_proveedor'] = LoteProveedor::ESTADO_PENDIENTE;
            }
        }

        $vehiculoExistente = Vehiculo::query()->find($atributosVehiculo['id_vehiculo']);
        if ($vehiculoExistente !== null) {
            $atributosActualizar = $atributosVehiculo;
            unset($atributosActualizar['id_vehiculo']);
            if ($vehiculoExistente->id_estado !== null) {
                unset($atributosActualizar['id_estado']);
            }
            if ($vehiculoExistente->id_patio !== null) {
                unset($atributosActualizar['id_patio']);
            }
            if ((bool) $vehiculoExistente->llaves_en_posesion) {
                unset($atributosActualizar['llaves_en_posesion'], $atributosActualizar['cantidad_llaves_fisicas']);
            }
            $vehiculoExistente->update($atributosActualizar);
            $vehiculo = $vehiculoExistente->fresh();
        } else {
            $vehiculo = Vehiculo::create($atributosVehiculo);
        }

        if (in_array($metodoIngreso, ['empresa', 'nuevos'], true) && ! empty($vehiculo->id_proveedor)) {
            LoteProveedor::registrarVehiculoEnLote(
                (int) $vehiculo->id_proveedor,
                $validacion->created_at ?? now(),
                $vehiculo,
                $validacion,
                auth()->user(),
            );
        }

        // Sincronizar siempre hacia la tabla nativa de custodia los documentos y llaves recibidos por el asesor
        if ((bool) $validacion->checklist_recepcion_completado) {
            $checklistPrevioAsesor = is_array($validacion->checklist_recepcion_datos)
                ? $validacion->checklist_recepcion_datos
                : [];
            $docChecklistAsesor = is_array($checklistPrevioAsesor['checklist_documentacion'] ?? null)
                ? $checklistPrevioAsesor['checklist_documentacion']
                : [];
            $vendedorChecklist = $validacion->usuarioChecklistRecepcion
                ?? ($validacion->checklist_recepcion_user_id ? User::query()->find($validacion->checklist_recepcion_user_id) : null)
                ?? auth()->user();

            if ($vendedorChecklist instanceof User) {
                app(CustodiaDocumentosService::class)->registrarRecepcionDesdeChecklistVendedor(
                    $vehiculo,
                    $vendedorChecklist,
                    $docChecklistAsesor,
                    $validacion->checklist_recepcion_at,
                );
            }
        }

        // Sincronizar trámites opcionales ya saldados en Validación Documental hacia costos_vehiculos (gastos_acumulados)
        if ((bool) $validacion->transferencia_dominio_saldada && (float) ($validacion->monto_transferencia_dominio ?? 0) > 0) {
            CostoVehiculoService::registrarDesdeOrigenExterno(
                $vehiculo,
                'Validación Documental',
                CostoVehiculoService::referenciaTramiteValidacion($validacion->id, 'transferencia_dominio'),
                [
                    'user_id' => $validacion->revisado_por ?? $validacion->subido_por,
                    'categoria' => 'Trámites / Matrícula / Multas',
                    'concepto' => 'Transferencia de dominio (Validación Documental)',
                    'monto' => (float) $validacion->monto_transferencia_dominio,
                    'fecha_pago' => $validacion->transferencia_dominio_saldada_en?->format('Y-m-d') ?? now()->format('Y-m-d'),
                    'ruta_comprobante' => $validacion->ruta_comprobante_transferencia_dominio,
                ],
            );
        }
        if ((bool) $validacion->generar_matricula_saldada && (float) ($validacion->monto_generar_matricula ?? 0) > 0) {
            CostoVehiculoService::registrarDesdeOrigenExterno(
                $vehiculo,
                'Validación Documental',
                CostoVehiculoService::referenciaTramiteValidacion($validacion->id, 'generar_matricula'),
                [
                    'user_id' => $validacion->revisado_por ?? $validacion->subido_por,
                    'categoria' => 'Trámites / Matrícula / Multas',
                    'concepto' => 'Generación de matrícula (Validación Documental)',
                    'monto' => (float) $validacion->monto_generar_matricula,
                    'fecha_pago' => $validacion->generar_matricula_saldada_en?->format('Y-m-d') ?? now()->format('Y-m-d'),
                    'ruta_comprobante' => $validacion->ruta_comprobante_generar_matricula,
                ],
            );
        }

        $ordenAlistamientoPrevia = AlistamientoVehiculo::query()
            ->where('validacion_documento_id', $validacion->id)
            ->orWhere(static function ($query) use ($vehiculo): void {
                $query->whereNull('id_vehiculo')
                    ->where('placa_referencia', $vehiculo->id_vehiculo);
            })
            ->first();

        if ($ordenAlistamientoPrevia !== null) {
            if ($ordenAlistamientoPrevia->estado === 'pendiente_validacion_documental') {
                // Mantener bloqueado en modo informativo hasta que Administración confirme manualmente "Listo para Retirar"
                $ordenAlistamientoPrevia->update([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'placa_referencia' => $vehiculo->id_vehiculo,
                    'lugar_retiro' => $ordenAlistamientoPrevia->lugar_retiro ?? $atributosVehiculo['lugar_retiro'],
                    'estado' => 'pendiente_validacion_documental',
                ]);
            } else {
                $estadoOrden = $ordenAlistamientoPrevia->entregado_alistamiento_en !== null
                    ? 'pendiente'
                    : ($ordenAlistamientoPrevia->estado ?: 'pendiente_retiro');

                $ordenAlistamientoPrevia->update([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'placa_referencia' => $vehiculo->id_vehiculo,
                    'conductor_user_id' => $ordenAlistamientoPrevia->conductor_user_id ?? $atributosVehiculo['usuario_conductor_id'],
                    'user_id' => $ordenAlistamientoPrevia->user_id ?? $atributosVehiculo['usuario_alistamiento_id'],
                    'lugar_retiro' => $ordenAlistamientoPrevia->lugar_retiro ?? $atributosVehiculo['lugar_retiro'],
                    'estado' => $estadoOrden,
                ]);

                if ($ordenAlistamientoPrevia->patio_destino_id !== null) {
                    $vehiculo->update(['id_patio' => $ordenAlistamientoPrevia->patio_destino_id]);
                }
            }
        } elseif ($estadoInicial === 'En Alistamiento' && ! in_array($metodoIngreso, ['empresa', 'nuevos'], true)) {
            $checklistPrevioVendedor = is_array($validacion->checklist_recepcion_datos)
                ? $validacion->checklist_recepcion_datos
                : [];

            $ordenParticular = AlistamientoVehiculo::firstOrCreate(
                ['id_vehiculo' => $vehiculo->id_vehiculo],
                [
                    'validacion_documento_id' => $validacion->id,
                    'placa_referencia' => $vehiculo->id_vehiculo,
                    'conductor_user_id' => null,
                    'user_id' => $atributosVehiculo['usuario_alistamiento_id'],
                    'lugar_retiro' => $validacion->lugar_retiro ?? ($datosIngreso['lugar_retiro'] ?? null),
                    'estado' => 'listo_para_retirar',
                    'ya_en_concesionario' => false,
                    'checklist_sencillo' => $checklistPrevioVendedor['checklist_sencillo'] ?? null,
                    'observaciones' => $checklistPrevioVendedor['observaciones'] ?? null,
                    'fecha_inicio' => now(),
                ],
            );

            if ((bool) $validacion->checklist_docs_fisicos_enviado && is_array($validacion->checklist_docs_fisicos_datos)) {
                $usuarioEnvioPaso4 = $validacion->checklist_docs_fisicos_enviado_user_id
                    ? User::query()->find($validacion->checklist_docs_fisicos_enviado_user_id)
                    : null;
                app(CustodiaDocumentosService::class)->sincronizarDocsFisicosParticularHaciaAdmin(
                    $vehiculo,
                    $usuarioEnvioPaso4,
                    $validacion->checklist_docs_fisicos_datos,
                    $validacion->checklist_docs_fisicos_datos['observacion'] ?? null,
                    $validacion->checklist_docs_fisicos_enviado_at ?? now(),
                );
            }

            if ((bool) $validacion->checklist_recepcion_completado) {
                SolicitudCompraAlistamiento::query()
                    ->where(static function ($q) use ($validacion, $vehiculo): void {
                        $q->where('validacion_documento_id', $validacion->id)
                            ->orWhere(static function ($sub) use ($vehiculo): void {
                                $sub->where('placa_referencia', $vehiculo->id_vehiculo)
                                    ->whereIn('origen', ['Checklist Documentos (Particular)', 'Vendedor - Checklist Recepción']);
                            });
                    })
                    ->update([
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'placa_referencia' => $vehiculo->id_vehiculo,
                        'id_alistamiento' => $ordenParticular->id_alistamiento,
                    ]);

                $tipoMovChecklist = Tipo_movimiento::firstOrCreate([
                    'nombre' => 'Checklist de Recepción (Vendedor)',
                ]);
                $nombreVendedorChecklist = $validacion->usuarioChecklistRecepcion?->name ?? 'Vendedor';

                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMovChecklist->id_tipo_movimiento,
                    'id_usuario' => $validacion->checklist_recepcion_user_id ?? auth()->id(),
                    'descripcion' => "Checklist de recepción (herramientas y estado general) completado por el Vendedor {$nombreVendedorChecklist} previo a carga de comprobantes.",
                    'fecha_movimiento' => $validacion->checklist_recepcion_at ?? now(),
                ]);
            }

            if ($ordenParticular->wasRecentlyCreated) {
                NotificacionService::enviarARol(
                    ['Alistamiento', 'Jefe de Alistamiento'],
                    [
                        'categoria' => 'alistamiento_retiro',
                        'prioridad' => 'media',
                        'titulo' => "Vehículo particular listo para recepción/retiro: {$vehiculo->id_vehiculo}",
                        'mensaje' => "La unidad particular {$vehiculo->id_vehiculo} aprobó Validación Documental. Asigna un Conductor o confirma si ya se encuentra en el concesionario para iniciar Etapa 1.",
                        'url_accion' => '/alistamiento',
                        'referencia_placa' => $vehiculo->id_vehiculo,
                        'actor_nombre' => auth()->user()?->name ?? 'Sistema',
                    ],
                    auth()->id(),
                );
            }
        }

        $documentosVehiculo = ['id_vehiculo' => $vehiculo->id_vehiculo];

        if ($idTipoContratoFinal !== null) {
            $documentosVehiculo['id_tipo_contrato'] = $idTipoContratoFinal;
        }

        if ($validacion->ruta_documento !== null) {
            $documentosVehiculo['ruta_matricula'] = $validacion->ruta_documento;
        }

        if ($validacion->ruta_revision !== null) {
            $documentosVehiculo['ruta_revision'] = $validacion->ruta_revision;
        }

        if ($validacion->ruta_cuv !== null) {
            if (! Storage::disk(config('filesystems.default', 'r2'))->exists($validacion->ruta_cuv)) {
                throw ValidationException::withMessages([
                    'decision' => 'No se encontró el CUV adjunto al expediente. Verifica el archivo antes de aprobarlo.',
                ]);
            }

            $documentosVehiculo['ruta_cuv'] = $validacion->ruta_cuv;
        }

        if ($validacion->ruta_comprobante_pago !== null) {
            if (! Storage::disk(config('filesystems.default', 'r2'))->exists($validacion->ruta_comprobante_pago)) {
                throw ValidationException::withMessages([
                    'documento_comprobante' => 'No se encontró el comprobante de pago adjunto al expediente.',
                ]);
            }

            $documentosVehiculo['ruta_comprobante_pago'] = $validacion->ruta_comprobante_pago;
        }

        $documentosVehiculo['generacion_actas'] = (bool) $validacion->generacion_actas;
        $documentosVehiculo['firma_nosotros'] = (bool) $validacion->firma_nosotros;
        $documentosVehiculo['firma_proveedor'] = (bool) $validacion->firma_proveedor;
        $documentosVehiculo['contrato_en_oficina'] = (bool) $validacion->contrato_en_oficina;
        $documentosVehiculo['contrato_posesion_at'] = $validacion->contrato_en_oficina ? $validacion->contrato_posesion_at : null;
        $documentosVehiculo['contrato_posesion_user_id'] = $validacion->contrato_en_oficina ? $validacion->contrato_posesion_user_id : null;
        $documentosVehiculo['observacion_firmas'] = $validacion->observacion_firmas;
        $documentosVehiculo['firmas_actualizado_por'] = $validacion->firmas_actualizado_por;
        $documentosVehiculo['firmas_actualizado_en'] = $validacion->firmas_actualizado_en;
        $documentosVehiculo['requiere_transferencia_dominio'] = (bool) $validacion->requiere_transferencia_dominio;
        $documentosVehiculo['transferencia_dominio_saldada'] = (bool) $validacion->transferencia_dominio_saldada;
        $documentosVehiculo['monto_transferencia_dominio'] = $validacion->monto_transferencia_dominio;
        $documentosVehiculo['ruta_comprobante_transferencia_dominio'] = $validacion->ruta_comprobante_transferencia_dominio;
        $documentosVehiculo['transferencia_dominio_saldada_en'] = $validacion->transferencia_dominio_saldada_en;
        $documentosVehiculo['requiere_generar_matricula'] = (bool) $validacion->requiere_generar_matricula;
        $documentosVehiculo['generar_matricula_saldada'] = (bool) $validacion->generar_matricula_saldada;
        $documentosVehiculo['monto_generar_matricula'] = $validacion->monto_generar_matricula;
        $documentosVehiculo['ruta_comprobante_generar_matricula'] = $validacion->ruta_comprobante_generar_matricula;
        $documentosVehiculo['generar_matricula_saldada_en'] = $validacion->generar_matricula_saldada_en;

        Documentos_vehiculo::updateOrCreate(
            ['id_vehiculo' => $vehiculo->id_vehiculo],
            $documentosVehiculo,
        );

        foreach ($rutasImagenesTemporales as $index => $rutaImagenTemporal) {
            $rutaImagenPublica = "vehiculos/{$vehiculo->id_vehiculo}/".basename($rutaImagenTemporal);
            $contenidoImagen = Storage::disk(config('filesystems.default', 'r2'))->get($rutaImagenTemporal);
            $rutasImagenesPublicas[] = $rutaImagenPublica;

            if (! Storage::disk(config('filesystems.default', 'r2'))->put($rutaImagenPublica, $contenidoImagen)) {
                throw new RuntimeException('No se pudo publicar una imagen del vehículo aprobado.');
            }

            ImagenVehiculo::create([
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'ruta_imagen' => $rutaImagenPublica,
                'es_principal' => $index === 0,
            ]);
        }

        $datosIngreso['imagenes'] = $rutasImagenesPublicas;
        $validacion->update(['datos_ingreso' => $datosIngreso]);

        return $rutasImagenesTemporales;
    }

    private function resolverTipoContratoCompraVenta(): TipoContrato
    {
        return TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );
    }
}

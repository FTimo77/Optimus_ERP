<?php

namespace App\Services\Inventario;

use App\Models\AsientoContable;
use App\Models\BodegaElemento;
use App\Models\BodegaSolicitudRecepcion;
use App\Models\CustodiaDocumentoVehiculo;
use App\Models\CustodiaHerramientaVehiculo;
use App\Models\LotePagoProveedor;
use App\Models\LoteProveedor;
use App\Models\MultaVehiculo;
use App\Models\OrdenPagoProveedor;
use App\Models\PagoVehiculo;
use App\Models\Patio;
use App\Models\SolicitudAnulacionVehiculo;
use App\Models\TipoContrato;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use App\Models\Venta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

class InventarioConsultaService
{
    /**
     * Estados operativos previos a la disponibilidad comercial que deben permanecer
     * invisibles para el rol exclusivo Vendedor en Inventario.
     *
     * @var list<string>
     */
    public const ESTADOS_OCULTOS_VENDEDOR = [
        'En Alistamiento',
        'Pendiente de Retiro',
        'En Traslado Conductor',
        'Adquirido',
    ];

    public function esSoloVendedor(User $usuario): bool
    {
        return $usuario->hasRole('Vendedor')
            && ! $usuario->hasAnyRole([
                'Administrador',
                'Administracion',
                'Administración',
                'Administrativo',
                'Compras',
                'Alistamiento',
                'Jefe de Alistamiento',
                'Jefe de Patio',
                'Contabilidad',
                'Bodega',
            ]);
    }

    public function puedeVerDatosFinancieros(User $usuario): bool
    {
        return $usuario->hasRole('Administrador')
            || $usuario->can('editar costo adquisicion')
            || $usuario->can('ver reportes financieros');
    }

    public function puedeSubirContrato(User $usuario): bool
    {
        return $usuario->hasAnyRole([
            'Administracion',
            'Administración',
            'Administrativo',
            'Administrador',
        ]);
    }

    public function puedeTransferirPatio(User $usuario): bool
    {
        return $usuario->hasAnyRole(['Jefe de Patio', 'Administrador'])
            || $usuario->can('cambiar ubicacion patio');
    }

    public function puedeGestionarPatioYEntregas(User $usuario): bool
    {
        return $usuario->hasAnyRole([
            'Jefe de Patio',
            'Administrador',
            'Administracion',
            'Administración',
            'Administrativo',
            'Bodega',
        ])
            || $usuario->can('gestionar entrega recepcion patio');
    }

    public function puedeIngresarVehiculo(User $usuario): bool
    {
        return $usuario->hasAnyRole([
            'Administrador',
            'Administracion',
            'Administración',
            'Administrativo',
            'Vendedor',
        ]) || $usuario->can('ingresar vehiculo');
    }

    public function puedeDescargarContratoEnInventario(User $usuario): bool
    {
        return $usuario->hasAnyRole([
            'Administrador',
            'Administracion',
            'Administración',
            'Administrativo',
            'Documentacion',
            'Documentación',
            'Contabilidad',
        ])
            || $usuario->can('ver reportes financieros')
            || $usuario->can('aprobar o rechazar solicitudes de compra');
    }

    /**
     * @return array<string, mixed>
     */
    public function obtenerDatosDashboard(User $usuario): array
    {
        $puedeVerFinancieros = $this->puedeVerDatosFinancieros($usuario);
        $puedeDescargarContrato = $this->puedeDescargarContratoEnInventario($usuario);
        $esSoloVendedor = $this->esSoloVendedor($usuario);

        $vehiculos = Vehiculo::with([
            'marca:id_marca,nombre',
            'clase:id_clase,nombre',
            'pais:id_pais,nombre',
            'color:id_color,nombre',
            'tipo_combustible:id_tipo_combustible,nombre',
            'transmision:id_transmision,nombre',
            'tipoVehiculo:id_tipo_vehiculo,nombre',
            'servicio:id_servicio,nombre',
            'tipoContrato:id_tipo_contrato,nombre,requiere_documento,cantidad_documentos',
            'documentos.usuarioPosesionContrato:id,name',
            'usuarioPosesionContrato:id,name',
            'asesorChecklistRecepcion:id,name,id_patio',
            'asesorChecklistRecepcion.patio:id_patio,nombre',
            'patio:id_patio,nombre',
            'estado:id_estado,nombre',
            'proveedor:id_proveedor,nombre,ruc_cedula,cedula',
            'clienteVendedor:id_cliente,id_tipo_cliente,nombre,apellido,cedula,telefono,direccion,correo',
            'clienteVendedor.tipoCliente:id_tipo_cliente,nombre',
            'imagenPrincipal:id_imagen_vehiculo,id_vehiculo,ruta_imagen,es_principal',
        ])
            ->facturados()
            ->whereDoesntHave(
                'estado',
                static fn ($estadoQuery) => $estadoQuery->whereRaw('LOWER(TRIM(nombre)) = ?', ['inactivo']),
            )
            ->when(
                $esSoloVendedor,
                static fn ($query) => $query->whereDoesntHave(
                    'estado',
                    static fn ($estadoQuery) => $estadoQuery->whereIn('nombre', self::ESTADOS_OCULTOS_VENDEDOR),
                ),
            )
            ->orderByDesc('created_at')
            ->get();

        $placas = $vehiculos->pluck('id_vehiculo')->all();

        $anulacionesActivasPorPlaca = ($placas !== [] && Schema::hasTable('solicitudes_anulacion_vehiculo'))
            ? SolicitudAnulacionVehiculo::query()
                ->with([
                    'solicitante:id,name',
                    'aprobadoContabilidadPor:id,name',
                ])
                ->whereIn('id_vehiculo', $placas)
                ->whereIn('estado', SolicitudAnulacionVehiculo::ESTADOS_ACTIVOS)
                ->orderByDesc('id')
                ->get()
                ->unique('id_vehiculo')
                ->keyBy('id_vehiculo')
            : collect();

        // Selección estricta de columnas livianas: evita cargar/descifrar los JSON pesados de auditoría en cada carga
        $columnasValidacion = [
            'id',
            'placa',
            'categoria_ingreso',
            'estado_revision',
            'checklist_recepcion_completado',
            'checklist_recepcion_at',
            'checklist_recepcion_user_id',
            'checklist_recepcion_datos',
            'recibio_duplicado',
            'tiene_segunda_llave',
            'estado_duplicado_llave',
            'id_tipo_contrato',
            'subido_por',
            'forma_pago',
            'ruta_documento',
            'ruta_cuv',
            'ruta_revision',
            'ruta_comprobante_pago',
            'ruta_cedula_cliente',
            'ruta_contrato_generado',
            'generacion_actas',
            'firma_nosotros',
            'firma_proveedor',
            'contrato_en_oficina',
            'contrato_posesion_at',
            'contrato_posesion_user_id',
            'observacion_firmas',
            'firmas_actualizado_en',
            'requiere_transferencia_dominio',
            'transferencia_dominio_saldada',
            'monto_transferencia_dominio',
            'ruta_comprobante_transferencia_dominio',
            'requiere_generar_matricula',
            'generar_matricula_saldada',
            'monto_generar_matricula',
            'ruta_comprobante_generar_matricula',
        ];
        if (Schema::hasColumn('validacion_documentos', 'id_lote_proveedor')) {
            $columnasValidacion[] = 'id_lote_proveedor';
        }

        $validacionesPorPlaca = $placas === []
            ? collect()
            : ValidacionDocumento::query()
                ->select($columnasValidacion)
                ->with([
                    'subidor:id,name,id_patio',
                    'subidor.patio:id_patio,nombre',
                    'usuarioPosesionContrato:id,name',
                    'usuarioChecklistRecepcion:id,name,id_patio',
                    'usuarioChecklistRecepcion.patio:id_patio,nombre',
                    'tipoContrato:id_tipo_contrato,nombre,requiere_documento,cantidad_documentos',
                ])
                ->whereIn('placa', $placas)
                ->orderByDesc('id')
                ->get()
                ->unique('placa')
                ->keyBy('placa');

        if ($puedeVerFinancieros && $placas !== []) {
            $this->sincronizarMultasDesdeAuditoria($vehiculos);
        }

        $esAdministrativo = $this->puedeSubirContrato($usuario);
        $ventasPorPlaca = ($esAdministrativo && $placas !== [])
            ? Venta::query()
                ->select([
                    'id_venta',
                    'id_vehiculo',
                    'id_user',
                    'id_cliente',
                    'estado',
                    'tipo_operacion',
                    'forma_pago',
                    'precio_venta',
                    'precio_acordado',
                    'fecha_venta',
                    'entrega_documentacion_fisica',
                    'created_at',
                ])
                ->with([
                    'user:id,name',
                    'cliente:id_cliente,nombre,apellido,cedula',
                    'credito:id_credito,id_venta,estado',
                ])
                ->whereIn('id_vehiculo', $placas)
                ->where('estado', '!=', 'cancelada')
                ->orderByDesc('id_venta')
                ->get()
                ->unique('id_vehiculo')
                ->keyBy('id_vehiculo')
            : collect();

        $relacionesDinamicas = [
            'custodias' => fn ($query) => $query
                ->with(
                    $esAdministrativo
                        ? [
                            'usuarioEntrega:id,name',
                            'usuarioEntrega.roles:id,name',
                            'usuarioRecepcion:id,name',
                            'usuarioRecepcion.roles:id,name',
                            'patioDestino:id_patio,nombre',
                            'patioActual:id_patio,nombre',
                        ]
                        : [
                            'usuarioEntrega:id,name',
                            'usuarioRecepcion:id,name',
                            'patioDestino:id_patio,nombre',
                            'patioActual:id_patio,nombre',
                        ],
                )
                ->orderByDesc('id_custodia'),
        ];

        if ($puedeVerFinancieros) {
            $relacionesDinamicas['multas'] = fn ($query) => $query
                ->with('pagador:id,name')
                ->orderByRaw("CASE WHEN estado = 'pendiente' THEN 0 ELSE 1 END")
                ->orderByDesc('id_multa');
            $relacionesDinamicas[] = 'credito.registrador:id,name';
            $relacionesDinamicas['pagos'] = fn ($query) => $query
                ->with('registrador:id,name')
                ->orderBy('id_pago');
        }

        $vehiculos->load($relacionesDinamicas);

        // Cargar herramientas de Bodega y solicitudes de Entrega-Recepción de Herramientas por placa
        $bodegaElementosPorPlaca = ($placas !== [] && Schema::hasTable('bodega_elementos'))
            ? BodegaElemento::query()
                ->whereIn('id_vehiculo', $placas)
                ->orderByDesc('en_custodia')
                ->orderBy('nombre')
                ->get()
                ->groupBy('id_vehiculo')
            : collect();

        $bodegaSolicitudesPendientesPorPlaca = ($placas !== [] && Schema::hasTable('bodega_solicitudes_recepcion'))
            ? BodegaSolicitudRecepcion::query()
                ->whereIn('id_vehiculo', $placas)
                ->where('estado', 'pendiente')
                ->selectRaw('id_vehiculo, COUNT(*) as total')
                ->groupBy('id_vehiculo')
                ->pluck('total', 'id_vehiculo')
            : collect();

        $custodiasHerramientasPorPlaca = ($placas !== [] && Schema::hasTable('custodia_herramientas_vehiculos'))
            ? CustodiaHerramientaVehiculo::query()
                ->with([
                    'usuarioEntrega:id,name',
                    'usuarioRecepcion:id,name',
                    'patioDestino:id_patio,nombre',
                ])
                ->whereIn('id_vehiculo', $placas)
                ->orderByDesc('id')
                ->get()
                ->unique('id_vehiculo')
                ->keyBy('id_vehiculo')
            : collect();

        $placasConFacturaVenta = ($esAdministrativo && $placas !== [] && Schema::hasTable('asientos_contables'))
            ? AsientoContable::query()
                ->whereIn('id_vehiculo', $placas)
                ->where('origen_modulo', 'Ventas')
                ->whereNotNull('ruta_factura')
                ->where('ruta_factura', '!=', '')
                ->pluck('id_vehiculo')
                ->flip()
            : collect();

        $ordenesMatriculaPorPlaca = ($esAdministrativo && $placas !== [] && Schema::hasTable('ordenes_pago_proveedores'))
            ? OrdenPagoProveedor::query()
                ->whereIn('vehiculo_id', $placas)
                ->where('categoria_pago', OrdenPagoProveedor::CATEGORIA_MATRICULA)
                ->where('estado', '!=', OrdenPagoProveedor::ESTADO_ANULADO)
                ->orderByDesc('id')
                ->get([
                    'id',
                    'numero_orden',
                    'vehiculo_id',
                    'monto',
                    'estado',
                    'observaciones',
                    'fecha_emision',
                    'fecha_pago',
                    'ruta_comprobante_pago',
                ])
                ->unique('vehiculo_id')
                ->keyBy('vehiculo_id')
            : collect();

        $saldosLotePorPlaca = ($puedeVerFinancieros && $placas !== [])
            ? $this->cargarSaldosLotePorPlaca($vehiculos, $validacionesPorPlaca)
            : [];

        $vehiculosPayload = $vehiculos->map(function (Vehiculo $vehiculo) use (
            $validacionesPorPlaca,
            $ventasPorPlaca,
            $puedeVerFinancieros,
            $puedeDescargarContrato,
            $esAdministrativo,
            $bodegaElementosPorPlaca,
            $bodegaSolicitudesPendientesPorPlaca,
            $custodiasHerramientasPorPlaca,
            $anulacionesActivasPorPlaca,
            $placasConFacturaVenta,
            $ordenesMatriculaPorPlaca,
            $saldosLotePorPlaca,
        ): array {
            $this->enriquecerVehiculo(
                $vehiculo,
                $validacionesPorPlaca->get($vehiculo->id_vehiculo),
                $puedeVerFinancieros,
                $puedeDescargarContrato,
                $ventasPorPlaca->get($vehiculo->id_vehiculo),
                $esAdministrativo,
                $ordenesMatriculaPorPlaca->get($vehiculo->id_vehiculo),
                $saldosLotePorPlaca[$vehiculo->id_vehiculo] ?? null,
            );

            $data = $vehiculo->toArray();
            $data['anio'] = $vehiculo->anio;
            $data['precio_venta'] = $vehiculo->precio_venta !== null ? (float) $vehiculo->precio_venta : null;
            $data['precio_final'] = $vehiculo->precio_final !== null ? (float) $vehiculo->precio_final : null;
            $data['kilometraje'] = $vehiculo->kilometraje !== null ? (int) $vehiculo->kilometraje : null;

            $estadoNombreNorm = mb_strtolower(trim((string) ($vehiculo->estado?->nombre ?? '')), 'UTF-8');
            $data['pendiente_factura_venta'] = $esAdministrativo
                && $estadoNombreNorm === 'vendido'
                && ! $placasConFacturaVenta->has($vehiculo->id_vehiculo);

            /** @var ?SolicitudAnulacionVehiculo $anulacionActiva */
            $anulacionActiva = $anulacionesActivasPorPlaca->get($vehiculo->id_vehiculo);
            $data['solicitud_anulacion_activa'] = $anulacionActiva === null ? null : [
                'id' => $anulacionActiva->id,
                'estado' => $anulacionActiva->estado,
                'motivo' => $anulacionActiva->motivo,
                'solicitante_nombre' => $anulacionActiva->solicitante?->name ?? 'Usuario',
                'solicitado_en' => $anulacionActiva->created_at?->format('d/m/Y H:i'),
                'aprobado_contabilidad_nombre' => $anulacionActiva->aprobadoContabilidadPor?->name,
                'aprobado_contabilidad_en' => $anulacionActiva->aprobado_contabilidad_at?->format('d/m/Y H:i'),
            ];

            // Adjuntar información de herramientas de Bodega y Entrega-Recepción en Patio
            $elementosPlaca = $bodegaElementosPorPlaca->get($vehiculo->id_vehiculo, collect());
            $custodiaHerr = $custodiasHerramientasPorPlaca->get($vehiculo->id_vehiculo);
            $pendientesBodega = (int) ($bodegaSolicitudesPendientesPorPlaca->get($vehiculo->id_vehiculo, 0));

            $enCustodiaBodegaCount = $elementosPlaca->where('en_custodia', true)->count();
            $estadoResumenHerramientas = match (true) {
                $elementosPlaca->isEmpty() => 'sin_herramientas',
                $custodiaHerr !== null && $custodiaHerr->estado === 'pendiente_recepcion' => 'pendiente_recepcion',
                $enCustodiaBodegaCount === 0 => 'recibido',
                default => 'sin_solicitar',
            };

            $data['herramientas_bodega'] = [
                'estado_resumen' => $estadoResumenHerramientas,
                'total_elementos' => $elementosPlaca->count(),
                'en_bodega_count' => $enCustodiaBodegaCount,
                'solicitudes_pendientes_bodega_count' => $pendientesBodega,
                'elementos' => $elementosPlaca->map(static fn (BodegaElemento $el): array => [
                    'id' => $el->id,
                    'nombre' => $el->nombre,
                    'categoria' => $el->categoria,
                    'cantidad' => $el->cantidad,
                    'estado_fisico' => $el->estado_fisico,
                    'ubicacion_bodega' => $el->ubicacion_bodega ?? '',
                    'ubicacion_actual' => $el->ubicacion_actual ?: ($el->en_custodia ? 'En Bodega' : 'En Vehículo / Patio'),
                    'en_custodia' => $el->en_custodia,
                    'observaciones' => $el->observaciones ?? '',
                ])->values()->all(),
                'custodia_activa' => $custodiaHerr ? [
                    'id' => $custodiaHerr->id,
                    'estado' => $custodiaHerr->estado,
                    'usuario_entrega' => $custodiaHerr->usuarioEntrega?->name,
                    'usuario_recepcion' => $custodiaHerr->usuarioRecepcion?->name,
                    'usuario_recepcion_id' => $custodiaHerr->usuario_recepcion_id,
                    'patio_destino' => $custodiaHerr->patioDestino?->nombre,
                    'patio_destino_id' => $custodiaHerr->patio_destino_id,
                    'elementos_ids' => is_array($custodiaHerr->elementos_ids) ? $custodiaHerr->elementos_ids : [],
                    'elementos_recibidos_ids' => is_array($custodiaHerr->elementos_recibidos_ids) ? $custodiaHerr->elementos_recibidos_ids : [],
                    'observacion' => $custodiaHerr->observacion ?? '',
                    'observacion_recepcion' => $custodiaHerr->observacion_recepcion ?? '',
                    'solicitado_en' => $custodiaHerr->solicitado_en?->toIso8601String(),
                    'recibido_en' => $custodiaHerr->recibido_en?->toIso8601String(),
                ] : null,
            ];

            if (! $puedeVerFinancieros) {
                unset(
                    $data['costo_adquisicion'],
                    $data['tiene_descuento_multas'],
                    $data['descuento_multas'],
                    $data['gastos_acumulados'],
                    $data['multas'],
                    $data['multas_detalle'],
                    $data['multas_pendientes_count'],
                    $data['multas_pendientes_total'],
                    $data['multas_requieren_revision_manual'],
                    $data['credito'],
                    $data['credito_detalle'],
                    $data['credito_vencido'],
                    $data['pagos'],
                    $data['pagos_detalle'],
                    $data['total_pagado'],
                    $data['saldo_pendiente_pago'],
                    $data['saldo_pendiente_lote'],
                    $data['saldo_pendiente_credito'],
                    $data['total_neto_lote'],
                    $data['lote_pago_resumen'],
                    $data['monto_pagado_proveedor'],
                    $data['saldo_pendiente_proveedor'],
                    $data['estado_pago_proveedor'],
                    $data['forma_pago'],
                    $data['cliente_vendedor'],
                    $data['clienteVendedor'],
                );
            }

            return $data;
        })
            ->sort(static function (array $a, array $b): int {
                $prioDiff = ((int) ($b['prioridad_alerta'] ?? 0)) <=> ((int) ($a['prioridad_alerta'] ?? 0));
                if ($prioDiff !== 0) {
                    return $prioDiff;
                }

                return strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
            })
            ->values();

        $usuario->load('patio:id_patio,nombre');

        return [
            'vehiculos' => $vehiculosPayload,
            'patios' => Patio::query()->orderBy('nombre')->get(['id_patio', 'nombre']),
            'usuarios' => User::query()
                ->with('patio:id_patio,nombre')
                ->orderBy('name')
                ->get(['id', 'name', 'id_patio']),
            'usuarioActual' => [
                'id' => $usuario->id,
                'name' => $usuario->name,
                'id_patio' => $usuario->id_patio,
                'patio_nombre' => $usuario->patio?->nombre,
                'es_admin' => $usuario->hasRole('Administrador'),
                'es_administrativo' => $this->puedeSubirContrato($usuario),
                'es_jefe_patio' => $usuario->hasRole('Jefe de Patio'),
                'es_contabilidad' => $usuario->hasRole('Contabilidad'),
                'es_solo_vendedor' => $esSoloVendedor,
                'puede_ver_datos_financieros' => $puedeVerFinancieros,
                'puede_ingresar_vehiculo' => $this->puedeIngresarVehiculo($usuario),
                'puede_subir_contrato' => $this->puedeSubirContrato($usuario),
                'puede_transferir_patio' => $this->puedeTransferirPatio($usuario),
                'puede_gestionar_patio' => $this->puedeGestionarPatioYEntregas($usuario),
            ],
        ];
    }

    /**
     * Calcula en lote (sin N+1) el saldo pendiente por placa desde Pago a Proveedores (lotes)
     * exclusivamente para vehículos de categoría `empresa` o `nuevos` vinculados a un lote.
     *
     * @param  Collection<int, Vehiculo>  $vehiculos
     * @param  Collection<string, ValidacionDocumento>  $validacionesPorPlaca
     * @return array<string, array{id_lote_proveedor: int|null, numero_lote: string|null, total_neto: float, monto_pagado: float, saldo_pendiente: float, estado_pago: string}>
     */
    private function cargarSaldosLotePorPlaca(Collection $vehiculos, Collection $validacionesPorPlaca): array
    {
        if (! Schema::hasTable('lotes_proveedores') || ! Schema::hasTable('lote_pagos_proveedores')) {
            return [];
        }

        $vehiculosEmpresa = $vehiculos->filter(static function (Vehiculo $vehiculo) use ($validacionesPorPlaca): bool {
            $validacion = $validacionesPorPlaca->get($vehiculo->id_vehiculo);
            $metodo = strtolower(trim((string) ($vehiculo->metodo_ingreso ?? $validacion?->categoria_ingreso ?? '')));

            return in_array($metodo, ['empresa', 'nuevos'], true);
        });

        if ($vehiculosEmpresa->isEmpty()) {
            return [];
        }

        $placasEmpresa = $vehiculosEmpresa->pluck('id_vehiculo')->map(static fn ($p): string => (string) $p)->values()->all();
        $loteIds = [];
        $expIds = [];

        foreach ($vehiculosEmpresa as $veh) {
            $val = $validacionesPorPlaca->get($veh->id_vehiculo);
            $idLote = $veh->id_lote_proveedor ?? $val?->id_lote_proveedor;
            if ($idLote !== null) {
                $loteIds[] = (int) $idLote;
            }
            if ($val !== null) {
                $expIds[] = (int) $val->id;
            }
        }
        $loteIds = array_values(array_unique($loteIds));
        $expIds = array_values(array_unique($expIds));

        [$asientosPorExp, $asientosPorPlaca] = LoteProveedor::cargarAsientosFacturasPorPlacasYExpedientes(
            $placasEmpresa,
            $expIds,
        );

        $lotesPorId = $loteIds !== []
            ? LoteProveedor::query()
                ->whereIn('id', $loteIds)
                ->get(['id', 'numero_lote', 'estado'])
                ->keyBy('id')
            : collect();

        $pagosLotes = LotePagoProveedor::query()
            ->where(static function ($q) use ($loteIds, $placasEmpresa): void {
                if ($loteIds !== []) {
                    $q->orWhereIn('id_lote_proveedor', $loteIds);
                }
                if ($placasEmpresa !== []) {
                    $q->orWhereIn('id_vehiculo', $placasEmpresa);
                }
            })
            ->get(['id', 'id_lote_proveedor', 'id_vehiculo', 'monto', 'estado']);

        $pagoIds = $pagosLotes->pluck('id')->all();
        $pagosPorId = $pagosLotes->keyBy('id');

        $asignacionesPorPago = ($pagoIds !== [] && Schema::hasTable('lote_pago_asignaciones'))
            ? DB::table('lote_pago_asignaciones')
                ->whereIn('lote_pago_id', $pagoIds)
                ->get(['lote_pago_id', 'vehiculo_id', 'monto'])
                ->groupBy('lote_pago_id')
            : collect();

        $pagadoPorPlaca = [];
        $tieneAsignacionPorPlaca = [];
        foreach ($asignacionesPorPago as $pagoId => $filasAsig) {
            /** @var ?LotePagoProveedor $pago */
            $pago = $pagosPorId->get($pagoId);
            if ($pago === null) {
                continue;
            }
            foreach ($filasAsig as $asig) {
                $placa = (string) $asig->vehiculo_id;
                $tieneAsignacionPorPlaca[$placa] = true;
                if ($pago->estado === LotePagoProveedor::ESTADO_PAGADO) {
                    $pagadoPorPlaca[$placa] = round(($pagadoPorPlaca[$placa] ?? 0.0) + (float) $asig->monto, 2);
                }
            }
        }

        // Compatibilidad con pagos heredados sin filas en lote_pago_asignaciones
        $loteConPagoCompletoHeredado = [];
        foreach ($pagosLotes as $pago) {
            if ($asignacionesPorPago->has($pago->id)) {
                continue;
            }
            if ($pago->id_vehiculo !== null && $pago->id_vehiculo !== '') {
                $placa = (string) $pago->id_vehiculo;
                $tieneAsignacionPorPlaca[$placa] = true;
                if ($pago->estado === LotePagoProveedor::ESTADO_PAGADO) {
                    $pagadoPorPlaca[$placa] = round(($pagadoPorPlaca[$placa] ?? 0.0) + (float) $pago->monto, 2);
                }
            } elseif ($pago->estado === LotePagoProveedor::ESTADO_PAGADO) {
                $loteRef = $lotesPorId->get((int) $pago->id_lote_proveedor);
                if ($loteRef !== null && $loteRef->estado === LoteProveedor::ESTADO_PAGADO) {
                    $loteConPagoCompletoHeredado[(int) $pago->id_lote_proveedor] = true;
                }
            }
        }

        $resultado = [];

        foreach ($vehiculosEmpresa as $veh) {
            $placa = (string) $veh->id_vehiculo;
            $val = $validacionesPorPlaca->get($placa);
            $idLote = $veh->id_lote_proveedor ?? $val?->id_lote_proveedor;
            $idLoteInt = $idLote !== null ? (int) $idLote : null;

            if ($idLoteInt === null && empty($tieneAsignacionPorPlaca[$placa])) {
                continue;
            }

            $asiento = ($val !== null ? ($asientosPorExp[(int) $val->id] ?? null) : null)
                ?? ($asientosPorPlaca[$placa] ?? null);
            $desglose = LoteProveedor::calcularDesgloseFiscalVehiculo($asiento, (float) ($veh->costo_adquisicion ?? 0));
            $totalNeto = round((float) $desglose['total_neto'], 2);

            $pagado = round((float) ($pagadoPorPlaca[$placa] ?? 0.0), 2);
            if ($pagado <= 0.0 && $idLoteInt !== null && ! empty($loteConPagoCompletoHeredado[$idLoteInt])) {
                $pagado = $totalNeto;
            }
            if ($totalNeto > 0 && $pagado > $totalNeto) {
                $pagado = $totalNeto;
            }

            $saldo = max(0.0, round($totalNeto - $pagado, 2));
            if ($totalNeto > 0 && $saldo <= 0.01) {
                $saldo = 0.0;
            }

            if ($totalNeto > 0 && $saldo <= 0.01) {
                $estadoPago = LoteProveedor::ESTADO_PAGADO;
            } elseif ($pagado > 0.009) {
                $estadoPago = LoteProveedor::ESTADO_PARCIAL;
            } else {
                $estadoPago = LoteProveedor::ESTADO_PENDIENTE;
            }

            $loteRef = $idLoteInt !== null ? $lotesPorId->get($idLoteInt) : null;

            $resultado[$placa] = [
                'id_lote_proveedor' => $idLoteInt,
                'numero_lote' => $loteRef?->numero_lote,
                'total_neto' => $totalNeto,
                'monto_pagado' => $pagado,
                'saldo_pendiente' => $saldo,
                'estado_pago' => $estadoPago,
            ];
        }

        return $resultado;
    }

    /**
     * @param  array{id_lote_proveedor: int|null, numero_lote: string|null, total_neto: float, monto_pagado: float, saldo_pendiente: float, estado_pago: string}|null  $saldoLote
     */
    private function enriquecerVehiculo(
        Vehiculo $vehiculo,
        ?ValidacionDocumento $validacion,
        bool $puedeVerFinancieros,
        bool $puedeDescargarContrato = true,
        ?Venta $venta = null,
        bool $incluirPosesionDocumentos = false,
        ?OrdenPagoProveedor $ordenPagoMatricula = null,
        ?array $saldoLote = null,
    ): void {
        $pendienteValidacion = $validacion !== null && $validacion->estado_revision !== 'aprobada';
        $vehiculo->setAttribute('validacion_estado_revision', $validacion?->estado_revision);
        $vehiculo->setAttribute('pendiente_validacion_documentos', $pendienteValidacion);

        $vehiculo->setAttribute(
            'imagen_url',
            $vehiculo->imagenPrincipal
                ? $this->resolverUrlImagen($vehiculo->imagenPrincipal->ruta_imagen)
                : null,
        );

        $vehiculo->setAttribute(
            'proveedor_nombre',
            $vehiculo->clienteVendedor?->nombre_completo
                ?? $vehiculo->proveedor?->nombre
                ?? $validacion?->subidor?->name
                ?? 'No registrado',
        );

        $cv = $vehiculo->clienteVendedor;
        $vehiculo->unsetRelation('clienteVendedor');

        if ($puedeVerFinancieros && $cv !== null) {
            $vehiculo->setAttribute('cliente_vendedor', [
                'id_cliente' => $cv->id_cliente,
                'nombre_completo' => $cv->nombre_completo,
                'cedula' => $cv->cedula,
                'telefono' => $cv->telefono,
                'direccion' => $cv->direccion,
                'correo' => $cv->correo,
                'tipo_cliente' => $cv->tipoCliente?->nombre ?? 'Vendedor',
            ]);
        } else {
            $vehiculo->setAttribute('cliente_vendedor', null);
        }

        $metodoIngreso = $vehiculo->metodo_ingreso ?? $validacion?->categoria_ingreso;
        $vehiculo->setAttribute(
            'metodo_ingreso',
            is_string($metodoIngreso) && trim($metodoIngreso) !== ''
                ? strtolower(trim($metodoIngreso))
                : null,
        );

        if ($puedeVerFinancieros) {
            $this->adjuntarIndicadoresMultas($vehiculo);
            $this->adjuntarIndicadoresPagosYCredito($vehiculo, $validacion, $saldoLote);
        }

        $this->adjuntarIndicadoresCustodia($vehiculo, $validacion, $incluirPosesionDocumentos);
        $this->adjuntarIndicadoresContrato($vehiculo, $validacion, $puedeDescargarContrato);
        $this->adjuntarExpedienteDocumental($vehiculo, $validacion, $puedeVerFinancieros, $puedeDescargarContrato);
        $this->adjuntarDocumentacionFisicaVenta($vehiculo, $venta);
        $this->adjuntarAlertaTraspasoPostventa($vehiculo, $validacion, $venta, $incluirPosesionDocumentos);
        $this->adjuntarTramitesAdministrativos($vehiculo, $validacion, $incluirPosesionDocumentos, $ordenPagoMatricula);
        $this->evaluarNivelAlerta($vehiculo, $puedeVerFinancieros);
    }

    /**
     * Adjunta el estado de Generación de Matrícula, Transferencia de Dominio y Verificación de Propietario
     * a nombre del concesionario (exclusivo para Administración y Administrador).
     */
    private function adjuntarTramitesAdministrativos(
        Vehiculo $vehiculo,
        ?ValidacionDocumento $validacion,
        bool $incluirTramites,
        ?OrdenPagoProveedor $ordenPagoMatricula = null,
    ): void {
        if (! $incluirTramites) {
            $vehiculo->setAttribute('tramites_administrativos', null);

            return;
        }

        $solicitarMatricula = (bool) ($vehiculo->solicitar_matricula || ($validacion?->requiere_generar_matricula ?? false));
        $matriculaSaldada = (bool) ($vehiculo->matricula_tramite_saldada || ($validacion?->generar_matricula_saldada ?? false));
        $montoMatricula = $vehiculo->monto_tramite_matricula !== null
            ? (float) $vehiculo->monto_tramite_matricula
            : ($validacion?->monto_generar_matricula !== null ? (float) $validacion->monto_generar_matricula : null);
        $rutaCompMat = $vehiculo->ruta_comprobante_tramite_matricula
            ?: $validacion?->ruta_comprobante_generar_matricula;

        $rutaMatAct = $vehiculo->ruta_matricula_actualizada
            ?: $vehiculo->documentos?->ruta_matricula_actualizada_pdf;

        $solicitarTransferencia = (bool) ($vehiculo->solicitar_transferencia || ($validacion?->requiere_transferencia_dominio ?? false));
        $transferenciaSaldada = (bool) ($vehiculo->transferencia_tramite_saldada || ($validacion?->transferencia_dominio_saldada ?? false));
        $montoTransferencia = $vehiculo->monto_tramite_transferencia !== null
            ? (float) $vehiculo->monto_tramite_transferencia
            : ($validacion?->monto_transferencia_dominio !== null ? (float) $validacion->monto_transferencia_dominio : null);
        $rutaCompTransf = $vehiculo->ruta_comprobante_tramite_transferencia
            ?: $validacion?->ruta_comprobante_transferencia_dominio;

        $verificadaEmpresa = (bool) ($vehiculo->transferencia_empresa_verificada ?? false);
        $alertaVerificarEmpresa = ($solicitarTransferencia || $solicitarMatricula) && ! $verificadaEmpresa;

        $vehiculo->setAttribute('tramites_administrativos', [
            'solicitar_matricula' => $solicitarMatricula,
            'matricula_saldada' => $matriculaSaldada,
            'monto_matricula' => $montoMatricula,
            'comprobante_matricula_url' => $rutaCompMat
                ? route('vehiculos.tramites-admin.comprobante', [$vehiculo->id_vehiculo, 'matricula'])
                : null,
            'tiene_matricula_actualizada' => is_string($rutaMatAct) && $rutaMatAct !== '',
            'matricula_actualizada_at' => $vehiculo->matricula_actualizada_at?->toIso8601String(),
            'matricula_actualizada_url' => (is_string($rutaMatAct) && $rutaMatAct !== '')
                ? route('vehiculos.matricula-actualizada.descargar', $vehiculo->id_vehiculo)
                : null,
            'solicitar_transferencia' => $solicitarTransferencia,
            'transferencia_saldada' => $transferenciaSaldada,
            'monto_transferencia' => $montoTransferencia,
            'comprobante_transferencia_url' => $rutaCompTransf
                ? route('vehiculos.tramites-admin.comprobante', [$vehiculo->id_vehiculo, 'transferencia'])
                : null,
            'transferencia_empresa_verificada' => $verificadaEmpresa,
            'transferencia_empresa_verificada_at' => $vehiculo->transferencia_empresa_verificada_at?->toIso8601String(),
            'propietario_empresa_confirmado' => $vehiculo->propietario_empresa_confirmado,
            'alerta_verificar_propietario_empresa' => $alertaVerificarEmpresa,
            'orden_pago_matricula' => $ordenPagoMatricula === null ? null : [
                'id' => $ordenPagoMatricula->id,
                'numero_orden' => $ordenPagoMatricula->numero_orden,
                'monto' => round((float) $ordenPagoMatricula->monto, 2),
                'estado' => $ordenPagoMatricula->estado,
                'observaciones' => $ordenPagoMatricula->observaciones,
                'fecha_emision' => $ordenPagoMatricula->fecha_emision?->format('d/m/Y H:i'),
                'fecha_pago' => $ordenPagoMatricula->fecha_pago?->format('d/m/Y H:i'),
                'comprobante_url' => (is_string($ordenPagoMatricula->ruta_comprobante_pago) && $ordenPagoMatricula->ruta_comprobante_pago !== '')
                    ? route('pagos-proveedores.comprobante.ver', $ordenPagoMatricula->id)
                    : null,
            ],
        ]);
    }

    /**
     * Evalúa la alerta post-venta a los 30+ días para vehículos vendidos bajo Contrato Propio
     * (excluyendo Poder, Contrato de mandato y Firma directa) cuyo traspaso aún no fue verificado.
     */
    private function adjuntarAlertaTraspasoPostventa(
        Vehiculo $vehiculo,
        ?ValidacionDocumento $validacion,
        ?Venta $venta,
        bool $incluirAlerta,
    ): void {
        if (! $incluirAlerta) {
            $vehiculo->setAttribute('alerta_traspaso_30_dias', false);
            $vehiculo->setAttribute('dias_desde_venta', null);
            $vehiculo->setAttribute('comprador_venta_nombre', null);
            $vehiculo->setAttribute('propietario_anterior_ingreso', null);

            return;
        }

        $estadoNorm = mb_strtolower(trim((string) ($vehiculo->estado?->nombre ?? '')), 'UTF-8');
        $esVendido = in_array($estadoNorm, ['vendido', 'entregado'], true);

        $tipoContratoNombre = mb_strtolower(
            trim((string) ($vehiculo->tipoContrato?->nombre ?? $validacion?->tipoContrato?->nombre ?? '')),
            'UTF-8',
        );
        $contratosPropios = [
            'contrato de compra y venta',
            'contrato directo',
            'doble contrato',
            'propietario',
            'propio',
        ];
        $esContratoPropio = in_array($tipoContratoNombre, $contratosPropios, true);

        $fechaVentaRef = $venta?->fecha_venta ?? $venta?->created_at;
        $diasDesdeVenta = $fechaVentaRef !== null
            ? max(0, (int) Carbon::parse($fechaVentaRef)->startOfDay()->diffInDays(now()->startOfDay(), false))
            : null;

        $yaVerificado = (bool) ($vehiculo->traspaso_propietario_verificado ?? false);
        $alertaActiva = $esVendido
            && $esContratoPropio
            && ! $yaVerificado
            && $diasDesdeVenta !== null
            && $diasDesdeVenta >= 30;

        $compradorNombre = $venta?->cliente
            ? trim(($venta->cliente->nombre ?? '').' '.($venta->cliente->apellido ?? ''))
            : null;
        $propietarioAnterior = $vehiculo->getAttribute('cliente_vendedor')['nombre_completo']
            ?? $vehiculo->proveedor?->nombre
            ?? null;

        $vehiculo->setAttribute('alerta_traspaso_30_dias', $alertaActiva);
        $vehiculo->setAttribute('dias_desde_venta', $diasDesdeVenta);
        $vehiculo->setAttribute('fecha_venta_postventa', $fechaVentaRef ? Carbon::parse($fechaVentaRef)->format('Y-m-d') : null);
        $vehiculo->setAttribute('comprador_venta_nombre', $compradorNombre ?: null);
        $vehiculo->setAttribute('propietario_anterior_ingreso', $propietarioAnterior);
        $vehiculo->setAttribute('traspaso_propietario_verificado', $yaVerificado);
        $vehiculo->setAttribute('ultimo_propietario_consultado', $vehiculo->ultimo_propietario_consultado);
    }

    private function adjuntarDocumentacionFisicaVenta(Vehiculo $vehiculo, ?Venta $venta): void
    {
        if ($venta === null) {
            $vehiculo->setAttribute('venta_documentacion_fisica', null);

            return;
        }

        $estadoVehiculo = mb_strtolower(trim((string) ($vehiculo->estado?->nombre ?? '')), 'UTF-8');
        $aplicaRecepcion = in_array($venta->estado, ['pendiente_documentacion_fisica', 'aprobada', 'pagada'], true)
            || in_array($estadoVehiculo, ['pendiente entrega documentación física', 'vendido', 'entregado'], true);

        if (! $aplicaRecepcion) {
            $vehiculo->setAttribute('venta_documentacion_fisica', null);
            $vehiculo->setAttribute('pendiente_recibir_docs_venta', false);

            return;
        }

        $esCredito = $venta->esVentaCredito();
        $requeridos = $venta->documentosRequeridosEntrega($esCredito);
        $entregaGuardada = is_array($venta->entrega_documentacion_fisica)
            ? $venta->entrega_documentacion_fisica
            : [];
        $docsGuardados = is_array($entregaGuardada['documentos'] ?? null)
            ? $entregaGuardada['documentos']
            : [];

        $documentosLista = [];
        $recibidosCount = 0;
        $entregadosCount = 0;

        foreach ($requeridos as $clave => $etiqueta) {
            $doc = is_array($docsGuardados[$clave] ?? null) ? $docsGuardados[$clave] : [];
            $entregado = (bool) ($doc['entregado_vendedor'] ?? false);
            $recibido = (bool) ($doc['recibido_administrativo'] ?? false);
            if ($entregado) {
                $entregadosCount++;
            }
            if ($recibido) {
                $recibidosCount++;
            }

            $documentosLista[] = [
                'clave' => $clave,
                'etiqueta' => $etiqueta,
                'entregado_vendedor' => $entregado,
                'recibido_administrativo' => $recibido,
                'fecha_entrega' => $doc['fecha_entrega'] ?? null,
                'fecha_recepcion' => $doc['fecha_recepcion'] ?? null,
            ];
        }

        $recepcionCompleta = count($documentosLista) > 0 && $recibidosCount === count($documentosLista);
        $pendienteRecibirDocsVenta = $estadoVehiculo === 'vendido'
            && ($entregaGuardada['estado'] ?? null) !== 'recibido_administracion'
            && ! $recepcionCompleta;

        $vehiculo->setAttribute('pendiente_recibir_docs_venta', $pendienteRecibirDocsVenta);

        $vehiculo->setAttribute('venta_documentacion_fisica', [
            'id_venta' => $venta->id_venta,
            'estado_venta' => $venta->estado,
            'es_credito' => $esCredito,
            'modalidad' => $esCredito ? 'credito' : 'contado',
            'vendedor_nombre' => $venta->user?->name ?? 'Vendedor',
            'comprador_nombre' => $venta->cliente?->nombre_completo ?? 'Sin registrar',
            'comprador_cedula' => $venta->cliente?->cedula ?? null,
            'precio_venta' => (float) ($venta->precio_venta ?: ($venta->precio_acordado ?: 0)),
            'estado_entrega' => $entregaGuardada['estado'] ?? 'pendiente_envio',
            'entregado_por_nombre' => $entregaGuardada['entregado_por_nombre'] ?? $venta->user?->name,
            'fecha_entrega' => $entregaGuardada['fecha_entrega'] ?? null,
            'observaciones_vendedor' => $entregaGuardada['observaciones_vendedor'] ?? null,
            'receptor_nombre' => $entregaGuardada['receptor_nombre'] ?? null,
            'fecha_recepcion' => $entregaGuardada['fecha_recepcion'] ?? null,
            'codigo_carpeta' => $entregaGuardada['codigo_carpeta'] ?? null,
            'observaciones_administrativo' => $entregaGuardada['observaciones_administrativo'] ?? null,
            'documentos' => $documentosLista,
            'total_documentos' => count($documentosLista),
            'entregados_count' => $entregadosCount,
            'recibidos_count' => $recibidosCount,
            'recepcion_completa' => count($documentosLista) > 0 && $recibidosCount === count($documentosLista),
        ]);
    }

    private function evaluarNivelAlerta(Vehiculo $vehiculo, bool $puedeVerFinancieros): void
    {
        $cfg = config('alertas_inventario', []);
        $prioridades = $cfg['prioridades'] ?? ['alto' => 3, 'medio' => 2, 'bajo' => 1, 'ninguno' => 0];
        $reglasAlto = $cfg['reglas']['alto'] ?? [];
        $reglasMedio = $cfg['reglas']['medio'] ?? [];
        $reglasBajo = $cfg['reglas']['bajo'] ?? [];
        $umbrales = $cfg['umbrales'] ?? [];

        $normalizarLista = static fn (array $items): array => array_map(
            static fn (string $s): string => mb_strtolower(trim($s), 'UTF-8'),
            $items,
        );

        $estadosProcesoVenta = $normalizarLista($cfg['estados_proceso_venta'] ?? ['En proceso de venta', 'Reservado']);
        $estadosVendido = $normalizarLista($cfg['estados_vendido'] ?? ['Vendido', 'Entregado']);
        $tiposSinArchivo = $normalizarLista($cfg['tipos_contrato_sin_archivo'] ?? ['Firma directa', 'Propietario Optimus']);

        $estadoNombre = mb_strtolower(trim((string) ($vehiculo->estado?->nombre ?? '')), 'UTF-8');
        $enProcesoVenta = in_array($estadoNombre, $estadosProcesoVenta, true);
        $esVendido = in_array($estadoNombre, $estadosVendido, true);

        $tipoContratoNombre = mb_strtolower(trim((string) ($vehiculo->getAttribute('tipo_contrato_nombre') ?? '')), 'UTF-8');
        $exentoContrato = in_array($tipoContratoNombre, $tiposSinArchivo, true)
            || $vehiculo->getAttribute('requiere_documento_contrato') === false
            || (bool) $vehiculo->getAttribute('contrato_en_posesion');
        $contratoPendiente = ! $exentoContrato && (bool) $vehiculo->getAttribute('contrato_pendiente');

        $motivosAlto = [];
        $motivosMedio = [];
        $motivosBajo = [];

        // === NIVEL ALTO ===
        if (($reglasAlto['pendiente_validacion_documentos'] ?? true) && (bool) $vehiculo->getAttribute('pendiente_validacion_documentos')) {
            $motivosAlto[] = 'Pendiente aprobar filtros en Validación de Documentos — No habilitado para venta';
        }

        $infoMatricula = $this->evaluarMatriculaCaducada($vehiculo);
        $vehiculo->setAttribute('matricula_caducada', $infoMatricula['caducada']);
        $vehiculo->setAttribute('matricula_alerta_info', $infoMatricula);

        if (($reglasAlto['matricula_caducada'] ?? true) && $infoMatricula['caducada'] && is_string($infoMatricula['mensaje'])) {
            $motivosAlto[] = $infoMatricula['mensaje'];
        }

        if (($reglasAlto['proceso_venta_sin_contrato'] ?? true) && $enProcesoVenta && $contratoPendiente) {
            $motivosAlto[] = 'En proceso de venta sin contrato subido';
        }
        if (($reglasAlto['vendido_sin_contrato'] ?? true) && $esVendido && $contratoPendiente) {
            $motivosAlto[] = 'Vendido sin contrato subido';
        }

        // === NIVEL MEDIO ===
        if ($puedeVerFinancieros) {
            $umbralMultas = (float) ($umbrales['multas_media'] ?? 0.0);
            $multasCount = (int) ($vehiculo->getAttribute('multas_pendientes_count') ?? 0);
            $multasTotal = (float) ($vehiculo->getAttribute('multas_pendientes_total') ?? 0.0);

            if (($reglasMedio['multas_pendientes'] ?? true) && ($multasCount > 0 || $multasTotal > $umbralMultas)) {
                $motivosMedio[] = $multasTotal > 0
                    ? sprintf('Multas pendientes: $%s (%d)', number_format($multasTotal, 2, '.', ','), $multasCount)
                    : sprintf('%d multa(s) pendiente(s) por revisar', $multasCount);
            }

            if (($reglasMedio['credito_vencido'] ?? true) && (bool) $vehiculo->getAttribute('credito_vencido')) {
                $motivosMedio[] = 'Crédito de adquisición vencido';
            }

            $umbralSaldo = (float) ($umbrales['saldo_credito_media'] ?? 0.0);
            $saldoPendiente = (float) ($vehiculo->getAttribute('saldo_pendiente_pago') ?? 0.0);
            if (($reglasMedio['saldo_pendiente_compra'] ?? true) && $saldoPendiente > max($umbralSaldo, 0.009)) {
                $motivosMedio[] = sprintf('Saldo pendiente de compra: $%s', number_format($saldoPendiente, 2, '.', ','));
            }
        }

        // === NIVEL BAJO ===
        $metodoIngreso = strtolower(trim((string) ($vehiculo->getAttribute('metodo_ingreso') ?? '')));
        if (
            ($reglasBajo['llaves_pendientes_recepcion'] ?? true)
            && in_array($metodoIngreso, ['empresa', 'nuevos'], true)
            && ! (bool) $vehiculo->llaves_en_posesion
        ) {
            $motivosBajo[] = 'Llaves pendientes de recepción física';
        }

        if (($reglasBajo['rtv_vencida_o_proxima'] ?? true) && $vehiculo->fecha_caducidad_revision !== null) {
            $diasLimite = (int) ($umbrales['dias_rtv_por_vencer_baja'] ?? 30);
            $diffDias = (int) now()->startOfDay()->diffInDays($vehiculo->fecha_caducidad_revision->copy()->startOfDay(), false);
            if ($diffDias < 0) {
                $motivosBajo[] = 'RTV vencida';
            } elseif ($diffDias <= $diasLimite) {
                $motivosBajo[] = "RTV próxima a vencer ({$diffDias} días)";
            }
        }

        if (($reglasBajo['documentos_menores_pendientes'] ?? true)) {
            if ($contratoPendiente && ! $enProcesoVenta && ! $esVendido) {
                $motivosBajo[] = 'Contrato pendiente de subir';
            }

            $custodiaActual = $vehiculo->getAttribute('custodia_actual');
            if (is_array($custodiaActual)) {
                $estadoPorItem = [];
                foreach ($custodiaActual as $c) {
                    if (isset($c['item'])) {
                        $estadoPorItem[$c['item']] = $c['estado'] ?? 'sin_asignar';
                    }
                }
                if (($estadoPorItem['matricula'] ?? 'sin_asignar') !== 'recibido') {
                    $motivosBajo[] = 'Matrícula pendiente en custodia';
                }
                if (($estadoPorItem['rtv'] ?? 'sin_asignar') !== 'recibido') {
                    $motivosBajo[] = 'RTV pendiente en custodia';
                }
            }
        }

        $nivel = 'ninguno';
        if ($motivosAlto !== []) {
            $nivel = 'alto';
        } elseif ($motivosMedio !== []) {
            $nivel = 'medio';
        } elseif ($motivosBajo !== []) {
            $nivel = 'bajo';
        }

        $vehiculo->setAttribute('nivel_alerta', $nivel);
        $vehiculo->setAttribute('prioridad_alerta', (int) ($prioridades[$nivel] ?? 0));
        $vehiculo->setAttribute('motivos_alerta', [...$motivosAlto, ...$motivosMedio, ...$motivosBajo]);
        $vehiculo->setAttribute('es_vendido', $esVendido);
    }

    /**
     * Evalúa de forma determinista si la matrícula anual del vehículo venció según
     * el calendario oficial de Ecuador (último dígito de la placa => mes límite).
     *
     * @return array{
     *     caducada: bool,
     *     ultimo_digito: int|null,
     *     mes_limite: int|null,
     *     nombre_mes_limite: string|null,
     *     anio_actual: int,
     *     ultimo_anio_pagado: int|null,
     *     mensaje: string|null
     * }
     */
    public function evaluarMatriculaCaducada(
        Vehiculo $vehiculo,
        ?Carbon $fechaReferencia = null,
    ): array {
        $fecha = $fechaReferencia ?? now();
        $anioActual = (int) $fecha->year;
        $mesActual = (int) $fecha->month;

        $cfg = config('alertas_inventario', []);
        $estadosVendido = array_map(
            static fn (string $s): string => mb_strtolower(trim($s), 'UTF-8'),
            $cfg['estados_vendido'] ?? ['Vendido', 'Entregado'],
        );
        $estadoNombre = mb_strtolower(trim((string) ($vehiculo->estado?->nombre ?? '')), 'UTF-8');

        $resultadoBase = [
            'caducada' => false,
            'ultimo_digito' => null,
            'mes_limite' => null,
            'nombre_mes_limite' => null,
            'anio_actual' => $anioActual,
            'ultimo_anio_pagado' => $vehiculo->ultimo_anio_matricula_pagada !== null
                ? (int) $vehiculo->ultimo_anio_matricula_pagada
                : null,
            'mensaje' => null,
        ];

        // Solo aplica a vehículos NO vendidos que permanecen activos en inventario
        if (in_array($estadoNombre, $estadosVendido, true)) {
            return $resultadoBase;
        }

        // Extraer último dígito numérico de la placa
        if (preg_match('/(\d)\D*$/', (string) $vehiculo->id_vehiculo, $coincidencia) !== 1) {
            return $resultadoBase;
        }

        $ultimoDigito = (int) $coincidencia[1];
        $calendario = $cfg['calendario_matriculacion_placa'] ?? [
            1 => 2, 2 => 3, 3 => 4, 4 => 5, 5 => 6,
            6 => 7, 7 => 8, 8 => 9, 9 => 10, 0 => 11,
        ];
        $mesesNombres = $cfg['meses_nombres'] ?? [
            1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril',
            5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto',
            9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
        ];

        $mesLimite = isset($calendario[$ultimoDigito]) ? (int) $calendario[$ultimoDigito] : null;
        if ($mesLimite === null) {
            return $resultadoBase;
        }

        $nombreMes = (string) ($mesesNombres[$mesLimite] ?? "Mes {$mesLimite}");
        $ultimoAnioPagado = $vehiculo->ultimo_anio_matricula_pagada !== null
            ? (int) $vehiculo->ultimo_anio_matricula_pagada
            : null;
        $yaPagadaAnioActual = $ultimoAnioPagado !== null && $ultimoAnioPagado >= $anioActual;

        // Si el vehículo ingresó al inventario este mismo año DESPUÉS de su mes límite ordinario,
        // no se dispara alerta este año (su próximo vencimiento será en el año siguiente).
        $fechaIngreso = $vehiculo->created_at !== null
            ? Carbon::parse($vehiculo->created_at)
            : null;
        $exentoPorIngresoReciente = $fechaIngreso !== null && (
            (int) $fechaIngreso->year > $anioActual
            || ((int) $fechaIngreso->year === $anioActual && (int) $fechaIngreso->month > $mesLimite)
        );

        $caducada = ! $yaPagadaAnioActual
            && ! $exentoPorIngresoReciente
            && $mesActual > $mesLimite;

        return [
            'caducada' => $caducada,
            'ultimo_digito' => $ultimoDigito,
            'mes_limite' => $mesLimite,
            'nombre_mes_limite' => $nombreMes,
            'anio_actual' => $anioActual,
            'ultimo_anio_pagado' => $ultimoAnioPagado,
            'mensaje' => $caducada
                ? "🚨 Matrícula caducada — Hay que pagar (Dígito {$ultimoDigito} venció en {$nombreMes})"
                : null,
        ];
    }

    private function adjuntarIndicadoresMultas(Vehiculo $vehiculo): void
    {
        $multasDetalle = $vehiculo->multas->map(static fn (MultaVehiculo $multa): array => [
            'id_multa' => $multa->id_multa,
            'fuente' => $multa->fuente ?? 'Auditoría',
            'concepto' => $multa->concepto,
            'valor' => (float) $multa->valor,
            'requiere_revision_manual' => (float) $multa->valor <= 0.0,
            'fecha_infraccion' => $multa->fecha_infraccion,
            'estado' => $multa->estado,
            'pagado_por' => $multa->pagador?->name,
            'pagado_en' => $multa->pagado_en?->toIso8601String(),
            'comprobante_url' => $multa->ruta_comprobante_pago === null
                ? null
                : route('vehiculos.multas.comprobante', [$vehiculo->id_vehiculo, $multa->id_multa]),
        ])->values();

        $multasPendientes = $multasDetalle->where('estado', 'pendiente');

        $vehiculo->setAttribute('multas_detalle', $multasDetalle);
        $vehiculo->setAttribute('multas_pendientes_count', $multasPendientes->count());
        $vehiculo->setAttribute('multas_pendientes_total', round((float) $multasPendientes->sum('valor'), 2));
        $vehiculo->setAttribute(
            'multas_requieren_revision_manual',
            $multasPendientes->contains(static fn (array $m): bool => $m['requiere_revision_manual']),
        );
    }

    private function adjuntarIndicadoresCustodia(
        Vehiculo $vehiculo,
        ?ValidacionDocumento $validacion,
        bool $incluirPosesionDocumentos = false,
    ): void {
        $custodiaActual = [];
        $datosChecklist = is_array($validacion?->checklist_recepcion_datos)
            ? $validacion->checklist_recepcion_datos
            : [];
        $docChecklist = is_array($datosChecklist['checklist_documentacion'] ?? null)
            ? $datosChecklist['checklist_documentacion']
            : [];
        $docsAsesorLista = array_map(
            static fn (mixed $d): string => mb_strtolower(trim((string) $d), 'UTF-8'),
            is_array($vehiculo->documentos_recibidos_asesor) && $vehiculo->documentos_recibidos_asesor !== []
                ? $vehiculo->documentos_recibidos_asesor
                : (is_array($datosChecklist['documentos_recibidos_asesor'] ?? null)
                    ? $datosChecklist['documentos_recibidos_asesor']
                    : []),
        );

        $llavesRecibidasAsesor = (int) ($vehiculo->llaves_recibidas_asesor ?? 0);
        if ($llavesRecibidasAsesor <= 0) {
            $llavesRecibidasAsesor = (int) ($datosChecklist['llaves_recibidas_asesor'] ?? 0);
        }
        if ($llavesRecibidasAsesor <= 0 && (bool) ($docChecklist['tiene_llaves'] ?? false)) {
            $llavesRecibidasAsesor = max(1, (int) ($docChecklist['cantidad_llaves_recibidas'] ?? 1));
        }

        $itemsMarcadosPorAsesor = [
            'matricula' => (bool) ($docChecklist['tiene_matricula'] ?? false)
                || collect($docsAsesorLista)->contains(static fn (string $d): bool => str_contains($d, 'matrícula') || str_contains($d, 'matricula')),
            'rtv' => (bool) ($docChecklist['tiene_rtv'] ?? false)
                || collect($docsAsesorLista)->contains(static fn (string $d): bool => str_contains($d, 'rtv') || str_contains($d, 'revisión') || str_contains($d, 'revision')),
            'llaves' => (bool) ($docChecklist['tiene_llaves'] ?? false)
                || $llavesRecibidasAsesor > 0
                || collect($docsAsesorLista)->contains(static fn (string $d): bool => str_contains($d, 'llave')),
        ];

        $asesorFallback = $vehiculo->asesorChecklistRecepcion
            ?? $validacion?->usuarioChecklistRecepcion
            ?? $validacion?->subidor;
        $fechaFallbackAsesor = $vehiculo->checklist_recepcion_asesor_at
            ?? $validacion?->checklist_recepcion_at;
        $patioFallbackAsesor = $vehiculo->patio?->nombre
            ?? $asesorFallback?->patio?->nombre
            ?? 'En poder del asesor';
        $obsExtraAsesor = trim((string) ($docChecklist['observacion'] ?? ''));

        $incluirDocsFisicosAdmin = strtolower(trim((string) ($vehiculo->metodo_ingreso ?? ''))) === 'particular'
            || (bool) ($validacion?->checklist_docs_fisicos_enviado ?? false)
            || $vehiculo->custodias->contains(
                static fn (CustodiaDocumentoVehiculo $c): bool => array_key_exists($c->item, CustodiaDocumentoVehiculo::ITEMS_DOCS_FISICOS_ADMIN),
            );

        $itemsCustodia = $incluirDocsFisicosAdmin
            ? CustodiaDocumentoVehiculo::todosLosItems()
            : CustodiaDocumentoVehiculo::ITEMS;

        foreach ($itemsCustodia as $clave => $etiqueta) {
            /** @var CustodiaDocumentoVehiculo|null $ultimo */
            $ultimo = $vehiculo->custodias->firstWhere('item', $clave);

            if ($ultimo === null && ($itemsMarcadosPorAsesor[$clave] ?? false)) {
                $obsFallback = $clave === 'llaves'
                    ? sprintf(
                        'Recibido por el asesor (%d llave%s)%s',
                        max(1, $llavesRecibidasAsesor),
                        max(1, $llavesRecibidasAsesor) === 1 ? '' : 's',
                        $obsExtraAsesor !== '' ? " · {$obsExtraAsesor}" : '',
                    )
                    : ('Recibido por el asesor en Checklist de Recepción'.($obsExtraAsesor !== '' ? " · {$obsExtraAsesor}" : ''));

                $custodiaActual[] = [
                    'item' => $clave,
                    'etiqueta' => $etiqueta,
                    'id_custodia' => null,
                    'estado' => 'en_poder_asesor',
                    'usuario_entrega' => $asesorFallback?->name ?? 'Asesor / Vendedor',
                    'usuario_entrega_id' => $asesorFallback?->id,
                    'usuario_recepcion' => $asesorFallback?->name ?? 'Asesor / Vendedor',
                    'usuario_recepcion_id' => $asesorFallback?->id,
                    'patio_destino' => null,
                    'patio_actual' => $patioFallbackAsesor,
                    'solicitado_en' => $fechaFallbackAsesor?->toIso8601String(),
                    'recibido_en' => $fechaFallbackAsesor?->toIso8601String(),
                    'observacion' => $obsFallback,
                    'cantidad_llaves' => $clave === 'llaves' && $llavesRecibidasAsesor > 0 ? $llavesRecibidasAsesor : null,
                ];

                continue;
            }

            $estadoFila = $ultimo?->estado ?? 'sin_asignar';
            $nombreEntrega = $ultimo?->usuarioEntrega?->name;
            $nombreRecepcion = $ultimo?->usuarioRecepcion?->name
                ?? ($estadoFila === 'en_poder_asesor' ? $nombreEntrega : null);

            $custodiaActual[] = [
                'item' => $clave,
                'etiqueta' => $etiqueta,
                'id_custodia' => $ultimo?->id_custodia,
                'estado' => $estadoFila,
                'usuario_entrega' => $nombreEntrega,
                'usuario_entrega_id' => $ultimo?->usuario_entrega_id,
                'usuario_recepcion' => $nombreRecepcion,
                'usuario_recepcion_id' => $ultimo?->usuario_recepcion_id,
                'patio_destino' => $ultimo?->patioDestino?->nombre,
                'patio_actual' => $ultimo?->patioActual?->nombre
                    ?? $vehiculo->patio?->nombre
                    ?? ($estadoFila === 'en_poder_asesor' ? $patioFallbackAsesor : 'Sin asignar'),
                'solicitado_en' => $ultimo?->solicitado_en?->toIso8601String(),
                'recibido_en' => $ultimo?->recibido_en?->toIso8601String(),
                'observacion' => $ultimo?->observacion,
                'cantidad_llaves' => $clave === 'llaves' && $llavesRecibidasAsesor > 0 ? $llavesRecibidasAsesor : null,
            ];
        }

        $custodiaLlaves = $vehiculo->custodias->firstWhere('item', 'llaves');
        $custodiaMatricula = $vehiculo->custodias->firstWhere('item', 'matricula');
        $custodiaRtv = $vehiculo->custodias->firstWhere('item', 'rtv');

        $rutaMatricula = $vehiculo->documentos?->ruta_matricula ?? $validacion?->ruta_documento;
        $tieneMatriculaCargada = $this->tieneRuta($rutaMatricula)
            || in_array($custodiaMatricula?->estado, ['recibido', 'en_poder_asesor'], true)
            || ($itemsMarcadosPorAsesor['matricula'] ?? false);

        $vehiculo->setAttribute('custodia_actual', $custodiaActual);
        $vehiculo->setAttribute('entrega_llaves_solicitada', $custodiaLlaves !== null);
        $vehiculo->setAttribute('entrega_llaves_estado', $custodiaLlaves?->estado ?? 'sin_asignar');

        $estadoDuplicado = $vehiculo->estado_duplicado_llave ?? $validacion?->estado_duplicado_llave ?? null;
        $recibioDuplicado = (bool) ($vehiculo->recibio_duplicado ?? $validacion?->recibio_duplicado ?? false);
        $tieneSegundaLlave = (bool) ($vehiculo->tiene_segunda_llave ?? $validacion?->tiene_segunda_llave ?? false);
        $cantidadLlavesCalc = max(
            (int) ($vehiculo->cantidad_llaves_fisicas ?? 0),
            (int) ($vehiculo->cantidad_llaves_confirmadas ?? 0),
            (int) $llavesRecibidasAsesor,
        );
        if ($estadoDuplicado === 'recibido') {
            $cantidadLlavesCalc = max(2, $cantidadLlavesCalc);
        } elseif (in_array($estadoDuplicado, ['pendiente_seguimiento', 'sin_duplicado'], true)) {
            $cantidadLlavesCalc = max(1, $cantidadLlavesCalc);
        }
        $vehiculo->setAttribute('cantidad_llaves', $cantidadLlavesCalc);
        $vehiculo->setAttribute('recibio_duplicado', $recibioDuplicado);
        $vehiculo->setAttribute('tiene_segunda_llave', $tieneSegundaLlave);
        $vehiculo->setAttribute('estado_duplicado_llave', $estadoDuplicado);
        $vehiculo->setAttribute('alerta_duplicado_llave', $estadoDuplicado === 'pendiente_seguimiento');

        $filaLlaves = collect($custodiaActual)->firstWhere('item', 'llaves') ?? [];
        $llavesCustodiaEstadoRaw = (string) ($filaLlaves['estado'] ?? 'sin_asignar');
        $llavesCustodiaEstado = match ($llavesCustodiaEstadoRaw) {
            'recibido' => 'Recibido',
            'pendiente_recepcion' => 'Pendiente',
            'en_poder_asesor' => 'En poder del asesor',
            default => 'Sin asignar',
        };
        $llavesPendienteRecibir = in_array($llavesCustodiaEstadoRaw, ['pendiente_recepcion', 'en_poder_asesor'], true);
        $llavesPoseedorNombre = match ($llavesCustodiaEstadoRaw) {
            'recibido' => $filaLlaves['usuario_recepcion']
                ?? $filaLlaves['patio_actual']
                ?? 'Administración',
            'pendiente_recepcion' => $filaLlaves['usuario_entrega']
                ?? $filaLlaves['usuario_recepcion']
                ?? 'En tránsito',
            'en_poder_asesor' => $filaLlaves['usuario_recepcion']
                ?? $filaLlaves['usuario_entrega']
                ?? $asesorFallback?->name
                ?? 'Vendedor / Asesor',
            default => (bool) $vehiculo->llaves_en_posesion
                ? ($vehiculo->patio?->nombre ?? 'Administración')
                : null,
        };

        $vehiculo->setAttribute('llaves_custodia_estado', $llavesCustodiaEstado);
        $vehiculo->setAttribute('llaves_custodia_estado_raw', $llavesCustodiaEstadoRaw);
        $vehiculo->setAttribute('llaves_poseedor_nombre', $llavesPoseedorNombre);
        $vehiculo->setAttribute('llaves_pendiente_recibir', $llavesPendienteRecibir);
        $vehiculo->setAttribute('tiene_matricula_cargada', $tieneMatriculaCargada);
        $vehiculo->setAttribute('custodia_rtv_recibida', $custodiaRtv?->estado === 'recibido');

        $esNuevo = strtolower(trim((string) ($vehiculo->metodo_ingreso ?? ''))) === 'nuevos';
        $vehiculo->setAttribute(
            'es_placa_temporal',
            $esNuevo && CompletarFichaMatriculaNuevoService::esPlacaTemporal($vehiculo->id_vehiculo),
        );
        $vehiculo->setAttribute(
            'ficha_nuevo_pendiente',
            CompletarFichaMatriculaNuevoService::tieneFichaPendiente($vehiculo, $tieneMatriculaCargada),
        );

        if ($incluirPosesionDocumentos) {
            $vehiculo->setAttribute(
                'posesion_documentos',
                $this->construirResumenPosesionDocumentos(
                    $custodiaMatricula,
                    $custodiaRtv,
                    $itemsMarcadosPorAsesor,
                    $asesorFallback,
                ),
            );
        }
    }

    /**
     * Resume quién tiene actualmente la posesión física de Matrícula y RTV (sin N+1).
     *
     * @param  array<string, bool>  $itemsMarcadosPorAsesor
     * @return array{
     *     poseedor_nombre: ?string,
     *     poseedor_rol: ?string,
     *     destinatario_nombre: ?string,
     *     estado_posesion: string,
     *     documentos_en_posesion: list<string>
     * }
     */
    private function construirResumenPosesionDocumentos(
        ?CustodiaDocumentoVehiculo $custodiaMatricula,
        ?CustodiaDocumentoVehiculo $custodiaRtv,
        array $itemsMarcadosPorAsesor = [],
        ?User $asesorFallback = null,
    ): array {
        $mapa = [
            'Matrícula' => $custodiaMatricula,
            'RTV' => $custodiaRtv,
        ];

        $enTransito = [];
        $recibidos = [];

        foreach ($mapa as $etiqueta => $registro) {
            if ($registro === null) {
                continue;
            }
            if ($registro->estado === 'pendiente_recepcion') {
                $enTransito[$etiqueta] = $registro;
            } elseif (in_array($registro->estado, ['recibido', 'en_poder_asesor'], true)) {
                $recibidos[$etiqueta] = $registro;
            }
        }

        if ($enTransito !== []) {
            $principal = collect($enTransito)->sortByDesc('id_custodia')->first();
            $poseedor = $principal?->usuarioEntrega ?? $principal?->usuarioRecepcion;

            return [
                'poseedor_nombre' => $poseedor?->name,
                'poseedor_rol' => $poseedor?->roles?->first()?->name,
                'destinatario_nombre' => $principal?->usuarioRecepcion?->name,
                'estado_posesion' => 'en_transito',
                'documentos_en_posesion' => array_keys($enTransito),
            ];
        }

        if ($recibidos !== []) {
            $principal = collect($recibidos)->sortByDesc('id_custodia')->first();
            $poseedor = $principal?->usuarioRecepcion ?? $principal?->usuarioEntrega;

            return [
                'poseedor_nombre' => $poseedor?->name,
                'poseedor_rol' => $poseedor?->roles?->first()?->name,
                'destinatario_nombre' => null,
                'estado_posesion' => 'en_posesion',
                'documentos_en_posesion' => array_keys($recibidos),
            ];
        }

        $docsFallback = [];
        if (($itemsMarcadosPorAsesor['matricula'] ?? false) === true) {
            $docsFallback[] = 'Matrícula';
        }
        if (($itemsMarcadosPorAsesor['rtv'] ?? false) === true) {
            $docsFallback[] = 'RTV';
        }

        if ($docsFallback !== [] && $asesorFallback !== null) {
            return [
                'poseedor_nombre' => $asesorFallback->name,
                'poseedor_rol' => 'Vendedor',
                'destinatario_nombre' => null,
                'estado_posesion' => 'en_posesion',
                'documentos_en_posesion' => $docsFallback,
            ];
        }

        return [
            'poseedor_nombre' => null,
            'poseedor_rol' => null,
            'destinatario_nombre' => null,
            'estado_posesion' => 'sin_registro',
            'documentos_en_posesion' => [],
        ];
    }

    /**
     * @param  array{id_lote_proveedor: int|null, numero_lote: string|null, total_neto: float, monto_pagado: float, saldo_pendiente: float, estado_pago: string}|null  $saldoLote
     */
    private function adjuntarIndicadoresPagosYCredito(
        Vehiculo $vehiculo,
        ?ValidacionDocumento $validacion,
        ?array $saldoLote = null,
    ): void {
        $pagosDetalle = $vehiculo->pagos->map(static fn (PagoVehiculo $pago): array => [
            'id_pago' => $pago->id_pago,
            'monto' => (float) $pago->monto,
            'tipo_pago' => $pago->tipo_pago,
            'fecha_pago' => $pago->fecha_pago?->format('Y-m-d'),
            'registrado_por' => $pago->registrador?->name,
            'comprobante_url' => route('vehiculos.pagos.comprobante', [$vehiculo->id_vehiculo, $pago->id_pago]),
        ])->values();

        $costoAdq = round((float) ($vehiculo->costo_adquisicion ?? 0), 2);
        $totalPagado = round((float) $pagosDetalle->sum('monto'), 2);
        $saldoPendientePago = max(0.0, round($costoAdq - $totalPagado, 2));

        $creditoVencido = $vehiculo->credito !== null
            && $vehiculo->credito->estado === 'pendiente'
            && $vehiculo->credito->fecha_vencimiento !== null
            && $vehiculo->credito->fecha_vencimiento->copy()->endOfDay()->isPast();

        $metodoIngreso = strtolower(trim((string) ($vehiculo->metodo_ingreso ?? $validacion?->categoria_ingreso ?? '')));
        $esEmpresaONuevos = in_array($metodoIngreso, ['empresa', 'nuevos'], true);

        if ($esEmpresaONuevos) {
            if ($saldoLote !== null) {
                $saldoPendienteLote = round((float) $saldoLote['saldo_pendiente'], 2);
                $totalPagado = round((float) $saldoLote['monto_pagado'], 2);
                $saldoPendientePago = $saldoPendienteLote;

                $vehiculo->setAttribute('saldo_pendiente_lote', $saldoPendienteLote);
                $vehiculo->setAttribute('saldo_pendiente_credito', $saldoPendienteLote);
                $vehiculo->setAttribute('total_neto_lote', round((float) $saldoLote['total_neto'], 2));
                $vehiculo->setAttribute('lote_pago_resumen', $saldoLote);
            } else {
                $vehiculo->setAttribute('saldo_pendiente_lote', $saldoPendientePago);
                $vehiculo->setAttribute('saldo_pendiente_credito', $saldoPendientePago);
                $vehiculo->setAttribute('total_neto_lote', null);
                $vehiculo->setAttribute('lote_pago_resumen', null);
            }
        } else {
            $vehiculo->setAttribute('saldo_pendiente_lote', null);
            $vehiculo->setAttribute('total_neto_lote', null);
            $vehiculo->setAttribute('lote_pago_resumen', null);
        }

        $vehiculo->setAttribute(
            'forma_pago',
            $validacion?->forma_pago
                ?? ($vehiculo->credito ? 'credito' : ($pagosDetalle->isNotEmpty() ? $pagosDetalle->first()['tipo_pago'] : null)),
        );
        $vehiculo->setAttribute('pagos_detalle', $pagosDetalle);
        $vehiculo->setAttribute('total_pagado', $totalPagado);
        $vehiculo->setAttribute('saldo_pendiente_pago', $saldoPendientePago);
        $vehiculo->setAttribute('credito_vencido', $creditoVencido);
        $vehiculo->setAttribute('credito_detalle', $vehiculo->credito === null ? null : [
            'id_credito' => $vehiculo->credito->id_credito,
            'monto_total' => (float) $vehiculo->credito->monto_total,
            'fecha_vencimiento' => $vehiculo->credito->fecha_vencimiento?->format('Y-m-d'),
            'estado' => $vehiculo->credito->estado,
            'observaciones' => $vehiculo->credito->observaciones,
            'registrado_por' => $vehiculo->credito->registrador?->name,
        ]);
    }

    private function adjuntarIndicadoresContrato(
        Vehiculo $vehiculo,
        ?ValidacionDocumento $validacion,
        bool $puedeDescargarContrato = true,
    ): void {
        $esEmpresa = strtolower(trim((string) ($vehiculo->metodo_ingreso ?? ''))) === 'empresa';
        $tipoContrato = $vehiculo->tipoContrato ?? $validacion?->tipoContrato;
        if ($esEmpresa && $tipoContrato === null) {
            $tipoContrato = TipoContrato::firstOrCreate(
                ['nombre' => 'Contrato de compra y venta'],
                ['requiere_documento' => true, 'cantidad_documentos' => 1],
            );
        }
        $tipoContratoNombre = $tipoContrato?->nombre;
        $requiereDocContrato = $tipoContrato !== null ? (bool) $tipoContrato->requiere_documento : false;
        $cantidadContratosRequeridos = $tipoContrato !== null ? $tipoContrato->cantidadDocumentosRequeridos() : 0;
        $esDobleContrato = $cantidadContratosRequeridos >= 2;

        $rutaConstanciaDoc = $vehiculo->documentos?->ruta_constancia;
        $rutaConstanciaCompra = $this->tieneRuta($rutaConstanciaDoc)
            ? $rutaConstanciaDoc
            : $validacion?->ruta_contrato_generado;
        $tieneConstanciaCompra = $this->tieneRuta($rutaConstanciaCompra);

        $rutaContratoDoc = $vehiculo->documentos?->ruta_contrato;
        $tieneContratoCargado = $this->tieneRuta($rutaContratoDoc)
            && ! $this->esRutaConstanciaDuplicada($rutaContratoDoc, $rutaConstanciaDoc, $validacion?->ruta_contrato_generado);

        $rutaContratoDoc2 = $vehiculo->documentos?->ruta_contrato_2;
        $tieneContrato2Cargado = $this->tieneRuta($rutaContratoDoc2);

        $contratosCompletos = ! $requiereDocContrato
            || ($esDobleContrato ? ($tieneContratoCargado && $tieneContrato2Cargado) : $tieneContratoCargado);

        $vehiculo->setAttribute('tiene_constancia_compra', $tieneConstanciaCompra);
        $vehiculo->setAttribute(
            'constancia_compra_url',
            $tieneConstanciaCompra
                ? route('vehiculos.documentos.descargar', [$vehiculo->id_vehiculo, 'constancia'])
                : null,
        );

        $vehiculo->setAttribute('tipo_contrato_nombre', $tipoContratoNombre);
        $vehiculo->setAttribute('requiere_documento_contrato', $requiereDocContrato);
        $vehiculo->setAttribute('cantidad_contratos_requeridos', $cantidadContratosRequeridos);
        $vehiculo->setAttribute('es_doble_contrato', $esDobleContrato);
        $vehiculo->setAttribute('tiene_contrato_cargado', $tieneContratoCargado);
        $vehiculo->setAttribute('tiene_contrato_2_cargado', $tieneContrato2Cargado);
        $vehiculo->setAttribute('contrato_cantidad_hojas', null);
        $vehiculo->setAttribute('contrato_2_cantidad_hojas', null);
        $vehiculo->setAttribute('contratos_completos', $contratosCompletos);
        $vehiculo->setAttribute('contrato_pendiente', $requiereDocContrato && ! $contratosCompletos);

        // Estado de Control de Firmas y Posesión del Contrato (fuente única: Validación Documental / documentos_vehiculos)
        $tipoNormalizado = mb_strtolower(trim((string) ($tipoContratoNombre ?? '')), 'UTF-8');
        $esSinContratoFisico = in_array($tipoNormalizado, ['firma directa', 'propio'], true)
            || ($tipoContrato !== null && ! $requiereDocContrato);
        $requiereContratoFisico = ! $esSinContratoFisico;

        $docVehiculo = $vehiculo->documentos;
        $generacionActas = (bool) ($validacion?->generacion_actas ?? $docVehiculo?->generacion_actas ?? false);
        $firmaNosotros = (bool) ($validacion?->firma_nosotros ?? $docVehiculo?->firma_nosotros ?? false);
        $firmaProveedor = (bool) ($validacion?->firma_proveedor ?? $docVehiculo?->firma_proveedor ?? false);
        $contratoEnPosesion = (bool) ($vehiculo->contrato_en_posesion || $validacion?->contrato_en_oficina || $docVehiculo?->contrato_en_oficina);
        $contratoPosesionAt = $vehiculo->contrato_posesion_at ?? $validacion?->contrato_posesion_at ?? $docVehiculo?->contrato_posesion_at;
        $contratoPosesionUsuario = $vehiculo->usuarioPosesionContrato?->name
            ?? $validacion?->usuarioPosesionContrato?->name
            ?? $docVehiculo?->usuarioPosesionContrato?->name;
        $observacionFirmas = trim((string) ($validacion?->observacion_firmas ?? $docVehiculo?->observacion_firmas ?? ''));
        $faltaContratoFisico = $requiereContratoFisico && ! $contratoEnPosesion;

        $faltantesFirmas = [];
        if ($requiereContratoFisico) {
            if (! $generacionActas) {
                $faltantesFirmas[] = 'Generación de actas';
            }
            if (! $firmaProveedor) {
                $faltantesFirmas[] = 'Enviado al proveedor / En posesión de notaría';
            }
            if (! $firmaNosotros) {
                $faltantesFirmas[] = 'Firma de nosotros';
            }
            if (! $contratoEnPosesion) {
                $faltantesFirmas[] = 'Contrato en posesión de nosotros';
            }
        }

        $vehiculo->setAttribute('contrato_en_posesion', $contratoEnPosesion);
        $vehiculo->setAttribute('falta_contrato_fisico', $faltaContratoFisico);
        $vehiculo->setAttribute('contrato_posesion_at', $contratoPosesionAt?->toIso8601String());
        $vehiculo->setAttribute('contrato_posesion_fecha', $contratoPosesionAt?->format('d/m/Y H:i'));
        $vehiculo->setAttribute('contrato_posesion_usuario', $contratoPosesionUsuario);

        $vehiculo->setAttribute('control_firmas_contrato', [
            'tipo_contrato_nombre' => $tipoContratoNombre,
            'requiere_contrato_fisico' => $requiereContratoFisico,
            'generacion_actas' => $generacionActas,
            'firma_nosotros' => $firmaNosotros,
            'firma_proveedor' => $firmaProveedor,
            'contrato_en_oficina' => $contratoEnPosesion,
            'contrato_en_posesion' => $contratoEnPosesion,
            'contrato_posesion_at' => $contratoPosesionAt?->toIso8601String(),
            'contrato_posesion_fecha' => $contratoPosesionAt?->format('d/m/Y H:i'),
            'contrato_posesion_usuario' => $contratoPosesionUsuario,
            'observacion_firmas' => $observacionFirmas,
            'completo' => ! $requiereContratoFisico || $faltantesFirmas === [],
            'faltantes' => $faltantesFirmas,
        ]);
        $vehiculo->setAttribute(
            'contrato_archivo_url',
            $puedeDescargarContrato && $tieneContratoCargado
                ? route('vehiculos.contrato.descargar', [$vehiculo->id_vehiculo, 'numero' => 1])
                : null,
        );
        $vehiculo->setAttribute(
            'contrato_2_archivo_url',
            $puedeDescargarContrato && $tieneContrato2Cargado
                ? route('vehiculos.contrato.descargar', [$vehiculo->id_vehiculo, 'numero' => 2])
                : null,
        );
    }

    private function adjuntarExpedienteDocumental(
        Vehiculo $vehiculo,
        ?ValidacionDocumento $validacion,
        bool $puedeVerFinancieros,
        bool $puedeDescargarContrato = true,
    ): void {
        $doc = $vehiculo->documentos;
        $esNuevo = strtolower(trim((string) ($vehiculo->metodo_ingreso ?? ''))) === 'nuevos';

        $rutas = [
            'matricula' => ['Matrícula', $doc?->ruta_matricula ?? $validacion?->ruta_documento],
            'cuv' => ['CUV', $doc?->ruta_cuv ?? $validacion?->ruta_cuv],
            'revision' => ['Revisión (RTV / Inspección)', $doc?->ruta_revision],
            'factura' => ['Factura', $doc?->ruta_factura],
            'cedula' => ['Cédula del Titular', $validacion?->ruta_cedula_cliente],
            'constancia' => ['Constancia de Compra', $doc?->ruta_constancia ?? $validacion?->ruta_contrato_generado],
            'acta_entrega' => ['Acta de Entrega', $doc?->ruta_acta_entrega],
            'impronta' => ['Impronta', $doc?->ruta_impronta],
        ];

        if ($puedeDescargarContrato) {
            $rutaContratoLegal = $this->esRutaConstanciaDuplicada(
                $doc?->ruta_contrato,
                $doc?->ruta_constancia,
                $validacion?->ruta_contrato_generado,
            ) ? null : $doc?->ruta_contrato;

            $rutas['contrato'] = ['Contrato', $rutaContratoLegal];
            $rutas['contrato_2'] = ['Contrato 2 (Doble Contrato)', $doc?->ruta_contrato_2];
        }

        if ($puedeVerFinancieros) {
            $rutas['comprobante_pago'] = [
                'Comprobante de Pago',
                $doc?->ruta_comprobante_pago ?? $validacion?->ruta_comprobante_pago,
            ];
        }

        $expediente = [];
        foreach ($rutas as $clave => [$nombre, $ruta]) {
            if ($this->tieneRuta($ruta)) {
                $expediente[] = [
                    'clave' => $clave,
                    'nombre' => $nombre,
                    'disponible' => true,
                    'ver_url' => route('vehiculos.documentos.descargar', [$vehiculo->id_vehiculo, $clave, 'inline' => 1]),
                    'descargar_url' => route('vehiculos.documentos.descargar', [$vehiculo->id_vehiculo, $clave]),
                ];
            }
        }

        $documentosNuevo = [];
        if ($esNuevo) {
            foreach (['matricula' => 'Matrícula', 'revision' => 'Revisión (RTV / Inspección)', 'factura' => 'Factura'] as $clave => $nombre) {
                $ruta = $rutas[$clave][1] ?? null;
                $disponible = $this->tieneRuta($ruta);

                $documentosNuevo[] = [
                    'clave' => $clave,
                    'nombre' => $nombre,
                    'disponible' => $disponible,
                    'ver_url' => $disponible
                        ? route('vehiculos.documentos.descargar', [$vehiculo->id_vehiculo, $clave, 'inline' => 1])
                        : null,
                    'descargar_url' => $disponible
                        ? route('vehiculos.documentos.descargar', [$vehiculo->id_vehiculo, $clave])
                        : null,
                ];
            }
        }

        $vehiculo->setAttribute('documentos_expediente', $expediente);
        $vehiculo->setAttribute('documentos_nuevo', $documentosNuevo);

        $generarMatriculaSaldada = (bool) ($doc?->generar_matricula_saldada ?? $validacion?->generar_matricula_saldada ?? false);
        $esPropio = mb_strtolower(trim((string) ($vehiculo->getAttribute('tipo_contrato_nombre') ?? '')), 'UTF-8') === 'propio';
        $tieneMatriculaActualizada = $this->tieneRuta($doc?->ruta_matricula_actualizada_pdf);

        $vehiculo->setAttribute('generar_matricula_saldada', $generarMatriculaSaldada);
        $vehiculo->setAttribute('habilita_matricula_actualizada', $generarMatriculaSaldada || $esPropio);
        $vehiculo->setAttribute('tiene_matricula_actualizada', $tieneMatriculaActualizada);
        $vehiculo->setAttribute(
            'matricula_actualizada_ver_url',
            $tieneMatriculaActualizada
                ? route('vehiculos.matricula-actualizada.descargar', [$vehiculo->id_vehiculo, 'inline' => 1])
                : null,
        );
        $vehiculo->setAttribute(
            'matricula_actualizada_descargar_url',
            $tieneMatriculaActualizada
                ? route('vehiculos.matricula-actualizada.descargar', $vehiculo->id_vehiculo)
                : null,
        );
    }

    private function tieneRuta(mixed $ruta): bool
    {
        return is_string($ruta) && trim($ruta) !== '';
    }

    private function esRutaConstanciaDuplicada(
        mixed $rutaContrato,
        mixed $rutaConstancia,
        mixed $rutaContratoGenerado,
    ): bool {
        if (! $this->tieneRuta($rutaContrato)) {
            return false;
        }

        $contratoTrim = trim((string) $rutaContrato);

        if ($this->tieneRuta($rutaConstancia) && trim((string) $rutaConstancia) === $contratoTrim) {
            return true;
        }

        return $this->tieneRuta($rutaContratoGenerado) && trim((string) $rutaContratoGenerado) === $contratoTrim;
    }

    private function contarHojasDocumento(string $ruta): ?int
    {
        $extension = strtolower(pathinfo($ruta, PATHINFO_EXTENSION));

        if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return 1;
        }

        if ($extension === 'pdf') {
            $contenido = Storage::disk(config('filesystems.default', 'r2'))->get($ruta);
            if (! is_string($contenido) || $contenido === '') {
                return null;
            }

            $conteoPage = preg_match_all('/\/Type\s*\/Page\b(?!s)/', $contenido);
            $maxCount = 0;
            if (preg_match_all('/\/Count\s+(\d+)/', $contenido, $matches) && ! empty($matches[1])) {
                $maxCount = max(array_map('intval', $matches[1]));
            }

            $hojas = max((int) $conteoPage, $maxCount);

            return $hojas > 0 ? $hojas : 1;
        }

        if ($extension === 'docx' && class_exists(ZipArchive::class)) {
            $contenido = Storage::disk(config('filesystems.default', 'r2'))->get($ruta);
            if (! is_string($contenido) || $contenido === '') {
                return null;
            }
            $tempFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'docx_pages_'.bin2hex(random_bytes(8)).'.docx';
            try {
                file_put_contents($tempFile, $contenido);
                $zip = new ZipArchive;
                if ($zip->open($tempFile) === true) {
                    $appXml = $zip->getFromName('docProps/app.xml');
                    $zip->close();
                    if (is_string($appXml) && preg_match('/<Pages>(\d+)<\/Pages>/', $appXml, $m)) {
                        return max(1, (int) $m[1]);
                    }
                }
            } finally {
                @unlink($tempFile);
            }
        }

        return null;
    }

    private function resolverUrlImagen(string $ruta): ?string
    {
        $disco = (string) config('filesystems.default', 'r2');
        $driver = (string) config("filesystems.disks.{$disco}.driver", 'local');

        try {
            if ($driver === 's3') {
                return Storage::disk($disco)->temporaryUrl($ruta, now()->addMinutes(30));
            }

            return Storage::disk($disco)->url($ruta);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  Collection<int, Vehiculo>  $vehiculos
     */
    private function sincronizarMultasDesdeAuditoria(Collection $vehiculos): void
    {
        $placas = $vehiculos->pluck('id_vehiculo')->all();

        $anulacionesActivasPorPlaca = ($placas !== [] && Schema::hasTable('solicitudes_anulacion_vehiculo'))
            ? SolicitudAnulacionVehiculo::query()
                ->with([
                    'solicitante:id,name',
                    'aprobadoContabilidadPor:id,name',
                ])
                ->whereIn('id_vehiculo', $placas)
                ->whereIn('estado', SolicitudAnulacionVehiculo::ESTADOS_ACTIVOS)
                ->orderByDesc('id')
                ->get()
                ->unique('id_vehiculo')
                ->keyBy('id_vehiculo')
            : collect();
        if ($placas === []) {
            return;
        }

        $placasConMultas = MultaVehiculo::query()
            ->whereIn('id_vehiculo', $placas)
            ->distinct()
            ->pluck('id_vehiculo')
            ->flip();

        $placasPendientesSync = array_values(array_filter(
            $placas,
            static fn (string $placa): bool => ! $placasConMultas->has($placa),
        ));

        if ($placasPendientesSync === []) {
            return;
        }

        $validacionesConResumen = ValidacionDocumento::query()
            ->select(['id', 'placa', 'resumen_auditoria'])
            ->whereIn('placa', $placasPendientesSync)
            ->whereNotNull('resumen_auditoria')
            ->orderByDesc('id')
            ->get()
            ->unique('placa')
            ->keyBy('placa');

        foreach ($placasPendientesSync as $placa) {
            /** @var ValidacionDocumento|null $validacion */
            $validacion = $validacionesConResumen->get($placa);
            $resumen = $validacion?->resumen_auditoria;
            if (! is_array($resumen)) {
                continue;
            }

            $registros = [];
            $vehiculo = (object) ['id_vehiculo' => $placa];

            $multas = is_array($resumen['multas'] ?? null) ? $resumen['multas'] : [];
            if (! empty($multas['tiene_multas'])) {
                $detalle = is_array($multas['listado'] ?? $multas['detalle'] ?? null)
                    ? ($multas['listado'] ?? $multas['detalle'])
                    : [];
                if ($detalle !== []) {
                    foreach ($detalle as $item) {
                        $registros[] = [
                            'id_vehiculo' => $vehiculo->id_vehiculo,
                            'fuente' => (string) ($item['entidad'] ?? 'Autority / ANT'),
                            'concepto' => mb_substr((string) ($item['descripcion'] ?? $item['detalle'] ?? $item['concepto'] ?? 'Multa de tránsito pendiente'), 0, 255),
                            'valor' => (float) ($item['valor'] ?? $item['total'] ?? 0),
                            'fecha_infraccion' => isset($item['fecha']) ? (string) $item['fecha'] : null,
                            'estado' => 'pendiente',
                        ];
                    }
                } else {
                    $registros[] = [
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'fuente' => 'Autority / ANT',
                        'concepto' => 'Multas de tránsito pendientes (requiere revisión manual si el valor es $0.00)',
                        'valor' => (float) ($multas['total'] ?? 0),
                        'fecha_infraccion' => null,
                        'estado' => 'pendiente',
                    ];
                }
            }

            foreach (['amt' => 'AMT (Quito)', 'cte' => 'CTE', 'atm' => 'ATM (Guayaquil)'] as $clave => $nombreFuente) {
                $fuenteData = is_array($resumen[$clave] ?? null) ? $resumen[$clave] : [];
                if (empty($fuenteData['tiene_multas'])) {
                    continue;
                }
                $listado = is_array($fuenteData['listado'] ?? null) ? $fuenteData['listado'] : [];
                if ($listado !== []) {
                    foreach ($listado as $item) {
                        $registros[] = [
                            'id_vehiculo' => $vehiculo->id_vehiculo,
                            'fuente' => $nombreFuente,
                            'concepto' => mb_substr((string) ($item['descripcion'] ?? $item['concepto'] ?? "Multa {$nombreFuente}"), 0, 255),
                            'valor' => (float) ($item['valor'] ?? $item['total'] ?? 0),
                            'fecha_infraccion' => isset($item['fecha']) ? (string) $item['fecha'] : null,
                            'estado' => 'pendiente',
                        ];
                    }
                } else {
                    $registros[] = [
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'fuente' => $nombreFuente,
                        'concepto' => "Multas pendientes en {$nombreFuente} (requiere revisión manual si el valor es \$0.00)",
                        'valor' => (float) ($fuenteData['total'] ?? 0),
                        'fecha_infraccion' => null,
                        'estado' => 'pendiente',
                    ];
                }
            }

            $sri = is_array($resumen['sri'] ?? null) ? $resumen['sri'] : [];
            if (! empty($sri['tiene_deuda']) && (float) ($sri['total'] ?? 0) > 0) {
                $rubros = is_array($sri['rubros'] ?? null) ? $sri['rubros'] : [];
                if ($rubros !== []) {
                    foreach ($rubros as $rubro) {
                        $valorRubro = (float) ($rubro['valor'] ?? 0);
                        if ($valorRubro <= 0) {
                            continue;
                        }
                        $registros[] = [
                            'id_vehiculo' => $vehiculo->id_vehiculo,
                            'fuente' => 'SRI',
                            'concepto' => mb_substr((string) ($rubro['descripcion'] ?? 'Valor pendiente SRI'), 0, 255),
                            'valor' => $valorRubro,
                            'fecha_infraccion' => isset($rubro['anio']) ? (string) $rubro['anio'] : null,
                            'estado' => 'pendiente',
                        ];
                    }
                } else {
                    $registros[] = [
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'fuente' => 'SRI',
                        'concepto' => 'Valores pendientes de matriculación SRI',
                        'valor' => (float) $sri['total'],
                        'fecha_infraccion' => null,
                        'estado' => 'pendiente',
                    ];
                }
            }

            foreach ($registros as $registro) {
                MultaVehiculo::create($registro);
            }
        }
    }
}

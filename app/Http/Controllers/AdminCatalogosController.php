<?php

namespace App\Http\Controllers;

use App\Models\NotariaTarifa;
use App\Models\Patio;
use App\Models\Proveedor;
use App\Models\ProveedorAlistamiento;
use App\Models\ProveedorAlistamientoTarifa;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AdminCatalogosController extends Controller
{
    /**
     * Definición centralizada de todos los catálogos maestros del ERP.
     *
     * @var array<string, array{
     *     tabla: string,
     *     pk: string,
     *     titulo: string,
     *     grupo: string,
     *     descripcion: string,
     *     rubro?: string,
     *     campos_extra?: list<string>
     * }>
     */
    private const CATALOGOS = [
        'fuente_venta' => [
            'tabla' => 'fuente_venta',
            'pk' => 'id_fuente_venta',
            'titulo' => 'Fuentes de Venta',
            'grupo' => 'Comercial y Financiero',
            'descripcion' => 'Canales de captación comercial disponibles al gestionar una venta.',
            'campos_extra' => ['descripcion'],
        ],
        'tipo_contrato' => [
            'tabla' => 'tipo_contrato',
            'pk' => 'id_tipo_contrato',
            'titulo' => 'Tipos de Contrato',
            'grupo' => 'Comercial y Financiero',
            'descripcion' => 'Modalidades contractuales de adquisición y cantidad de documentos exigidos.',
            'campos_extra' => ['requiere_documento', 'cantidad_documentos'],
        ],
        'notarias' => [
            'tabla' => 'notarias',
            'pk' => 'id',
            'titulo' => 'Notarías',
            'grupo' => 'Comercial y Financiero',
            'descripcion' => 'Catálogo de notarías disponibles para asignar a proveedores y emitir órdenes de pago.',
            'campos_extra' => ['numero_notaria', 'ciudad', 'ruc', 'direccion', 'telefono', 'correo'],
        ],
        'tipo_cliente' => [
            'tabla' => 'tipo_cliente',
            'pk' => 'id_tipo_cliente',
            'titulo' => 'Tipos de Cliente',
            'grupo' => 'Comercial y Financiero',
            'descripcion' => 'Clasificación de clientes (Comprador, Vendedor, Ambos, etc.).',
            'campos_extra' => ['descripcion'],
        ],
        'tasas_interes' => [
            'tabla' => 'tasas_interes',
            'pk' => 'id_tasa_interes',
            'titulo' => 'Tasas de Interés',
            'grupo' => 'Comercial y Financiero',
            'descripcion' => 'Planes financieros de crédito con tasa mensual, mora y plazos.',
            'campos_extra' => [
                'descripcion',
                'tasa_mensual',
                'tasa_mensual_desde_mes_13',
                'tasa_mora',
                'plazo_minimo_meses',
                'plazo_maximo_meses',
            ],
        ],
        'patio' => [
            'tabla' => 'patios',
            'pk' => 'id_patio',
            'titulo' => 'Patios y Bodegas',
            'grupo' => 'Vehículos y Operación',
            'descripcion' => 'Ubicaciones físicas (patios, bodegas y áreas de alistamiento) del concesionario.',
            'campos_extra' => ['tipo'],
        ],
        'marca_vehiculo' => [
            'tabla' => 'marca_vehiculos',
            'pk' => 'id_marca',
            'titulo' => 'Marcas de Vehículos',
            'grupo' => 'Vehículos y Operación',
            'descripcion' => 'Catálogo de marcas disponibles al registrar vehículos.',
        ],
        'clase_vehiculo' => [
            'tabla' => 'clase_vehiculos',
            'pk' => 'id_clase',
            'titulo' => 'Clases de Vehículos',
            'grupo' => 'Vehículos y Operación',
            'descripcion' => 'Automóvil, camioneta, SUV, jeep, etc.',
        ],
        'color_vehiculo' => [
            'tabla' => 'color_vehiculos',
            'pk' => 'id_color',
            'titulo' => 'Colores',
            'grupo' => 'Vehículos y Operación',
            'descripcion' => 'Catálogo de colores exteriores de vehículos.',
        ],
        'tipo_combustible' => [
            'tabla' => 'tipo_combustibles',
            'pk' => 'id_tipo_combustible',
            'titulo' => 'Tipos de Combustible',
            'grupo' => 'Vehículos y Operación',
            'descripcion' => 'Gasolina, diésel, híbrido, eléctrico, GLP, etc.',
        ],
        'transmision' => [
            'tabla' => 'transmisiones',
            'pk' => 'id_transmision',
            'titulo' => 'Transmisiones',
            'grupo' => 'Vehículos y Operación',
            'descripcion' => 'Manual, automática, CVT, tiptronic, etc.',
        ],
        'pais' => [
            'tabla' => 'paises',
            'pk' => 'id_pais',
            'titulo' => 'Países de Origen',
            'grupo' => 'Vehículos y Operación',
            'descripcion' => 'Países de fabricación o procedencia de vehículos.',
        ],
        'estado_vehiculo' => [
            'tabla' => 'estado_vehiculos',
            'pk' => 'id_estado',
            'titulo' => 'Estados del Vehículo',
            'grupo' => 'Vehículos y Operación',
            'descripcion' => 'Estados operativos en el flujo de inventario y ventas.',
        ],
        'proveedores_tapiceria' => [
            'tabla' => 'proveedores_alistamiento',
            'pk' => 'id',
            'rubro' => 'tapiceria',
            'titulo' => 'Proveedores de Tapicería',
            'grupo' => 'Alistamiento y Talleres',
            'descripcion' => 'Talleres de tapicería automotriz con cobro por pieza (tapicería / esponja) o por orden y tarifas por tipo de vehículo (Etapa 1).',
            'campos_extra' => ['ruc_ci', 'telefono', 'direccion', 'modalidad_cobro', 'tarifa_base', 'tarifa_esponja_base'],
        ],
        'proveedores_volantes' => [
            'tabla' => 'proveedores_alistamiento',
            'pk' => 'id',
            'rubro' => 'volantes',
            'titulo' => 'Proveedores de Volantes',
            'grupo' => 'Alistamiento y Talleres',
            'descripcion' => 'Especialistas en tapizado y reparación de volantes con tarifario por tipo de vehículo (Etapa 1).',
            'campos_extra' => ['ruc_ci', 'telefono', 'direccion', 'modalidad_cobro', 'tarifa_base'],
        ],
        'proveedores_placas' => [
            'tabla' => 'proveedores_alistamiento',
            'pk' => 'id',
            'rubro' => 'placas',
            'titulo' => 'Proveedores de Placas',
            'grupo' => 'Alistamiento y Talleres',
            'descripcion' => 'Proveedores para duplicado, reposición o restauración de placas vehiculares (Etapa 1).',
            'campos_extra' => ['ruc_ci', 'telefono', 'direccion', 'modalidad_cobro', 'tarifa_base'],
        ],
        'proveedores_plasticos' => [
            'tabla' => 'proveedores_alistamiento',
            'pk' => 'id',
            'rubro' => 'plasticos',
            'titulo' => 'Proveedores de Plásticos',
            'grupo' => 'Alistamiento y Talleres',
            'descripcion' => 'Talleres de reparación o reposición de plásticos interiores/exteriores por pieza u orden (Etapa 1).',
            'campos_extra' => ['ruc_ci', 'telefono', 'direccion', 'modalidad_cobro', 'tarifa_base'],
        ],
        'proveedores_lavanderia' => [
            'tabla' => 'proveedores_lavanderia',
            'pk' => 'id',
            'titulo' => 'Proveedores de Lavandería',
            'grupo' => 'Alistamiento y Talleres',
            'descripcion' => 'Locales de lavado, pulido y detallado para la Etapa 2 de Alistamiento.',
            'campos_extra' => ['ruc_ci', 'telefono', 'direccion', 'tarifa_referencial'],
        ],
        'proveedores_pintura' => [
            'tabla' => 'proveedores_pintura',
            'pk' => 'id',
            'titulo' => 'Proveedores de Pintura',
            'grupo' => 'Alistamiento y Talleres',
            'descripcion' => 'Talleres de enderezada y pintura con tarifa opcional por pieza para Etapa 2.',
            'campos_extra' => ['ruc_ci', 'telefono', 'direccion', 'tarifa_por_pieza'],
        ],
        'proveedores_pulido' => [
            'tabla' => 'proveedores_pulido',
            'pk' => 'id',
            'titulo' => 'Proveedores de Pulido',
            'grupo' => 'Alistamiento y Talleres',
            'descripcion' => 'Talleres de pulido, corrección de barniz y detallado exterior para la Etapa 3 de Alistamiento.',
            'campos_extra' => ['ruc_ci', 'telefono', 'direccion', 'tarifa_referencial'],
        ],
        'proveedores_limpieza_interiores' => [
            'tabla' => 'proveedores_limpieza_interiores',
            'pk' => 'id',
            'titulo' => 'Proveedores de Limpieza de Interiores',
            'grupo' => 'Alistamiento y Talleres',
            'descripcion' => 'Locales de limpieza profunda de interiores, techo, asientos y ductos para la Etapa 3 de Alistamiento.',
            'campos_extra' => ['ruc_ci', 'telefono', 'direccion', 'tarifa_referencial'],
        ],
    ];

    /**
     * Mapeo de clave de catálogo a `proveedor_tipo` en `proveedor_alistamiento_tarifas`.
     *
     * @var array<string, string>
     */
    private const RUBRO_TARIFA_MAP = [
        'proveedores_tapiceria' => 'tapiceria',
        'proveedores_volantes' => 'volantes',
        'proveedores_placas' => 'placas',
        'proveedores_plasticos' => 'plasticos',
        'proveedores_lavanderia' => 'lavanderia',
        'proveedores_pintura' => 'pintura',
        'proveedores_pulido' => 'pulido',
        'proveedores_limpieza_interiores' => 'limpieza_interiores',
    ];

    public function index(Request $request): Response
    {
        $catalogos = [];

        $tarifasAgrupadas = Schema::hasTable('proveedor_alistamiento_tarifas')
            ? ProveedorAlistamientoTarifa::query()
                ->with('claseVehiculo:id_clase,nombre')
                ->orderBy('id')
                ->get()
                ->groupBy(static fn (ProveedorAlistamientoTarifa $t): string => "{$t->proveedor_tipo}:{$t->proveedor_id}")
            : collect();

        $tarifasNotariaAgrupadas = Schema::hasTable('notaria_tarifas')
            ? NotariaTarifa::query()
                ->orderBy('concepto')
                ->get()
                ->groupBy('notaria_id')
            : collect();

        $tiposContrato = Schema::hasTable('tipo_contrato')
            ? DB::table('tipo_contrato')
                ->orderBy('nombre')
                ->get(['id_tipo_contrato', 'nombre'])
                ->map(static fn (object $tc): array => [
                    'id_tipo_contrato' => (int) $tc->id_tipo_contrato,
                    'nombre' => (string) $tc->nombre,
                ])
                ->values()
            : collect();

        $clasesVehiculo = Schema::hasTable('clase_vehiculos')
            ? DB::table('clase_vehiculos')
                ->orderBy('nombre')
                ->get(['id_clase', 'nombre'])
                ->map(static fn (object $c): array => [
                    'id_clase' => (int) $c->id_clase,
                    'nombre' => (string) $c->nombre,
                ])
                ->values()
            : collect();

        foreach (self::CATALOGOS as $clave => $meta) {
            if (! Schema::hasTable($meta['tabla'])) {
                continue;
            }

            $tieneActivo = Schema::hasColumn($meta['tabla'], 'activo');
            $rubroTarifa = self::RUBRO_TARIFA_MAP[$clave] ?? null;

            $query = DB::table($meta['tabla'])->orderBy($meta['pk']);
            if (isset($meta['rubro'])) {
                $query->where('rubro', $meta['rubro']);
            }

            $registros = $query
                ->get()
                ->map(function (object $fila) use ($clave, $meta, $tieneActivo, $rubroTarifa, $tarifasAgrupadas, $tarifasNotariaAgrupadas): array {
                    $idRegistro = (int) $fila->{$meta['pk']};
                    $item = [
                        'id' => $idRegistro,
                        'nombre' => (string) $fila->nombre,
                        'activo' => $tieneActivo ? (bool) $fila->activo : true,
                    ];

                    foreach ($meta['campos_extra'] ?? [] as $campo) {
                        if (property_exists($fila, $campo)) {
                            $item[$campo] = $fila->{$campo};
                        }
                    }

                    if ($meta['tabla'] === 'tasas_interes') {
                        $item['tasa_nominal_anual'] = $fila->tasa_nominal_anual ?? $fila->tasa_anual ?? 0;
                        $item['tasa_efectiva_anual'] = $fila->tasa_efectiva_anual ?? 0;
                    }

                    if ($rubroTarifa !== null) {
                        $item['tarifas'] = ($tarifasAgrupadas->get("{$rubroTarifa}:{$idRegistro}") ?? collect())
                            ->map(static fn (ProveedorAlistamientoTarifa $t): array => [
                                'id' => $t->id,
                                'id_clase' => $t->id_clase !== null ? (int) $t->id_clase : null,
                                'clase_nombre' => $t->claseVehiculo?->nombre,
                                'modalidad_cobro' => $t->modalidad_cobro,
                                'precio_unitario' => round((float) $t->precio_unitario, 2),
                                'precio_esponja' => $t->precio_esponja !== null ? round((float) $t->precio_esponja, 2) : null,
                                'descripcion_item' => $t->descripcion_item ?? '',
                            ])
                            ->values()
                            ->all();
                    }

                    if ($clave === 'notarias') {
                        $listaTarifasNotaria = ($tarifasNotariaAgrupadas->get($idRegistro) ?? collect())
                            ->map(static fn (NotariaTarifa $t): array => [
                                'id' => $t->id,
                                'concepto' => $t->concepto,
                                'monto' => round((float) $t->monto, 2),
                                'activo' => (bool) $t->activo,
                            ])
                            ->values();
                        $item['tarifas'] = $listaTarifasNotaria->all();
                        $item['tarifas_activas_count'] = $listaTarifasNotaria->where('activo', true)->count();
                        $item['proveedor_id'] = property_exists($fila, 'proveedor_id') && $fila->proveedor_id !== null
                            ? (int) $fila->proveedor_id
                            : null;
                    }

                    return $item;
                })
                ->values();

            $catalogos[$clave] = [
                'clave' => $clave,
                'titulo' => $meta['titulo'],
                'grupo' => $meta['grupo'],
                'descripcion' => $meta['descripcion'],
                'campos_extra' => $meta['campos_extra'] ?? [],
                'soporta_activo' => $tieneActivo,
                'soporta_tarifas_clase' => $rubroTarifa !== null,
                'es_rubro_alistamiento_unificado' => isset($meta['rubro']),
                'items' => $registros,
            ];
        }

        $catalogoSolicitado = trim((string) $request->query('catalogo', ''));
        if ($catalogoSolicitado !== '' && isset($catalogos[$catalogoSolicitado])) {
            $catalogos = [$catalogoSolicitado => $catalogos[$catalogoSolicitado]] + $catalogos;
        }

        return Inertia::render('Admin/Catalogos/Index', [
            'catalogos' => $catalogos,
            'clasesVehiculo' => $clasesVehiculo,
            'tiposContrato' => $tiposContrato,
            'success' => session('success'),
        ]);
    }

    public function store(Request $request, string $catalogo): RedirectResponse
    {
        $meta = $this->resolverCatalogo($catalogo);
        [$datos, $tarifas] = $this->validarYConstruirDatos($request, $catalogo, $meta);
        $rubroTarifa = self::RUBRO_TARIFA_MAP[$catalogo] ?? null;

        DB::transaction(function () use ($request, $catalogo, $meta, $datos, $tarifas, $rubroTarifa): void {
            $ahora = now();
            if (Schema::hasColumn($meta['tabla'], 'created_at')) {
                $datos['created_at'] = $ahora;
            }
            if (Schema::hasColumn($meta['tabla'], 'updated_at')) {
                $datos['updated_at'] = $ahora;
            }

            $nuevoId = (int) DB::table($meta['tabla'])->insertGetId($datos);

            if ($rubroTarifa !== null && $tarifas !== null) {
                $this->sincronizarTarifasProveedor($rubroTarifa, $nuevoId, $tarifas);
            } elseif ($catalogo === 'notarias') {
                if ($tarifas !== null) {
                    $this->sincronizarTarifasNotaria($nuevoId, $tarifas);
                }
                $this->sincronizarProveedorDesdeNotaria($nuevoId, $datos, $request);
            }
        });

        return back()->with('success', "Registro creado correctamente en {$meta['titulo']}.");
    }

    public function update(Request $request, string $catalogo, int $id): RedirectResponse
    {
        $meta = $this->resolverCatalogo($catalogo);
        $queryExiste = DB::table($meta['tabla'])->where($meta['pk'], $id);
        if (isset($meta['rubro'])) {
            $queryExiste->where('rubro', $meta['rubro']);
        }
        abort_unless($queryExiste->exists(), 404);

        [$datos, $tarifas] = $this->validarYConstruirDatos($request, $catalogo, $meta, $id);
        $rubroTarifa = self::RUBRO_TARIFA_MAP[$catalogo] ?? null;

        DB::transaction(function () use ($request, $catalogo, $meta, $id, $datos, $tarifas, $rubroTarifa): void {
            if (Schema::hasColumn($meta['tabla'], 'updated_at')) {
                $datos['updated_at'] = now();
            }

            DB::table($meta['tabla'])
                ->where($meta['pk'], $id)
                ->when(isset($meta['rubro']), static fn ($q) => $q->where('rubro', $meta['rubro']))
                ->update($datos);

            if ($rubroTarifa !== null && $tarifas !== null) {
                $this->sincronizarTarifasProveedor($rubroTarifa, $id, $tarifas);
            } elseif ($catalogo === 'notarias') {
                if ($tarifas !== null) {
                    $this->sincronizarTarifasNotaria($id, $tarifas);
                }
                $this->sincronizarProveedorDesdeNotaria($id, $datos, $request);
            }
        });

        return back()->with('success', "Registro actualizado correctamente en {$meta['titulo']}.");
    }

    public function toggleActivo(string $catalogo, int $id): RedirectResponse
    {
        $meta = $this->resolverCatalogo($catalogo);
        abort_unless(Schema::hasColumn($meta['tabla'], 'activo'), 400, 'Este catálogo no soporta activación/desactivación.');

        $fila = DB::table($meta['tabla'])
            ->where($meta['pk'], $id)
            ->when(isset($meta['rubro']), static fn ($q) => $q->where('rubro', $meta['rubro']))
            ->first();
        abort_unless($fila !== null, 404);

        $nuevoEstado = ! (bool) $fila->activo;
        $update = ['activo' => $nuevoEstado];
        if (Schema::hasColumn($meta['tabla'], 'updated_at')) {
            $update['updated_at'] = now();
        }

        DB::table($meta['tabla'])
            ->where($meta['pk'], $id)
            ->when(isset($meta['rubro']), static fn ($q) => $q->where('rubro', $meta['rubro']))
            ->update($update);

        $etiqueta = $nuevoEstado ? 'activado' : 'desactivado';

        return back()->with('success', "Registro «{$fila->nombre}» {$etiqueta} en {$meta['titulo']}.");
    }

    /**
     * @return array{tabla: string, pk: string, titulo: string, grupo: string, descripcion: string, rubro?: string, campos_extra?: list<string>}
     */
    private function resolverCatalogo(string $catalogo): array
    {
        abort_unless(isset(self::CATALOGOS[$catalogo]), 404);
        $meta = self::CATALOGOS[$catalogo];
        abort_unless(Schema::hasTable($meta['tabla']), 404);

        return $meta;
    }

    /**
     * @param  array{tabla: string, pk: string, titulo: string, grupo: string, descripcion: string, rubro?: string, campos_extra?: list<string>}  $meta
     * @return array{0: array<string, mixed>, 1: ?list<array<string, mixed>>}
     */
    private function validarYConstruirDatos(Request $request, string $catalogo, array $meta, ?int $ignorarId = null): array
    {
        $request->merge([
            'nombre' => trim((string) $request->input('nombre', '')),
        ]);

        $reglaUnica = Rule::unique($meta['tabla'], 'nombre');
        if (isset($meta['rubro'])) {
            $reglaUnica->where(static fn ($q) => $q->where('rubro', $meta['rubro']));
        }
        if ($ignorarId !== null) {
            $reglaUnica->ignore($ignorarId, $meta['pk']);
        }

        $reglas = [
            'nombre' => ['required', 'string', 'max:120', $reglaUnica],
        ];

        if (Schema::hasColumn($meta['tabla'], 'activo')) {
            $reglas['activo'] = ['nullable', 'boolean'];
        }

        if (in_array('descripcion', $meta['campos_extra'] ?? [], true)) {
            $reglas['descripcion'] = ['nullable', 'string', 'max:255'];
        }

        if ($catalogo === 'patio' && Schema::hasColumn($meta['tabla'], 'tipo')) {
            $reglas['tipo'] = ['nullable', 'string', Rule::in(Patio::TIPOS)];
        }

        if ($catalogo === 'tipo_contrato') {
            $reglas['requiere_documento'] = ['required', 'boolean'];
            $reglas['cantidad_documentos'] = ['nullable', 'integer', 'min:0', 'max:5'];
        }

        if ($catalogo === 'notarias') {
            $reglas['numero_notaria'] = ['nullable', 'string', 'max:50'];
            $reglas['ciudad'] = ['nullable', 'string', 'max:100'];
            $reglas['ruc'] = ['nullable', 'string', 'max:20'];
            $reglas['direccion'] = ['nullable', 'string', 'max:255'];
            $reglas['telefono'] = ['nullable', 'string', 'max:40'];
            $reglas['correo'] = ['nullable', 'email', 'max:120'];
            $reglas['retencion_ir_id'] = ['nullable', 'integer', 'exists:configuracion_retenciones,id'];
            $reglas['retencion_iva_id'] = ['nullable', 'integer', 'exists:configuracion_retenciones,id'];
            $reglas['tarifas_notaria'] = ['nullable', 'array', 'max:50'];
            $reglas['tarifas_notaria.*.concepto'] = ['required', 'string', 'max:150'];
            $reglas['tarifas_notaria.*.monto'] = ['required', 'numeric', 'min:0', 'max:99999999.99'];
            $reglas['tarifas_notaria.*.activo'] = ['nullable', 'boolean'];
        }

        if ($catalogo === 'tasas_interes') {
            $reglas['tasa_mensual'] = ['required', 'numeric', 'min:0', 'max:100'];
            $reglas['tasa_mensual_desde_mes_13'] = ['nullable', 'numeric', 'min:0', 'max:100'];
            $reglas['tasa_mora'] = ['required', 'numeric', 'min:0', 'max:100'];
            $reglas['plazo_minimo_meses'] = ['required', 'integer', 'min:1', 'max:120'];
            $reglas['plazo_maximo_meses'] = ['required', 'integer', 'gte:plazo_minimo_meses', 'max:120'];
        }

        $esProveedorAlistamiento = isset(self::RUBRO_TARIFA_MAP[$catalogo]);
        $esRubroUnificado = isset($meta['rubro']);

        if ($esProveedorAlistamiento) {
            $reglas['ruc_ci'] = ['nullable', 'string', 'max:30'];
            $reglas['telefono'] = ['nullable', 'string', 'max:40'];
            $reglas['direccion'] = ['nullable', 'string', 'max:255'];

            if ($esRubroUnificado) {
                $reglas['modalidad_cobro'] = ['required', 'string', Rule::in([
                    ProveedorAlistamiento::MODALIDAD_POR_ORDEN,
                    ProveedorAlistamiento::MODALIDAD_POR_PIEZA,
                ])];
                $reglas['tarifa_base'] = ['nullable', 'numeric', 'min:0', 'max:99999.99'];
                if ($catalogo === 'proveedores_tapiceria') {
                    $reglas['tarifa_esponja_base'] = ['nullable', 'numeric', 'min:0', 'max:99999.99'];
                }
            } elseif ($catalogo === 'proveedores_pintura') {
                $reglas['tarifa_por_pieza'] = ['nullable', 'numeric', 'min:0', 'max:99999.99'];
            } else {
                $reglas['tarifa_referencial'] = ['nullable', 'numeric', 'min:0', 'max:99999.99'];
            }

            $reglas['tarifas'] = ['nullable', 'array', 'max:50'];
            $reglas['tarifas.*.id_clase'] = ['nullable', 'integer', 'exists:clase_vehiculos,id_clase'];
            $reglas['tarifas.*.modalidad_cobro'] = ['required_with:tarifas', 'string', Rule::in([
                ProveedorAlistamiento::MODALIDAD_POR_ORDEN,
                ProveedorAlistamiento::MODALIDAD_POR_PIEZA,
            ])];
            $reglas['tarifas.*.precio_unitario'] = ['required_with:tarifas', 'numeric', 'min:0.01', 'max:99999.99'];
            $reglas['tarifas.*.precio_esponja'] = ['nullable', 'numeric', 'min:0.01', 'max:99999.99'];
            $reglas['tarifas.*.descripcion_item'] = ['nullable', 'string', 'max:180'];
        }

        $validated = $request->validate($reglas);

        $datos = [
            'nombre' => $validated['nombre'],
        ];

        if ($esRubroUnificado) {
            $datos['rubro'] = $meta['rubro'];
        }

        if (Schema::hasColumn($meta['tabla'], 'activo')) {
            $datos['activo'] = array_key_exists('activo', $validated) ? (bool) $validated['activo'] : true;
        }

        if ($catalogo === 'patio' && Schema::hasColumn($meta['tabla'], 'tipo')) {
            $datos['tipo'] = (string) ($validated['tipo'] ?? Patio::TIPO_PATIO);
        }

        if (in_array('descripcion', $meta['campos_extra'] ?? [], true) && Schema::hasColumn($meta['tabla'], 'descripcion')) {
            $desc = trim((string) ($validated['descripcion'] ?? ''));
            $datos['descripcion'] = $desc === '' ? null : $desc;
        }

        if ($catalogo === 'patio' && Schema::hasColumn($meta['tabla'], 'tipo')) {
            $reglas['tipo'] = ['nullable', 'string', Rule::in(Patio::TIPOS)];
        }

        if ($catalogo === 'tipo_contrato') {
            $requiere = (bool) $validated['requiere_documento'];
            $datos['requiere_documento'] = $requiere;
            if (Schema::hasColumn($meta['tabla'], 'cantidad_documentos')) {
                $cantidad = $requiere ? max(1, (int) ($validated['cantidad_documentos'] ?? 1)) : 0;
                $datos['cantidad_documentos'] = $cantidad;
            }
        }

        if ($catalogo === 'notarias') {
            foreach (['numero_notaria', 'ciudad', 'ruc', 'direccion', 'telefono', 'correo'] as $campoNotaria) {
                $valor = trim((string) ($validated[$campoNotaria] ?? ''));
                $datos[$campoNotaria] = $valor === '' ? null : $valor;
            }
        }

        if ($catalogo === 'tasas_interes') {
            $tasaMensual = round((float) $validated['tasa_mensual'], 4);
            $tna = round($tasaMensual * 12, 2);
            $tea = round((pow(1 + ($tasaMensual / 100), 12) - 1) * 100, 2);

            $datos['tasa_mensual'] = $tasaMensual;
            $datos['tasa_anual'] = $tna;
            if (Schema::hasColumn($meta['tabla'], 'tasa_nominal_anual')) {
                $datos['tasa_nominal_anual'] = $tna;
            }
            if (Schema::hasColumn($meta['tabla'], 'tasa_efectiva_anual')) {
                $datos['tasa_efectiva_anual'] = $tea;
            }
            if (Schema::hasColumn($meta['tabla'], 'tasa_mensual_desde_mes_13')) {
                $datos['tasa_mensual_desde_mes_13'] = isset($validated['tasa_mensual_desde_mes_13']) && $validated['tasa_mensual_desde_mes_13'] !== ''
                    ? round((float) $validated['tasa_mensual_desde_mes_13'], 4)
                    : null;
            }
            $datos['tasa_mora'] = round((float) $validated['tasa_mora'], 2);
            $datos['plazo_minimo_meses'] = (int) $validated['plazo_minimo_meses'];
            $datos['plazo_maximo_meses'] = (int) $validated['plazo_maximo_meses'];
        }

        $tarifasNormalizadas = null;
        if ($esProveedorAlistamiento) {
            $ruc = trim((string) ($validated['ruc_ci'] ?? ''));
            $tel = trim((string) ($validated['telefono'] ?? ''));
            $dir = trim((string) ($validated['direccion'] ?? ''));
            $datos['ruc_ci'] = $ruc === '' ? null : $ruc;
            $datos['telefono'] = $tel === '' ? null : $tel;
            $datos['direccion'] = $dir === '' ? null : $dir;

            if ($esRubroUnificado) {
                $datos['modalidad_cobro'] = (string) $validated['modalidad_cobro'];
                $datos['tarifa_base'] = isset($validated['tarifa_base']) && $validated['tarifa_base'] !== ''
                    ? round((float) $validated['tarifa_base'], 2)
                    : null;
                if ($catalogo === 'proveedores_tapiceria' && Schema::hasColumn($meta['tabla'], 'tarifa_esponja_base')) {
                    $datos['tarifa_esponja_base'] = isset($validated['tarifa_esponja_base']) && $validated['tarifa_esponja_base'] !== ''
                        ? round((float) $validated['tarifa_esponja_base'], 2)
                        : null;
                }
            } elseif ($catalogo === 'proveedores_pintura') {
                $datos['tarifa_por_pieza'] = isset($validated['tarifa_por_pieza']) && $validated['tarifa_por_pieza'] !== ''
                    ? round((float) $validated['tarifa_por_pieza'], 2)
                    : null;
            } else {
                $datos['tarifa_referencial'] = isset($validated['tarifa_referencial']) && $validated['tarifa_referencial'] !== ''
                    ? round((float) $validated['tarifa_referencial'], 2)
                    : null;
            }

            if ($request->has('tarifas')) {
                $tarifasNormalizadas = [];
                foreach ((array) ($validated['tarifas'] ?? []) as $filaTarifa) {
                    $descItem = trim((string) ($filaTarifa['descripcion_item'] ?? ''));
                    $tarifasNormalizadas[] = [
                        'id_clase' => isset($filaTarifa['id_clase']) && $filaTarifa['id_clase'] !== ''
                            ? (int) $filaTarifa['id_clase']
                            : null,
                        'modalidad_cobro' => (string) $filaTarifa['modalidad_cobro'],
                        'precio_unitario' => round((float) $filaTarifa['precio_unitario'], 2),
                        'precio_esponja' => isset($filaTarifa['precio_esponja']) && $filaTarifa['precio_esponja'] !== ''
                            ? round((float) $filaTarifa['precio_esponja'], 2)
                            : null,
                        'descripcion_item' => $descItem === '' ? null : $descItem,
                    ];
                }
            }
        }

        if ($catalogo === 'notarias' && $request->has('tarifas_notaria')) {
            $tarifasNormalizadas = [];
            foreach ($validated['tarifas_notaria'] ?? [] as $fila) {
                $concepto = trim((string) ($fila['concepto'] ?? ''));
                if ($concepto === '') {
                    continue;
                }
                $tarifasNormalizadas[] = [
                    'concepto' => $concepto,
                    'monto' => round((float) ($fila['monto'] ?? 0), 2),
                    'activo' => array_key_exists('activo', $fila) ? (bool) $fila['activo'] : true,
                ];
            }
        }

        return [$datos, $tarifasNormalizadas];
    }

    /**
     * Sincroniza de forma atómica las tarifas por tipo de contrato de una notaría.
     *
     * @param  list<array{concepto: string, monto: float, activo: bool}>  $tarifas
     */
    private function sincronizarTarifasNotaria(int $notariaId, array $tarifas): void
    {
        if (! Schema::hasTable('notaria_tarifas')) {
            return;
        }

        $vigentes = [];
        foreach ($tarifas as $fila) {
            $concepto = trim((string) ($fila['concepto'] ?? ''));
            if ($concepto === '') {
                continue;
            }
            $clave = mb_strtolower($concepto, 'UTF-8');
            $vigentes[$clave] = [
                'concepto' => $concepto,
                'monto' => round((float) ($fila['monto'] ?? 0), 2),
                'activo' => (bool) ($fila['activo'] ?? true),
            ];
        }

        $existentes = NotariaTarifa::query()
            ->where('notaria_id', $notariaId)
            ->get()
            ->keyBy(static fn (NotariaTarifa $t): string => mb_strtolower(trim($t->concepto), 'UTF-8'));

        $idsConservar = [];
        foreach ($vigentes as $clave => $datos) {
            $actual = $existentes->get($clave);
            if ($actual !== null) {
                $actual->update($datos);
                $idsConservar[] = $actual->id;
            } else {
                $nueva = NotariaTarifa::query()->create([
                    'notaria_id' => $notariaId,
                    ...$datos,
                ]);
                $idsConservar[] = $nueva->id;
            }
        }

        NotariaTarifa::query()
            ->where('notaria_id', $notariaId)
            ->when($idsConservar !== [], static fn ($q) => $q->whereNotIn('id', $idsConservar))
            ->delete();
    }

    /**
     * Crea o sincroniza el registro independiente en `proveedores` (`tipo = 'Notaria'`)
     * vinculado a la notaría para permitir retenciones propias (`retencion_ir_id`, `retencion_iva_id`)
     * y gestión de anticipos a favor (`proveedor_anticipos_favor`).
     *
     * @param  array<string, mixed>  $datosNotaria
     */
    private function sincronizarProveedorDesdeNotaria(int $notariaId, array $datosNotaria, Request $request): void
    {
        if (! Schema::hasTable('proveedores')) {
            return;
        }

        $tieneColumnaProveedorId = Schema::hasColumn('notarias', 'proveedor_id');
        $proveedorExistenteId = $tieneColumnaProveedorId
            ? DB::table('notarias')->where('id', $notariaId)->value('proveedor_id')
            : null;

        $rucLimpio = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string) ($datosNotaria['ruc'] ?? '')) ?? '');
        $nombreNotaria = trim((string) ($datosNotaria['nombre'] ?? ''));

        $proveedor = null;
        if ($proveedorExistenteId !== null) {
            $proveedor = Proveedor::query()->find((int) $proveedorExistenteId);
        }

        if ($proveedor === null && $rucLimpio !== '') {
            $proveedor = Proveedor::query()
                ->where('tipo', 'Notaria')
                ->where('ruc_cedula', $rucLimpio)
                ->first();
        }

        if ($proveedor === null && $nombreNotaria !== '') {
            $proveedor = Proveedor::query()
                ->where('tipo', 'Notaria')
                ->where('nombre', $nombreNotaria)
                ->first();
        }

        $rucFinal = strlen($rucLimpio) >= 6
            ? substr($rucLimpio, 0, 20)
            : 'NOTARIA'.str_pad((string) $notariaId, 5, '0', STR_PAD_LEFT);

        $rucOcupadoPorOtro = Proveedor::query()
            ->where('ruc_cedula', $rucFinal)
            ->when($proveedor !== null, static fn ($q) => $q->where('id_proveedor', '!=', $proveedor->id_proveedor))
            ->exists();

        if ($rucOcupadoPorOtro) {
            $sufijo = 'N'.$notariaId;
            $rucFinal = substr($rucFinal, 0, max(1, 20 - strlen($sufijo))).$sufijo;
        }

        $telefono = isset($datosNotaria['telefono']) && trim((string) $datosNotaria['telefono']) !== ''
            ? substr(trim((string) $datosNotaria['telefono']), 0, 30)
            : null;
        $correo = isset($datosNotaria['correo']) && trim((string) $datosNotaria['correo']) !== ''
            ? substr(trim((string) $datosNotaria['correo']), 0, 120)
            : null;
        $direccion = isset($datosNotaria['direccion']) && trim((string) $datosNotaria['direccion']) !== ''
            ? substr(trim((string) $datosNotaria['direccion']), 0, 255)
            : ($proveedor?->direccion ?: 'Sin dirección registrada');
        $ciudad = isset($datosNotaria['ciudad']) && trim((string) $datosNotaria['ciudad']) !== ''
            ? substr(trim((string) $datosNotaria['ciudad']), 0, 100)
            : null;

        $atributos = [
            'tipo' => 'Notaria',
            'es_tipo_banco' => false,
            'notaria_id' => null,
            'ruc_cedula' => $rucFinal,
            'nombre' => substr($nombreNotaria !== '' ? $nombreNotaria : "Notaría #{$notariaId}", 0, 150),
            'telefono' => $telefono,
            'email' => $correo,
            'direccion' => $direccion,
            'ciudad' => $ciudad,
        ];

        if (Schema::hasColumn('proveedores', 'cedula')) {
            $atributos['cedula'] = $rucFinal;
        }
        if (Schema::hasColumn('proveedores', 'correo')) {
            $atributos['correo'] = $correo;
        }
        if ($request->has('retencion_ir_id') && Schema::hasColumn('proveedores', 'retencion_ir_id')) {
            $atributos['retencion_ir_id'] = $request->filled('retencion_ir_id')
                ? (int) $request->input('retencion_ir_id')
                : null;
        }
        if ($request->has('retencion_iva_id') && Schema::hasColumn('proveedores', 'retencion_iva_id')) {
            $atributos['retencion_iva_id'] = $request->filled('retencion_iva_id')
                ? (int) $request->input('retencion_iva_id')
                : null;
        }

        if ($proveedor !== null) {
            $proveedor->update($atributos);
        } else {
            $proveedor = Proveedor::query()->create($atributos);
        }

        if ($tieneColumnaProveedorId && $proveedor !== null) {
            DB::table('notarias')
                ->where('id', $notariaId)
                ->update(['proveedor_id' => $proveedor->id_proveedor]);
        }
    }

    /**
     * Reemplaza de forma atómica el tarifario por clase de vehículo de un proveedor de Alistamiento.
     *
     * @param  list<array{id_clase: ?int, modalidad_cobro: string, precio_unitario: float, descripcion_item: ?string}>  $tarifas
     */
    private function sincronizarTarifasProveedor(string $rubro, int $proveedorId, array $tarifas): void
    {
        if (! Schema::hasTable('proveedor_alistamiento_tarifas')) {
            return;
        }

        ProveedorAlistamientoTarifa::query()
            ->where('proveedor_tipo', $rubro)
            ->where('proveedor_id', $proveedorId)
            ->delete();

        foreach ($tarifas as $fila) {
            $payloadTarifa = [
                'proveedor_tipo' => $rubro,
                'proveedor_id' => $proveedorId,
                'id_clase' => $fila['id_clase'],
                'modalidad_cobro' => $fila['modalidad_cobro'],
                'precio_unitario' => $fila['precio_unitario'],
                'descripcion_item' => $fila['descripcion_item'],
            ];
            if (Schema::hasColumn('proveedor_alistamiento_tarifas', 'precio_esponja')) {
                $payloadTarifa['precio_esponja'] = $fila['precio_esponja'] ?? null;
            }
            ProveedorAlistamientoTarifa::query()->create($payloadTarifa);
        }
    }
}

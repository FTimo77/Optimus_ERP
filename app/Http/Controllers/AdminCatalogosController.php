<?php

namespace App\Http\Controllers;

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
            'titulo' => 'Patios / Sucursales',
            'grupo' => 'Vehículos y Operación',
            'descripcion' => 'Ubicaciones físicas y patios de exhibición del concesionario.',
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
    ];

    public function index(): Response
    {
        $catalogos = [];

        foreach (self::CATALOGOS as $clave => $meta) {
            if (! Schema::hasTable($meta['tabla'])) {
                continue;
            }

            $tieneActivo = Schema::hasColumn($meta['tabla'], 'activo');
            $registros = DB::table($meta['tabla'])
                ->orderBy($meta['pk'])
                ->get()
                ->map(function (object $fila) use ($meta, $tieneActivo): array {
                    $item = [
                        'id' => (int) $fila->{$meta['pk']},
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
                'items' => $registros,
            ];
        }

        return Inertia::render('Admin/Catalogos/Index', [
            'catalogos' => $catalogos,
            'success' => session('success'),
        ]);
    }

    public function store(Request $request, string $catalogo): RedirectResponse
    {
        $meta = $this->resolverCatalogo($catalogo);
        $datos = $this->validarYConstruirDatos($request, $catalogo, $meta);

        $ahora = now();
        if (Schema::hasColumn($meta['tabla'], 'created_at')) {
            $datos['created_at'] = $ahora;
        }
        if (Schema::hasColumn($meta['tabla'], 'updated_at')) {
            $datos['updated_at'] = $ahora;
        }

        DB::table($meta['tabla'])->insert($datos);

        return back()->with('success', "Registro creado correctamente en {$meta['titulo']}.");
    }

    public function update(Request $request, string $catalogo, int $id): RedirectResponse
    {
        $meta = $this->resolverCatalogo($catalogo);
        $existe = DB::table($meta['tabla'])->where($meta['pk'], $id)->exists();
        abort_unless($existe, 404);

        $datos = $this->validarYConstruirDatos($request, $catalogo, $meta, $id);
        if (Schema::hasColumn($meta['tabla'], 'updated_at')) {
            $datos['updated_at'] = now();
        }

        DB::table($meta['tabla'])
            ->where($meta['pk'], $id)
            ->update($datos);

        return back()->with('success', "Registro actualizado correctamente en {$meta['titulo']}.");
    }

    public function toggleActivo(string $catalogo, int $id): RedirectResponse
    {
        $meta = $this->resolverCatalogo($catalogo);
        abort_unless(Schema::hasColumn($meta['tabla'], 'activo'), 400, 'Este catálogo no soporta activación/desactivación.');

        $fila = DB::table($meta['tabla'])->where($meta['pk'], $id)->first();
        abort_unless($fila !== null, 404);

        $nuevoEstado = ! (bool) $fila->activo;
        $update = ['activo' => $nuevoEstado];
        if (Schema::hasColumn($meta['tabla'], 'updated_at')) {
            $update['updated_at'] = now();
        }

        DB::table($meta['tabla'])
            ->where($meta['pk'], $id)
            ->update($update);

        $etiqueta = $nuevoEstado ? 'activado' : 'desactivado';

        return back()->with('success', "Registro «{$fila->nombre}» {$etiqueta} en {$meta['titulo']}.");
    }

    /**
     * @return array{tabla: string, pk: string, titulo: string, grupo: string, descripcion: string, campos_extra?: list<string>}
     */
    private function resolverCatalogo(string $catalogo): array
    {
        abort_unless(isset(self::CATALOGOS[$catalogo]), 404);
        $meta = self::CATALOGOS[$catalogo];
        abort_unless(Schema::hasTable($meta['tabla']), 404);

        return $meta;
    }

    /**
     * @param  array{tabla: string, pk: string, titulo: string, grupo: string, descripcion: string, campos_extra?: list<string>}  $meta
     * @return array<string, mixed>
     */
    private function validarYConstruirDatos(Request $request, string $catalogo, array $meta, ?int $ignorarId = null): array
    {
        $request->merge([
            'nombre' => trim((string) $request->input('nombre', '')),
        ]);

        $reglaUnica = Rule::unique($meta['tabla'], 'nombre');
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

        if ($catalogo === 'tipo_contrato') {
            $reglas['requiere_documento'] = ['required', 'boolean'];
            $reglas['cantidad_documentos'] = ['nullable', 'integer', 'min:0', 'max:5'];
        }

        if ($catalogo === 'tasas_interes') {
            $reglas['tasa_mensual'] = ['required', 'numeric', 'min:0', 'max:100'];
            $reglas['tasa_mensual_desde_mes_13'] = ['nullable', 'numeric', 'min:0', 'max:100'];
            $reglas['tasa_mora'] = ['required', 'numeric', 'min:0', 'max:100'];
            $reglas['plazo_minimo_meses'] = ['required', 'integer', 'min:1', 'max:120'];
            $reglas['plazo_maximo_meses'] = ['required', 'integer', 'gte:plazo_minimo_meses', 'max:120'];
        }

        $validated = $request->validate($reglas);

        $datos = [
            'nombre' => $validated['nombre'],
        ];

        if (Schema::hasColumn($meta['tabla'], 'activo')) {
            $datos['activo'] = array_key_exists('activo', $validated) ? (bool) $validated['activo'] : true;
        }

        if (in_array('descripcion', $meta['campos_extra'] ?? [], true) && Schema::hasColumn($meta['tabla'], 'descripcion')) {
            $desc = trim((string) ($validated['descripcion'] ?? ''));
            $datos['descripcion'] = $desc === '' ? null : $desc;
        }

        if ($catalogo === 'tipo_contrato') {
            $requiere = (bool) $validated['requiere_documento'];
            $datos['requiere_documento'] = $requiere;
            if (Schema::hasColumn($meta['tabla'], 'cantidad_documentos')) {
                $cantidad = $requiere ? max(1, (int) ($validated['cantidad_documentos'] ?? 1)) : 0;
                $datos['cantidad_documentos'] = $cantidad;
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

        return $datos;
    }
}

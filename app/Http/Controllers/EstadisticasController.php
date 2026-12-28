<?php

namespace App\Http\Controllers;

use App\Models\FuenteVenta;
use App\Models\User;
use App\Models\Venta;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class EstadisticasController extends Controller
{
    /**
     * Estados de venta considerados cerrados/completados.
     *
     * @var list<string>
     */
    private const ESTADOS_CERRADOS = [
        'aprobada',
        'pagada',
        'completada',
        'vendido',
        'cerrada',
    ];

    public function index(Request $request): Response
    {
        $usuario = $request->user();

        abort_unless(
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
            ),
            403,
            'No tienes permiso para acceder al módulo de Estadísticas.',
        );

        $esSoloVendedor = $usuario->hasRole('Vendedor')
            && ! $usuario->hasAnyRole([
                'Administrador',
                'Administracion',
                'Administración',
                'Administrativo',
                'Contabilidad',
                'Jefe de Patio',
            ])
            && ! $usuario->can('ver reportes financieros');

        $puedeVerFinanzas = ! $esSoloVendedor && (
            $usuario->hasAnyRole([
                'Administrador',
                'Administracion',
                'Administración',
                'Administrativo',
                'Contabilidad',
            ])
            || $usuario->can('ver reportes financieros')
        );

        $validated = $request->validate([
            'fecha_inicio' => ['nullable', 'date_format:Y-m-d'],
            'fecha_fin' => ['nullable', 'date_format:Y-m-d'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'id_fuente_venta' => ['nullable', 'string', 'max:30'],
            'estado' => ['nullable', 'in:cerradas,todas,en_proceso'],
        ]);

        $fechaInicio = $validated['fecha_inicio'] ?? null;
        $fechaFin = $validated['fecha_fin'] ?? null;
        $userId = $esSoloVendedor
            ? $usuario->id
            : (isset($validated['user_id']) ? (int) $validated['user_id'] : null);
        $idFuenteFiltro = $validated['id_fuente_venta'] ?? null;
        $estadoFiltro = $validated['estado'] ?? 'cerradas';

        $query = Venta::query()
            ->with([
                'user:id,name,email',
                'fuenteVenta:id_fuente_venta,nombre',
                'cliente:id_cliente,nombre,apellido',
                'vehiculo' => function ($q): void {
                    $q->with('marca:id_marca,nombre')
                        ->withSum(
                            ['multas as total_multas_pagadas' => fn ($m) => $m->where('estado', 'pagada')],
                            'valor',
                        );
                },
            ])
            ->where('estado', '!=', 'cancelada');

        if ($estadoFiltro === 'cerradas') {
            $query->whereIn('estado', self::ESTADOS_CERRADOS);
        } elseif ($estadoFiltro === 'en_proceso') {
            $query->whereNotIn('estado', self::ESTADOS_CERRADOS);
        }

        if ($fechaInicio !== null) {
            $query->whereRaw('COALESCE(fecha_venta, DATE(created_at)) >= ?', [$fechaInicio]);
        }

        if ($fechaFin !== null) {
            $query->whereRaw('COALESCE(fecha_venta, DATE(created_at)) <= ?', [$fechaFin]);
        }

        if ($userId !== null) {
            $query->where('id_user', $userId);
        }

        if ($idFuenteFiltro === 'sin_especificar') {
            $query->whereNull('id_fuente_venta');
        } elseif (is_string($idFuenteFiltro) && ctype_digit($idFuenteFiltro)) {
            $query->where('id_fuente_venta', (int) $idFuenteFiltro);
        }

        $ventas = $query
            ->orderByDesc('fecha_venta')
            ->orderByDesc('id_venta')
            ->get();

        $totalVendidos = $ventas->count();
        $facturacionTotal = 0.0;
        $inversionTotal = 0.0;
        $gananciaNetaTotal = 0.0;

        $agrupadoVendedores = [];
        $agrupadoFuentes = [];
        $agrupadoMeses = [];
        $operaciones = [];

        $mesesEs = [
            1 => 'Ene', 2 => 'Feb', 3 => 'Mar', 4 => 'Abr',
            5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Ago',
            9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dic',
        ];

        foreach ($ventas as $venta) {
            $vehiculo = $venta->vehiculo;
            $ingresoVenta = $this->resolverIngresoVenta($venta);
            $costoAdquisicion = round((float) ($vehiculo?->costo_adquisicion ?? 0), 2);
            $gastosRegistrados = round((float) ($vehiculo?->gastos_acumulados ?? 0), 2);
            $multasPagadas = round((float) ($vehiculo?->total_multas_pagadas ?? 0), 2);
            $gastosAcumulados = $gastosRegistrados > 0 ? $gastosRegistrados : $multasPagadas;
            $costoTotal = round($costoAdquisicion + $gastosAcumulados, 2);
            $gananciaNeta = round($ingresoVenta - $costoTotal, 2);
            $margenPorcentaje = $ingresoVenta > 0
                ? round(($gananciaNeta / $ingresoVenta) * 100, 2)
                : 0.0;

            $facturacionTotal += $ingresoVenta;
            $inversionTotal += $costoTotal;
            $gananciaNetaTotal += $gananciaNeta;

            $fechaObj = $venta->fecha_venta
                ? Carbon::parse($venta->fecha_venta)
                : ($venta->created_at ? Carbon::parse($venta->created_at) : now());
            $fechaStr = $fechaObj->format('Y-m-d');
            $claveMes = $fechaObj->format('Y-m');
            $etiquetaMes = ($mesesEs[(int) $fechaObj->format('n')] ?? $fechaObj->format('M')).' '.$fechaObj->format('Y');

            // 1. Por Vendedor
            $vendedorId = $venta->id_user ?? 0;
            $vendedorNombre = $venta->user?->name ?? 'Sin asignar';
            if (! isset($agrupadoVendedores[$vendedorId])) {
                $agrupadoVendedores[$vendedorId] = [
                    'user_id' => $venta->id_user,
                    'nombre' => $vendedorNombre,
                    'unidades' => 0,
                    'facturacion' => 0.0,
                    'costo_total' => 0.0,
                    'ganancia_neta' => 0.0,
                ];
            }
            $agrupadoVendedores[$vendedorId]['unidades']++;
            $agrupadoVendedores[$vendedorId]['facturacion'] += $ingresoVenta;
            $agrupadoVendedores[$vendedorId]['costo_total'] += $costoTotal;
            $agrupadoVendedores[$vendedorId]['ganancia_neta'] += $gananciaNeta;

            // 2. Por Fuente de Venta
            $fuenteClave = $venta->id_fuente_venta !== null ? (string) $venta->id_fuente_venta : 'sin_especificar';
            $fuenteNombre = $venta->fuenteVenta?->nombre ?? 'Sin especificar';
            if (! isset($agrupadoFuentes[$fuenteClave])) {
                $agrupadoFuentes[$fuenteClave] = [
                    'id_fuente_venta' => $venta->id_fuente_venta,
                    'nombre' => $fuenteNombre,
                    'unidades' => 0,
                    'facturacion' => 0.0,
                    'costo_total' => 0.0,
                    'ganancia_neta' => 0.0,
                ];
            }
            $agrupadoFuentes[$fuenteClave]['unidades']++;
            $agrupadoFuentes[$fuenteClave]['facturacion'] += $ingresoVenta;
            $agrupadoFuentes[$fuenteClave]['costo_total'] += $costoTotal;
            $agrupadoFuentes[$fuenteClave]['ganancia_neta'] += $gananciaNeta;

            // 3. Evolución Mensual
            if (! isset($agrupadoMeses[$claveMes])) {
                $agrupadoMeses[$claveMes] = [
                    'mes' => $claveMes,
                    'etiqueta' => $etiquetaMes,
                    'unidades' => 0,
                    'facturacion' => 0.0,
                    'costo_total' => 0.0,
                    'ganancia_neta' => 0.0,
                ];
            }
            $agrupadoMeses[$claveMes]['unidades']++;
            $agrupadoMeses[$claveMes]['facturacion'] += $ingresoVenta;
            $agrupadoMeses[$claveMes]['costo_total'] += $costoTotal;
            $agrupadoMeses[$claveMes]['ganancia_neta'] += $gananciaNeta;

            // 4. Operación detallada
            $marcaModelo = trim(implode(' ', array_filter([
                $vehiculo?->marca?->nombre,
                $vehiculo?->modelo,
                $vehiculo?->anio,
            ])));

            $operaciones[] = [
                'id_venta' => $venta->id_venta,
                'fecha' => $fechaStr,
                'placa' => $venta->id_vehiculo,
                'vehiculo' => $marcaModelo !== '' ? $marcaModelo : 'Vehículo sin detalle',
                'vendedor' => $vendedorNombre,
                'cliente' => $venta->cliente?->nombre_completo ?? 'Sin cliente',
                'fuente_venta' => $fuenteNombre,
                'estado' => $venta->estado,
                'ingreso_venta' => round($ingresoVenta, 2),
                'costo_adquisicion' => $puedeVerFinanzas ? $costoAdquisicion : null,
                'gastos_acumulados' => $puedeVerFinanzas ? $gastosAcumulados : null,
                'costo_total' => $puedeVerFinanzas ? $costoTotal : null,
                'ganancia_neta' => $puedeVerFinanzas ? $gananciaNeta : null,
                'margen_porcentaje' => $puedeVerFinanzas ? $margenPorcentaje : null,
            ];
        }

        // Ordenar y formatear vendedores
        $porVendedor = collect($agrupadoVendedores)
            ->sortByDesc(fn (array $item) => [$item['unidades'], $item['facturacion']])
            ->values()
            ->map(function (array $item) use ($puedeVerFinanzas): array {
                $fact = round($item['facturacion'], 2);
                $costo = round($item['costo_total'], 2);
                $gan = round($item['ganancia_neta'], 2);

                return [
                    'user_id' => $item['user_id'],
                    'nombre' => $item['nombre'],
                    'unidades' => $item['unidades'],
                    'facturacion' => $fact,
                    'costo_total' => $puedeVerFinanzas ? $costo : null,
                    'ganancia_neta' => $puedeVerFinanzas ? $gan : null,
                    'margen_promedio' => $puedeVerFinanzas
                        ? ($fact > 0 ? round(($gan / $fact) * 100, 2) : 0.0)
                        : null,
                ];
            })
            ->all();

        // Ordenar y formatear fuentes de venta
        $porFuente = collect($agrupadoFuentes)
            ->sortByDesc(fn (array $item) => [$item['unidades'], $item['facturacion']])
            ->values()
            ->map(function (array $item) use ($totalVendidos, $puedeVerFinanzas): array {
                return [
                    'id_fuente_venta' => $item['id_fuente_venta'],
                    'nombre' => $item['nombre'],
                    'unidades' => $item['unidades'],
                    'porcentaje' => $totalVendidos > 0
                        ? round(($item['unidades'] / $totalVendidos) * 100, 1)
                        : 0.0,
                    'facturacion' => round($item['facturacion'], 2),
                    'costo_total' => $puedeVerFinanzas ? round($item['costo_total'], 2) : null,
                    'ganancia_neta' => $puedeVerFinanzas ? round($item['ganancia_neta'], 2) : null,
                ];
            })
            ->all();

        // Ordenar cronológicamente evolución mensual
        ksort($agrupadoMeses);
        $evolucionMensual = collect($agrupadoMeses)
            ->values()
            ->map(function (array $item) use ($puedeVerFinanzas): array {
                return [
                    'mes' => $item['mes'],
                    'etiqueta' => $item['etiqueta'],
                    'unidades' => $item['unidades'],
                    'facturacion' => round($item['facturacion'], 2),
                    'costo_total' => $puedeVerFinanzas ? round($item['costo_total'], 2) : null,
                    'ganancia_neta' => $puedeVerFinanzas ? round($item['ganancia_neta'], 2) : null,
                ];
            })
            ->all();

        $facturacionTotal = round($facturacionTotal, 2);
        $inversionTotal = round($inversionTotal, 2);
        $gananciaNetaTotal = round($gananciaNetaTotal, 2);
        $margenPromedio = $facturacionTotal > 0
            ? round(($gananciaNetaTotal / $facturacionTotal) * 100, 2)
            : 0.0;

        $vendedoresCatalogo = $esSoloVendedor
            ? [['id' => $usuario->id, 'name' => $usuario->name]]
            : User::query()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])
                ->all();

        $fuentesCatalogo = FuenteVenta::query()
            ->orderBy('nombre')
            ->get(['id_fuente_venta', 'nombre', 'activo'])
            ->map(fn (FuenteVenta $f) => [
                'id_fuente_venta' => $f->id_fuente_venta,
                'nombre' => $f->nombre,
                'activo' => (bool) $f->activo,
            ])
            ->all();

        return Inertia::render('Estadisticas/Index', [
            'puedeVerFinanzas' => $puedeVerFinanzas,
            'filtros' => [
                'fecha_inicio' => $fechaInicio ?? '',
                'fecha_fin' => $fechaFin ?? '',
                'user_id' => $userId !== null ? (string) $userId : '',
                'id_fuente_venta' => $idFuenteFiltro ?? '',
                'estado' => $estadoFiltro,
            ],
            'catalogos' => [
                'vendedores' => $vendedoresCatalogo,
                'fuentes' => $fuentesCatalogo,
            ],
            'kpis' => [
                'total_vendidos' => $totalVendidos,
                'facturacion_total' => $facturacionTotal,
                'ticket_promedio' => $totalVendidos > 0 ? round($facturacionTotal / $totalVendidos, 2) : 0.0,
                'inversion_total' => $puedeVerFinanzas ? $inversionTotal : null,
                'ganancia_neta_total' => $puedeVerFinanzas ? $gananciaNetaTotal : null,
                'margen_promedio' => $puedeVerFinanzas ? $margenPromedio : null,
            ],
            'porVendedor' => $porVendedor,
            'porFuente' => $porFuente,
            'evolucionMensual' => $evolucionMensual,
            'operaciones' => $operaciones,
        ]);
    }

    private function resolverIngresoVenta(Venta $venta): float
    {
        $precioVenta = (float) ($venta->precio_venta ?? 0);
        if ($precioVenta > 0) {
            return round($precioVenta, 2);
        }

        $precioAcordado = (float) ($venta->precio_acordado ?? 0);
        if ($precioAcordado > 0) {
            return round($precioAcordado, 2);
        }

        $precioBase = (float) ($venta->precio_base ?? 0);
        if ($precioBase > 0) {
            return round($precioBase, 2);
        }

        return round((float) ($venta->vehiculo?->precio_venta ?? 0), 2);
    }
}

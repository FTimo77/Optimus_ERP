<?php

namespace App\Http\Controllers;

use App\Models\Clase_Vehiculo;
use App\Models\Cliente;
use App\Models\Color_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Pais;
use App\Models\Proveedor;
use App\Models\Servicio;
use App\Models\Tipo_combustible;
use App\Models\TipoVehiculo;
use App\Models\Transmision;
use App\Models\User;
use App\Services\VehiculoIngreso\AuditoriaBridgeClient;
use App\Services\VehiculoIngreso\AuditoriaVehicularService;
use App\Services\VehiculoIngreso\AxisCloudService;
use App\Services\VehiculoIngreso\VehiculoIngresoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class VehiculoIngresoController extends Controller
{
    public function __construct(
        private readonly VehiculoIngresoService $vehiculoIngresoService,
        private readonly AxisCloudService $axisCloudService,
        private readonly AuditoriaVehicularService $auditoriaVehicularService,
    ) {}

    public function create(): Response
    {
        return Inertia::render('Vehiculos/Ingreso', [
            'marcas' => Marca_vehiculo::query()->orderBy('nombre')->get(),
            'clases' => Clase_Vehiculo::query()->orderBy('nombre')->get(),
            'paises' => Pais::query()->orderBy('nombre')->get(),
            'colores' => Color_vehiculo::query()->orderBy('nombre')->get(),
            'tiposVehiculo' => TipoVehiculo::query()->orderBy('nombre')->get(['id_tipo_vehiculo', 'nombre']),
            'servicios' => Servicio::query()->orderBy('nombre')->get(['id_servicio', 'nombre']),
            'combustibles' => Tipo_combustible::all(),
            'transmisiones' => Transmision::all(),
            'proveedores' => Proveedor::query()
                ->orderBy('nombre')
                ->get(['id_proveedor', 'nombre', 'ruc_cedula', 'cedula', 'tipo', 'ciudad']),
            'success' => session('success'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->vehiculoIngresoService->registrarIngreso($request);
    }

    public function buscarClientePorCedula(Request $request): JsonResponse
    {
        $cedula = preg_replace('/[^0-9A-Za-z]/', '', (string) $request->query('cedula', '')) ?? '';

        if (strlen($cedula) < 6) {
            return response()->json([
                'found' => false,
                'message' => 'Ingresa al menos 6 dígitos de la cédula o RUC.',
            ]);
        }

        $cliente = Cliente::query()
            ->with('tipoCliente')
            ->where('cedula', $cedula)
            ->first();

        if ($cliente === null) {
            return response()->json([
                'found' => false,
                'message' => 'Cédula no registrada en clientes. Se creará automáticamente como Vendedor.',
            ]);
        }

        return response()->json([
            'found' => true,
            'cliente' => [
                'id_cliente' => $cliente->id_cliente,
                'cedula' => $cliente->cedula,
                'nombre_completo' => $cliente->nombre_completo,
                'telefono' => $cliente->telefono ?? '',
                'direccion' => $cliente->direccion ?? '',
                'correo' => $cliente->correo ?? '',
                'tipo_cliente' => $cliente->tipoCliente?->nombre ?? 'Comprador',
            ],
        ]);
    }

    public function consultarAxisCloud(Request $request): JsonResponse
    {
        set_time_limit(90);

        return $this->axisCloudService->consultarPorPlaca(
            (string) $request->input('placa', ''),
            fn (string $placa, string $archivoTemp): int => $this->ejecutarConsultaAxis($placa, $archivoTemp),
        );
    }

    public function crearCatalogoRapido(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tipo' => ['required', 'string', 'in:marca,tipo_vehiculo,tipo_servicio,clase,color,pais'],
            'nombre' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        $nombreLimpio = preg_replace('/\s+/', ' ', trim($validated['nombre'])) ?? trim($validated['nombre']);
        $esMayuscula = in_array($validated['tipo'], ['tipo_vehiculo', 'tipo_servicio'], true);
        $nombreNormalizado = $esMayuscula
            ? mb_strtoupper($nombreLimpio, 'UTF-8')
            : mb_convert_case(mb_strtolower($nombreLimpio, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');

        $mapa = [
            'marca' => [Marca_vehiculo::class, 'id_marca'],
            'tipo_vehiculo' => [TipoVehiculo::class, 'id_tipo_vehiculo'],
            'tipo_servicio' => [Servicio::class, 'id_servicio'],
            'clase' => [Clase_Vehiculo::class, 'id_clase'],
            'color' => [Color_vehiculo::class, 'id_color'],
            'pais' => [Pais::class, 'id_pais'],
        ];

        /** @var class-string<Marca_vehiculo|TipoVehiculo|Servicio|Clase_Vehiculo|Color_vehiculo|Pais> $modelo */
        [$modelo, $pk] = $mapa[$validated['tipo']];

        $existente = $modelo::query()
            ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombreLimpio, 'UTF-8')])
            ->first();

        $creado = false;
        if ($existente !== null) {
            $registro = $existente;
        } else {
            $registro = $modelo::firstOrCreate(['nombre' => $nombreNormalizado]);
            $creado = true;
        }

        $lista = $modelo::query()
            ->orderBy('nombre')
            ->get([$pk, 'nombre']);

        return response()->json([
            'success' => true,
            'creado' => $creado,
            'item' => [
                'id' => $registro->getKey(),
                $pk => $registro->getKey(),
                'nombre' => $registro->nombre,
            ],
            'lista' => $lista,
        ], $creado ? 201 : 200);
    }

    public function escanearYCompararMatricula(Request $request): JsonResponse
    {
        set_time_limit(180);

        $request->validate([
            'documento' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);

        return $this->auditoriaVehicularService->escanearYComparar(
            $request,
            $request->file('documento'),
            fn (string $placa, string $archivoTemp, string $cedula): int => $this->ejecutarAuditoriaCompleta(
                $placa,
                $archivoTemp,
                $cedula,
            ),
        );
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

        // Usa auditoria_completa.cjs si existe, con fallback a consultar_axis.cjs
        $scriptPath = file_exists(base_path('auditoria_completa.cjs'))
            ? base_path('auditoria_completa.cjs')
            : base_path('consultar_axis.cjs');

        $salidaConsola = [];
        $cedulaArg = escapeshellarg($cedula);
        $codigoSalida = 0;

        exec("{$nodeBin} \"{$scriptPath}\" {$placa} \"{$archivoTemp}\" {$cedulaArg} 2>&1", $salidaConsola, $codigoSalida);

        return $codigoSalida;
    }

    protected function ejecutarConsultaAxis(string $placa, string $archivoTemp): int
    {
        $bridge = app(AuditoriaBridgeClient::class);
        if ($bridge->estaConfigurado()) {
            return $bridge->ejecutarConsultaAxis($placa, $archivoTemp);
        }

        $nodeBin = file_exists('C:\laragon\bin\nodejs\node-v22\node.exe')
            ? '"C:\laragon\bin\nodejs\node-v22\node.exe"'
            : 'node';
        $scriptPath = base_path('consultar_axis.cjs');
        $salidaAxis = [];
        $codigoSalidaAxis = 0;

        exec("{$nodeBin} \"{$scriptPath}\" {$placa} \"{$archivoTemp}\" 2>&1", $salidaAxis, $codigoSalidaAxis);

        return $codigoSalidaAxis;
    }
}

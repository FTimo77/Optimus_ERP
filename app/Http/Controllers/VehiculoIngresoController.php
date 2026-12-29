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
                ->get(['id_proveedor', 'nombre', 'ruc_cedula', 'cedula', 'tipo', 'ciudad', 'lugares_retiro']),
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

        $placaNormalizada = preg_replace(
            '/[\s\-]+/',
            '',
            strtoupper(trim((string) $request->input('placa', ''))),
        ) ?? '';

        $request->merge(['placa' => $placaNormalizada]);

        $validated = $request->validate([
            'placa' => ['required', 'string', 'regex:/^[A-Z0-9]{5,10}$/'],
        ], [
            'placa.required' => 'Ingrese un número de placa.',
            'placa.regex' => 'Ingrese un número de placa válido (5 a 10 caracteres alfanuméricos).',
        ]);

        return $this->axisCloudService->consultarPorPlaca(
            (string) $validated['placa'],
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

        $paqueteCapturado = null;
        $cedulaAuditada = '';

        $response = $this->auditoriaVehicularService->escanearYComparar(
            $request,
            $request->file('documento'),
            function (string $placa, string $archivoTemp, string $cedula) use (&$paqueteCapturado, &$cedulaAuditada): int {
                $cedulaAuditada = $cedula;
                $codigoSalida = $this->ejecutarAuditoriaCompleta($placa, $archivoTemp, $cedula);

                if (file_exists($archivoTemp)) {
                    $contenido = @file_get_contents($archivoTemp);
                    $decodificado = is_string($contenido) ? json_decode($contenido, true) : null;
                    if (is_array($decodificado)) {
                        $paqueteCapturado = $decodificado;
                    }
                }

                return $codigoSalida;
            },
        );

        $data = $response->getData(true);
        if (is_array($data)) {
            $sriDeudasCrudo = is_array($paqueteCapturado['sri_deudas'] ?? null)
                ? $paqueteCapturado['sri_deudas']
                : [];
            $listado = is_array($sriDeudasCrudo['listado'] ?? null)
                ? $sriDeudasCrudo['listado']
                : [];
            $deudaFirme = round((float) ($sriDeudasCrudo['deuda_firme'] ?? 0), 2);
            $suspendidas = round((float) ($sriDeudasCrudo['suspendidas'] ?? 0), 2);

            $resumenSriDeudas = [
                'ok' => array_key_exists('ok', $sriDeudasCrudo) ? (bool) $sriDeudasCrudo['ok'] : false,
                'consultado' => (bool) ($sriDeudasCrudo['consultado'] ?? false),
                'identificacion' => (string) ($sriDeudasCrudo['identificacion'] ?? $cedulaAuditada),
                'codigo_persona' => $sriDeudasCrudo['codigo_persona'] ?? null,
                'ruc' => $sriDeudasCrudo['ruc'] ?? null,
                'razon_social' => $sriDeudasCrudo['razon_social'] ?? null,
                'provincia' => $sriDeudasCrudo['provincia'] ?? null,
                'fecha_corte' => $sriDeudasCrudo['fecha_corte'] ?? null,
                'tiene_deudas' => (bool) ($sriDeudasCrudo['tiene_deudas'] ?? ($deudaFirme > 0 || $suspendidas > 0)),
                'deuda_firme' => $deudaFirme,
                'suspendidas' => $suspendidas,
                'cantidad' => (int) ($sriDeudasCrudo['cantidad'] ?? count($listado)),
                'total_saldo_deuda' => round((float) ($sriDeudasCrudo['total_saldo_deuda'] ?? 0), 2),
                'total_saldo_impuesto' => round((float) ($sriDeudasCrudo['total_saldo_impuesto'] ?? 0), 2),
                'total_saldo_interes' => round((float) ($sriDeudasCrudo['total_saldo_interes'] ?? 0), 2),
                'total_saldo_multa' => round((float) ($sriDeudasCrudo['total_saldo_multa'] ?? 0), 2),
                'total_saldo_recargo' => round((float) ($sriDeudasCrudo['total_saldo_recargo'] ?? 0), 2),
                'listado' => $listado,
                'error' => $sriDeudasCrudo['error'] ?? null,
            ];

            $data['sri_deudas'] = $resumenSriDeudas;

            if (($paqueteCapturado['multas']['status'] ?? '') === 'pending') {
                $data['multas'] = [
                    'ok' => false,
                    'cargando' => true,
                    'tiene_multas' => false,
                    'cantidad' => 0,
                    'total' => null,
                    'listado' => [],
                    'mensaje' => 'Consultando multas en Autority...',
                ];
            }

            return response()->json($data, $response->getStatusCode(), $response->headers->all());
        }

        return $response;
    }

    public function auditoriaAutority(Request $request): JsonResponse
    {
        set_time_limit(45);

        $placa = preg_replace(
            '/[\s\-]+/',
            '',
            strtoupper(trim((string) $request->input('placa', ''))),
        ) ?? '';

        if ($placa === '' || preg_match('/^[A-Z0-9]{5,10}$/', $placa) !== 1) {
            return response()->json([
                'success' => false,
                'multas' => [
                    'ok' => false,
                    'cargando' => false,
                    'tiene_multas' => false,
                    'cantidad' => 0,
                    'total' => 0.0,
                    'listado' => [],
                    'mensaje' => 'Placa inválida.',
                ],
            ], 422);
        }

        $token = bin2hex(random_bytes(12));
        $archivoTemp = storage_path("app/autority_{$token}.json");

        try {
            $this->ejecutarConsultaAutority($placa, $archivoTemp);
            $contenido = file_exists($archivoTemp) ? @file_get_contents($archivoTemp) : false;
            $multasRaw = is_string($contenido) ? json_decode($contenido, true) : null;

            $resumenMultas = $this->auditoriaVehicularService->procesarMultas([
                'multas' => is_array($multasRaw) ? $multasRaw : ['status' => 'error', 'data' => []],
            ]);
            $resumenMultas['cargando'] = false;

            return response()->json([
                'success' => true,
                'multas' => $resumenMultas,
            ]);
        } finally {
            if (file_exists($archivoTemp)) {
                @unlink($archivoTemp);
            }
        }
    }

    protected function ejecutarConsultaAutority(string $placa, string $archivoTemp): int
    {
        $nodeBin = file_exists('C:\laragon\bin\nodejs\node-v22\node.exe')
            ? '"C:\laragon\bin\nodejs\node-v22\node.exe"'
            : 'node';
        $scriptPath = base_path('consultar_multas.cjs');
        $salida = [];
        $codigo = 0;

        exec(
            sprintf('%s %s %s %s 2>&1', $nodeBin, escapeshellarg($scriptPath), escapeshellarg($placa), escapeshellarg($archivoTemp)),
            $salida,
            $codigo,
        );

        return $codigo;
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

        // Usa auditoria_completa.cjs con --sin-autority para respuesta rápida; Autority carga en segundo plano
        $usaAuditoriaCompleta = file_exists(base_path('auditoria_completa.cjs'));
        $scriptPath = $usaAuditoriaCompleta
            ? base_path('auditoria_completa.cjs')
            : base_path('consultar_axis.cjs');

        $salidaConsola = [];
        $flagSinAutority = $usaAuditoriaCompleta ? ' --sin-autority' : '';
        $codigoSalida = 0;

        exec(
            sprintf(
                '%s %s %s %s %s%s 2>&1',
                $nodeBin,
                escapeshellarg($scriptPath),
                escapeshellarg($placa),
                escapeshellarg($archivoTemp),
                escapeshellarg($cedula),
                $flagSinAutority,
            ),
            $salidaConsola,
            $codigoSalida,
        );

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

        exec(
            sprintf('%s %s %s %s 2>&1', $nodeBin, escapeshellarg($scriptPath), escapeshellarg($placa), escapeshellarg($archivoTemp)),
            $salidaAxis,
            $codigoSalidaAxis,
        );

        return $codigoSalidaAxis;
    }
}

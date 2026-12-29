<?php

namespace App\Services\VehiculoIngreso;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Pais;
use App\Models\Servicio;
use App\Models\Tipo_combustible;
use App\Models\TipoVehiculo;
use App\Models\Transmision;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class AxisCloudService
{
    /**
     * Consulta los datos de un vehículo por placa en AxisCloud y resuelve sus catálogos.
     *
     * @param  Closure(string, string): int  $ejecutarScriptAxis
     */
    public function consultarPorPlaca(string $placaRaw, Closure $ejecutarScriptAxis): JsonResponse
    {
        $placa = preg_replace('/[\s\-]+/', '', strtoupper(trim($placaRaw))) ?? '';

        if ($placa === '' || preg_match('/^[A-Z0-9]{5,10}$/', $placa) !== 1) {
            return response()->json([
                'success' => false,
                'message' => 'Ingrese un número de placa válido (5 a 10 caracteres alfanuméricos).',
            ], 422);
        }

        $token = bin2hex(random_bytes(12));
        $archivoTemp = storage_path("app/axis_{$token}.json");

        try {
            $ejecutarScriptAxis($placa, $archivoTemp);

            if (! file_exists($archivoTemp)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Error al consultar AxisCloud. Intente nuevamente.',
                ], 500);
            }

            $jsonTexto = @file_get_contents($archivoTemp);
        } finally {
            if (file_exists($archivoTemp)) {
                @unlink($archivoTemp);
            }
        }

        $respuestaExterna = is_string($jsonTexto) ? json_decode($jsonTexto, true) : null;

        if (isset($respuestaExterna['error_script'])) {
            Log::warning('Error reportado por script de AxisCloud', [
                'placa' => $placa,
                'error_script' => mb_substr((string) $respuestaExterna['error_script'], 0, 500),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'No se pudo obtener respuesta de AxisCloud en este momento. Puedes ingresar los datos manualmente.',
            ], 422);
        }

        $datos = null;
        if (isset($respuestaExterna['campos'])) {
            $datos = is_string($respuestaExterna['campos'])
                ? json_decode($respuestaExterna['campos'], true)
                : $respuestaExterna['campos'];
        } elseif (isset($respuestaExterna['lsDatosIdentificacion'])) {
            $datos = $respuestaExterna;
        }

        if (! $datos || empty($datos['lsDatosIdentificacion'])) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontraron datos para la placa '.$placa.' en AxisCloud.',
            ], 404);
        }

        $extraerValor = static function (array $lista, string $etiquetaBuscada): string {
            foreach ($lista as $item) {
                if (isset($item['etiqueta']) && mb_stripos($item['etiqueta'], $etiquetaBuscada, 0, 'UTF-8') !== false) {
                    return trim((string) ($item['valor'] ?? ''));
                }
            }

            return '';
        };

        $identificacion = $datos['lsDatosIdentificacion'] ?? [];
        $modeloInfo = $datos['lsDatosModelo'] ?? [];
        $otrasInfo = $datos['lsOtrasCaracteristicas'] ?? [];
        $revisionInfo = is_array($datos['lsRevision'] ?? null) ? $datos['lsRevision'] : [];

        $servicio = trim((string) ($datos['lsServicio'] ?? ''));

        $chasis = $extraerValor($identificacion, 'VIN');
        $motor = $extraerValor($identificacion, 'Motor');
        $nombreMarca = $extraerValor($modeloInfo, 'Marca');
        $nombreModelo = $extraerValor($modeloInfo, 'Modelo');
        $anio = $extraerValor($modeloInfo, 'Fabricaci');
        $nombrePais = $extraerValor($modeloInfo, 'Pa');
        $nombreClase = $extraerValor($otrasInfo, 'Clase Veh');
        $tipoVehiculo = $extraerValor($otrasInfo, 'Tipo Veh');
        $nombreColor = $extraerValor($otrasInfo, 'Color 1');
        $fechaRevisionHastaRaw = $extraerValor($revisionInfo, 'Última Revisión Hasta');
        $fechaCaducidadRevision = self::normalizarFechaMysql($fechaRevisionHastaRaw);

        $cilindrajeOficial = $extraerValor($otrasInfo, 'Cilindraje') ?: $extraerValor($modeloInfo, 'Cilindraje');
        $combustibleOficial = $extraerValor($otrasInfo, 'Combustible') ?: $extraerValor($modeloInfo, 'Combustible');
        $transmisionOficial = $extraerValor($otrasInfo, 'Transmisi') ?: $extraerValor($modeloInfo, 'Transmisi');

        $especificaciones = AxisModeloParser::extraerEspecificaciones(
            $nombreModelo,
            $cilindrajeOficial,
            $combustibleOficial,
            $transmisionOficial,
        );
        $cilindraje = $especificaciones['cilindraje'];

        $marca = $nombreMarca ? Marca_vehiculo::firstOrCreate(['nombre' => ucwords(mb_strtolower($nombreMarca, 'UTF-8'))]) : null;
        $pais = $nombrePais ? Pais::firstOrCreate(['nombre' => ucwords(mb_strtolower($nombrePais, 'UTF-8'))]) : null;
        $color = $nombreColor ? Color_vehiculo::firstOrCreate(['nombre' => ucwords(mb_strtolower($nombreColor, 'UTF-8'))]) : null;
        $clase = $nombreClase ? Clase_Vehiculo::firstOrCreate(['nombre' => ucwords(mb_strtolower($nombreClase, 'UTF-8'))]) : null;

        $tipoVehiculoNormalizado = $tipoVehiculo !== '' ? mb_strtoupper($tipoVehiculo, 'UTF-8') : '';
        if ($tipoVehiculoNormalizado !== '') {
            $tipoVehModel = TipoVehiculo::query()
                ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($tipoVehiculoNormalizado, 'UTF-8')])
                ->first() ?? TipoVehiculo::firstOrCreate(['nombre' => $tipoVehiculoNormalizado]);
            $tipoVehiculo = $tipoVehModel->nombre;
        }

        $servicioNormalizado = $servicio !== '' ? mb_strtoupper($servicio, 'UTF-8') : '';
        if ($servicioNormalizado !== '') {
            $servicioModel = Servicio::query()
                ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($servicioNormalizado, 'UTF-8')])
                ->first() ?? Servicio::firstOrCreate(['nombre' => $servicioNormalizado]);
            $servicio = $servicioModel->nombre;
        }

        return response()->json([
            'success' => true,
            'vehiculo' => [
                'id_vehiculo' => $placa,
                'chasis' => $chasis,
                'motor' => $motor,
                'modelo' => $nombreModelo,
                'anio' => is_numeric($anio) ? (int) $anio : (int) date('Y'),
                'cilindraje' => $cilindraje,
                'combustible' => $especificaciones['combustible'],
                'id_tipo_combustible' => $especificaciones['id_tipo_combustible'],
                'transmision' => $especificaciones['transmision'],
                'id_transmision' => $especificaciones['id_transmision'],
                'servicio' => $servicio,
                'tipo_vehiculo' => $tipoVehiculo,
                'fecha_caducidad_revision' => $fechaCaducidadRevision,
                'id_marca' => $marca ? $marca->id_marca : '',
                'id_pais' => $pais ? $pais->id_pais : '',
                'id_color' => $color ? $color->id_color : '',
                'id_clase' => $clase ? $clase->id_clase : '',
            ],
            'catalogos' => [
                'marcas' => Marca_vehiculo::query()->orderBy('nombre')->get(),
                'paises' => Pais::query()->orderBy('nombre')->get(),
                'colores' => Color_vehiculo::query()->orderBy('nombre')->get(),
                'clases' => Clase_Vehiculo::query()->orderBy('nombre')->get(),
                'tipos_vehiculo' => TipoVehiculo::query()->orderBy('nombre')->get(['id_tipo_vehiculo', 'nombre']),
                'servicios' => Servicio::query()->orderBy('nombre')->get(['id_servicio', 'nombre']),
                'combustibles' => Tipo_combustible::query()->orderBy('nombre')->get(['id_tipo_combustible', 'nombre']),
                'transmisiones' => Transmision::query()->orderBy('nombre')->get(['id_transmision', 'nombre']),
            ],
        ]);
    }

    public static function normalizarFechaMysql(?string $valor): ?string
    {
        if (! is_string($valor)) {
            return null;
        }

        $limpio = trim($valor);
        if ($limpio === '') {
            return null;
        }

        foreach (['d-m-Y H:i:s', 'd-m-Y', 'd/m/Y H:i:s', 'd/m/Y', 'Y-m-d H:i:s', 'Y-m-d'] as $formato) {
            try {
                $fecha = Carbon::createFromFormat($formato, $limpio);
                if ($fecha !== false) {
                    return $fecha->format('Y-m-d');
                }
            } catch (\Throwable) {
                // Intentar siguiente formato
            }
        }

        return null;
    }
}

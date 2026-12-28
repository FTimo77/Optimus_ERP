<?php

namespace App\Services\Vehiculos;

use App\Models\Patio;
use App\Models\Vehiculo;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Recomienda el patio destino más conveniente para un vehículo que finaliza el alistamiento.
 *
 * El ranking se resuelve mediante un pipeline de criterios (ver `criterios()`), de modo que
 * a futuro se puedan incorporar métricas históricas de ventas/rotación sin reescribir
 * el controlador ni la vista.
 */
class RecomendadorPatioService
{
    /**
     * Estados que representan un vehículo "disponible para la venta" físicamente en un patio.
     *
     * @var list<string>
     */
    public const ESTADOS_DISPONIBLES = ['Disponible'];

    /**
     * Nombre del patio técnico que no se considera destino definitivo.
     */
    public const PATIO_TECNICO = 'Alistamiento';

    /**
     * Modelos compuestos (se comparan sin espacios ni guiones) y su forma canónica.
     *
     * @var array<string, string>
     */
    private const MODELOS_COMPUESTOS = [
        'DMAX' => 'D-MAX',
        'CRV' => 'CR-V',
        'HRV' => 'HR-V',
        'BRV' => 'BR-V',
        'CX3' => 'CX-3',
        'CX5' => 'CX-5',
        'CX7' => 'CX-7',
        'CX9' => 'CX-9',
        'CX30' => 'CX-30',
        'MX5' => 'MX-5',
        'BT50' => 'BT-50',
        'LANDCRUISER' => 'LAND CRUISER',
        'GRANDVITARA' => 'GRAND VITARA',
        'GRANDI10' => 'GRAND I10',
        'GRANDCARAVAN' => 'GRAND CARAVAN',
        'SANTAFE' => 'SANTA FE',
        'SPARKGT' => 'SPARK GT',
    ];

    /**
     * Sufijos de versión, motor, transmisión, combustible y carrocería que no forman parte del modelo base.
     *
     * @var list<string>
     */
    private const TOKENS_RUIDO = [
        'AC', 'CD', 'CS', 'CE', 'TA', 'TM', 'AT', 'MT', 'CVT', 'DCT', 'AUT', 'MEC', 'MANUAL', 'AUTOMATICO',
        '4X4', '4X2', '2WD', '4WD', 'AWD', 'FWD', 'RWD',
        'DIESEL', 'GASOLINA', 'HIBRIDO', 'ELECTRICO', 'GLP', 'GNV', 'TDI', 'CRDI', 'TURBO', 'TDCI',
        'HIGH', 'COUNTRY', 'HI', 'RIDE', 'LT', 'LTZ', 'LS', 'FULL', 'STD', 'HB', 'SD', 'SUV', 'GL', 'GLX', 'GLS',
        'SPORT', 'PREMIER', 'PREMIUM', 'LIMITED', 'ADVANCE', 'ACTIVE', 'LUXURY', 'BASE', 'TRENDLINE',
        'COMFORTLINE', 'HIGHLINE', 'CL', 'GT', 'SR', 'SRV', 'SRX', 'EX', 'LX', 'DX', 'SE', 'SL', 'SV',
        'DC', 'SC', 'CABINA', 'DOBLE', 'SIMPLE', 'COUPE', 'SEDAN', 'HATCHBACK', 'WAGON', 'VAN', 'PICKUP',
        'LUJO', 'A', 'N', 'L', 'V6', 'V8', 'I4', 'TURBOCOMPRESOR', 'PLUS',
    ];

    /**
     * Devuelve únicamente el modelo base (ej. COLORADO, D-MAX, GOL) de una cadena con especificaciones.
     */
    public function extraerModeloBase(string $nombreModelo): string
    {
        $texto = Str::upper(Str::ascii(trim($nombreModelo)));
        $texto = (string) preg_replace('/[^A-Z0-9\-\.\s]/', ' ', $texto);
        // Cilindrajes: 2.8, 1.6L, 2800, 1600
        $texto = (string) preg_replace('/\b\d\.\d{1,2}L?\b/', ' ', $texto);
        $texto = (string) preg_replace('/\b\d{4}\b/', ' ', $texto);
        $texto = trim((string) preg_replace('/\s+/', ' ', $texto));

        if ($texto === '') {
            return '';
        }

        $tokens = explode(' ', $texto);

        // 1) Modelos compuestos conocidos al inicio de la cadena (D-MAX, D MAX, DMAX, CR-V, LAND CRUISER...)
        $maxTokensCompuesto = 3;
        for ($n = min($maxTokensCompuesto, count($tokens)); $n >= 1; $n--) {
            $clave = str_replace(['-', ' ', '.'], '', implode('', array_slice($tokens, 0, $n)));
            if (isset(self::MODELOS_COMPUESTOS[$clave])) {
                return self::MODELOS_COMPUESTOS[$clave];
            }
        }

        // 2) Primer token significativo (ignorando ruido técnico)
        foreach ($tokens as $token) {
            $token = trim($token, '-.');
            if ($token === '' || in_array($token, self::TOKENS_RUIDO, true)) {
                continue;
            }

            return $token;
        }

        return trim($tokens[0], '-.');
    }

    /**
     * Calcula la recomendación de patio para un vehículo concreto.
     *
     * @return array<string, mixed>
     */
    public function recomendarParaVehiculo(Vehiculo $vehiculo, ?Collection $inventarioDisponible = null): array
    {
        return $this->recomendarParaModelo(
            (string) ($vehiculo->modelo ?? ''),
            (string) $vehiculo->id_vehiculo,
            $inventarioDisponible,
        );
    }

    /**
     * Variante reutilizable cuando solo se dispone del texto del modelo (permite precargar el inventario una sola vez).
     *
     * @param  Collection<int, Vehiculo>|null  $inventarioDisponible  Resultado previo de `cargarInventarioDisponible()`.
     * @return array<string, mixed>
     */
    public function recomendarParaModelo(
        string $nombreModelo,
        ?string $excluirIdVehiculo = null,
        ?Collection $inventarioDisponible = null,
    ): array {
        $modeloBase = $this->extraerModeloBase($nombreModelo);
        $inventario = $inventarioDisponible ?? $this->cargarInventarioDisponible();
        if ($excluirIdVehiculo !== null && $excluirIdVehiculo !== '') {
            $inventario = $inventario->reject(
                static fn (Vehiculo $v): bool => (string) $v->id_vehiculo === $excluirIdVehiculo,
            );
        }

        $inventarioPorPatio = $inventario->groupBy('id_patio');

        $ranking = Patio::query()
            ->where('nombre', '!=', self::PATIO_TECNICO)
            ->orderBy('nombre')
            ->get(['id_patio', 'nombre'])
            ->map(function (Patio $patio) use ($inventarioPorPatio, $modeloBase): array {
                /** @var Collection<int, Vehiculo> $vehiculosPatio */
                $vehiculosPatio = $inventarioPorPatio->get($patio->id_patio, collect());

                $coincidencias = $modeloBase === ''
                    ? 0
                    : $vehiculosPatio->filter(
                        fn (Vehiculo $v): bool => $this->extraerModeloBase((string) $v->modelo) === $modeloBase,
                    )->count();

                return [
                    'id_patio' => (int) $patio->id_patio,
                    'nombre' => (string) $patio->nombre,
                    'coincidencias_modelo' => $coincidencias,
                    'total_disponibles' => $vehiculosPatio->count(),
                    // Reservado para futura integración con el módulo de Ventas (rotación histórica por patio y modelo).
                    'indice_ventas_modelo' => $this->indiceVentasHistoricas($modeloBase, (int) $patio->id_patio),
                ];
            })
            ->all();

        $ranking = $this->ordenar($ranking);

        if ($ranking === []) {
            return [
                'modelo_base_detectado' => $modeloBase,
                'patio_recomendado_id' => null,
                'patio_recomendado_nombre' => null,
                'motivo' => 'No hay patios configurados para recomendar.',
                'criterio_aplicado' => 'sin_patios',
                'ranking_patios' => [],
            ];
        }

        $mejor = $ranking[0];
        $etiquetaModelo = $modeloBase !== '' ? $modeloBase : 'este modelo';

        $empatadosModelo = array_filter(
            $ranking,
            static fn (array $p): bool => $p['coincidencias_modelo'] === $mejor['coincidencias_modelo'],
        );
        $huboEmpateEnModelo = count($empatadosModelo) > 1;
        $empatadosTotal = array_filter(
            $empatadosModelo,
            static fn (array $p): bool => $p['total_disponibles'] === $mejor['total_disponibles'],
        );

        $criterio = match (true) {
            ! $huboEmpateEnModelo => 'menor_coincidencia_modelo',
            count($empatadosTotal) === 1 => 'desempate_inventario_total',
            default => 'desempate_nombre',
        };

        $motivo = "Menor cantidad de {$etiquetaModelo} ({$mejor['coincidencias_modelo']} unid.) · {$mejor['total_disponibles']} disponibles en total";
        if ($huboEmpateEnModelo) {
            $motivo = "Empate en {$etiquetaModelo} ({$mejor['coincidencias_modelo']} unid.); menor inventario total ({$mejor['total_disponibles']} disponibles)";
        }

        return [
            'modelo_base_detectado' => $modeloBase,
            'patio_recomendado_id' => $mejor['id_patio'],
            'patio_recomendado_nombre' => $mejor['nombre'],
            'motivo' => $motivo,
            'criterio_aplicado' => $criterio,
            'ranking_patios' => $ranking,
        ];
    }

    /**
     * Una sola consulta con todos los vehículos disponibles para la venta asignados a un patio.
     *
     * @return Collection<int, Vehiculo>
     */
    public function cargarInventarioDisponible(): Collection
    {
        return Vehiculo::query()
            ->whereNotNull('id_patio')
            ->whereHas('estado', static fn ($q) => $q->whereIn('nombre', self::ESTADOS_DISPONIBLES))
            ->get(['id_vehiculo', 'id_patio', 'modelo', 'id_estado']);
    }

    /**
     * Pipeline de criterios de ordenamiento (todos ascendentes). Para agregar un nuevo criterio
     * basta con añadir una entrada con la clave del arreglo `ranking_patios` o un closure.
     *
     * @return list<callable(array<string, mixed>): int|float|string>
     */
    protected function criterios(): array
    {
        return [
            // Criterio 1 (principal): menor cantidad del mismo modelo base.
            static fn (array $p): int => $p['coincidencias_modelo'],
            // Criterio 2 (desempate): menor inventario total disponible.
            static fn (array $p): int => $p['total_disponibles'],
            // Criterio 3 (futuro): mayor rotación histórica del modelo en el patio => menor valor de orden.
            // Mientras `indice_ventas_modelo` sea null no altera el ranking.
            static fn (array $p): float => -1 * (float) ($p['indice_ventas_modelo'] ?? 0),
            // Desempate determinista.
            static fn (array $p): string => $p['nombre'],
        ];
    }

    /**
     * Punto de extensión: índice de ventas/rotación del modelo base en un patio (mayor = vende más).
     * Devuelve null hasta que se integre el histórico del módulo de Ventas.
     */
    protected function indiceVentasHistoricas(string $modeloBase, int $idPatio): ?float
    {
        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $ranking
     * @return list<array<string, mixed>>
     */
    private function ordenar(array $ranking): array
    {
        $criterios = $this->criterios();

        usort($ranking, static function (array $a, array $b) use ($criterios): int {
            foreach ($criterios as $criterio) {
                $comparacion = $criterio($a) <=> $criterio($b);
                if ($comparacion !== 0) {
                    return $comparacion;
                }
            }

            return 0;
        });

        return array_values($ranking);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class AlistamientoInternoActividad extends Model
{
    public const MODULO_INTERNO = 'interno';

    public const MODULO_EXTERNO = 'externo';

    public const MINUTOS_PULIDO_VEHICULO = 180;

    public const MINUTOS_PULIDO_CAMIONETA = 240;

    public const AREAS_INTERNO = [
        'Techo',
        'Asientos',
        'Piso',
        'Entradas',
        'Chasis',
    ];

    public const ETIQUETAS_AREA = [
        'Techo' => 'Techo (cielo del vehículo)',
        'Asientos' => 'Asientos',
        'Piso' => 'Piso',
        'Entradas' => 'Entradas',
        'Chasis' => 'Chasis',
    ];

    protected $table = 'alistamiento_interno_actividades';

    protected $fillable = [
        'modulo',
        'area',
        'nivel',
        'nombre',
        'descripcion',
        'minutos_estandar',
        'es_opcional',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'nivel' => 'integer',
            'minutos_estandar' => 'integer',
            'es_opcional' => 'boolean',
            'activo' => 'boolean',
        ];
    }

    /**
     * Definición base idempotente del catálogo de Orden de Trabajo Interno y actividades Externas.
     *
     * @return list<array<string, mixed>>
     */
    public static function definicionesBase(): array
    {
        return [
            // ==========================================
            // ALISTAMIENTO INTERNO — ORDEN DE TRABAJO
            // ==========================================
            [
                'modulo' => self::MODULO_INTERNO,
                'area' => 'Techo',
                'nivel' => 1,
                'nombre' => 'Techo (cielo del vehículo) — Nivel 1',
                'descripcion' => 'Tapizado casi o nada sucio sin manchas que no toque desarmar o negros.',
                'minutos_estandar' => 30,
                'es_opcional' => false,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_INTERNO,
                'area' => 'Techo',
                'nivel' => 2,
                'nombre' => 'Techo (cielo del vehículo) — Nivel 2',
                'descripcion' => 'Tapizados sucios, manchados o de colores claros y que toque desarmar.',
                'minutos_estandar' => 60,
                'es_opcional' => false,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_INTERNO,
                'area' => 'Asientos',
                'nivel' => 1,
                'nombre' => 'Asientos — Nivel 1',
                'descripcion' => 'Tapizado casi o nada sucio sin manchas o que tengan forros o sean de cuero.',
                'minutos_estandar' => 30,
                'es_opcional' => false,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_INTERNO,
                'area' => 'Asientos',
                'nivel' => 2,
                'nombre' => 'Asientos — Nivel 2',
                'descripcion' => 'Tapizados sucios, manchados o de colores claros que toquen fregar.',
                'minutos_estandar' => 60,
                'es_opcional' => false,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_INTERNO,
                'area' => 'Asientos',
                'nivel' => 3,
                'nombre' => 'Asientos — Nivel 3',
                'descripcion' => 'Tapizado percudido que toque desarmar.',
                'minutos_estandar' => 90,
                'es_opcional' => false,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_INTERNO,
                'area' => 'Piso',
                'nivel' => 1,
                'nombre' => 'Piso — Nivel 1',
                'descripcion' => 'Tapizado casi o nada sucio sin manchas.',
                'minutos_estandar' => 30,
                'es_opcional' => false,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_INTERNO,
                'area' => 'Piso',
                'nivel' => 2,
                'nombre' => 'Piso — Nivel 2',
                'descripcion' => 'Tapizados sucios manchados que toquen fregar.',
                'minutos_estandar' => 60,
                'es_opcional' => false,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_INTERNO,
                'area' => 'Piso',
                'nivel' => 3,
                'nombre' => 'Piso — Nivel 3',
                'descripcion' => 'Que esté manchado y lleno de grasa y toque desarmar.',
                'minutos_estandar' => 90,
                'es_opcional' => false,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_INTERNO,
                'area' => 'Entradas',
                'nivel' => 1,
                'nombre' => 'Entradas — Nivel 1',
                'descripcion' => 'Carros de casa y que no estén sucios (entre las puertas, compuerta y motor), vehículo que venga previamente de lavadora.',
                'minutos_estandar' => 30,
                'es_opcional' => false,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_INTERNO,
                'area' => 'Entradas',
                'nivel' => 2,
                'nombre' => 'Entradas — Nivel 2',
                'descripcion' => 'Carros muy sucios (entre las puertas, compuerta y motor), vehículo que venga previamente de lavadora.',
                'minutos_estandar' => 60,
                'es_opcional' => false,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_INTERNO,
                'area' => 'Chasis',
                'nivel' => 1,
                'nombre' => 'Chasis — Nivel 1',
                'descripcion' => 'Vehículo que toque pintar la mesa protector del cárter y hojas que no se necesite lijar.',
                'minutos_estandar' => 30,
                'es_opcional' => false,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_INTERNO,
                'area' => 'Chasis',
                'nivel' => 2,
                'nombre' => 'Chasis — Nivel 2',
                'descripcion' => 'Vehículo que toque pintar la mesa protector, tambores, cárter y hojas que necesite lijar.',
                'minutos_estandar' => 90,
                'es_opcional' => false,
                'activo' => true,
            ],

            // ==========================================
            // ALISTAMIENTO EXTERNO — ACTIVIDADES
            // ==========================================
            [
                'modulo' => self::MODULO_EXTERNO,
                'area' => null,
                'nivel' => null,
                'nombre' => 'Lijado',
                'descripcion' => 'Lijado previo de superficie exterior (opcional según inspección de Etapa 1).',
                'minutos_estandar' => 45,
                'es_opcional' => true,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_EXTERNO,
                'area' => null,
                'nivel' => null,
                'nombre' => 'Pulido',
                'descripcion' => 'Pulido completo de carrocería (180 min vehículo / 240 min camioneta).',
                'minutos_estandar' => self::MINUTOS_PULIDO_VEHICULO,
                'es_opcional' => false,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_EXTERNO,
                'area' => null,
                'nivel' => null,
                'nombre' => 'Pasar máquina',
                'descripcion' => 'Pulido sencillo / pasar máquina (definido en Etapa 4 cuando no requiere pulido completo).',
                'minutos_estandar' => 30,
                'es_opcional' => true,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_EXTERNO,
                'area' => null,
                'nivel' => null,
                'nombre' => 'Lavado',
                'descripcion' => 'Lavado exterior completo de carrocería, guardabarros y rines.',
                'minutos_estandar' => 30,
                'es_opcional' => false,
                'activo' => true,
            ],
            [
                'modulo' => self::MODULO_EXTERNO,
                'area' => null,
                'nivel' => null,
                'nombre' => 'Encerado',
                'descripcion' => 'Aplicación de cera protectora y acabado final exterior.',
                'minutos_estandar' => 30,
                'es_opcional' => false,
                'activo' => true,
            ],
        ];
    }

    /**
     * Garantiza de forma idempotente que existan todos los niveles/actividades base sin pisar minutos editados.
     */
    public static function asegurarCatalogoPorDefecto(): void
    {
        if (! Schema::hasTable('alistamiento_interno_actividades')) {
            return;
        }

        foreach (self::definicionesBase() as $item) {
            $clave = $item['modulo'] === self::MODULO_INTERNO
                ? [
                    'modulo' => $item['modulo'],
                    'area' => $item['area'],
                    'nivel' => $item['nivel'],
                ]
                : [
                    'modulo' => $item['modulo'],
                    'nombre' => $item['nombre'],
                ];

            self::query()->firstOrCreate($clave, $item);
        }
    }

    /**
     * Obtiene el catálogo de Alistamiento Interno agrupado por área en orden oficial.
     *
     * @return list<array<string, mixed>>
     */
    public static function obtenerCatalogoInternoAgrupado(): array
    {
        self::asegurarCatalogoPorDefecto();

        if (! Schema::hasTable('alistamiento_interno_actividades')) {
            return [];
        }

        $filas = self::query()
            ->where('modulo', self::MODULO_INTERNO)
            ->where('activo', true)
            ->orderBy('nivel')
            ->get();

        $resultado = [];
        foreach (self::AREAS_INTERNO as $area) {
            $niveles = $filas
                ->where('area', $area)
                ->values()
                ->map(static fn (self $act): array => [
                    'id' => $act->id,
                    'area' => $act->area,
                    'nivel' => (int) $act->nivel,
                    'nombre' => $act->nombre,
                    'descripcion' => $act->descripcion ?? '',
                    'minutos_estandar' => (int) $act->minutos_estandar,
                ])
                ->all();

            $resultado[] = [
                'area' => $area,
                'etiqueta' => self::ETIQUETAS_AREA[$area] ?? $area,
                'niveles' => $niveles,
            ];
        }

        return $resultado;
    }

    /**
     * Normaliza una selección de niveles de Orden de Trabajo Interno y calcula los minutos totales exactos.
     *
     * @param  array<string, mixed>  $entrada
     * @return array{niveles: array<string, int|null>, items: list<array<string, mixed>>, total_minutos: int, definida: bool}
     */
    public static function normalizarOrdenTrabajoInterno(array $entrada): array
    {
        self::asegurarCatalogoPorDefecto();

        $nivelesInput = is_array($entrada['niveles'] ?? null)
            ? $entrada['niveles']
            : $entrada;

        $mapaActividades = [];
        if (Schema::hasTable('alistamiento_interno_actividades')) {
            $filas = self::query()
                ->where('modulo', self::MODULO_INTERNO)
                ->where('activo', true)
                ->get();
            foreach ($filas as $act) {
                $mapaActividades[$act->area.':'.$act->nivel] = [
                    'id' => $act->id,
                    'area' => (string) $act->area,
                    'etiqueta_area' => self::ETIQUETAS_AREA[$act->area] ?? (string) $act->area,
                    'nivel' => (int) $act->nivel,
                    'nombre' => $act->nombre,
                    'descripcion' => (string) ($act->descripcion ?? ''),
                    'minutos' => (int) $act->minutos_estandar,
                ];
            }
        } else {
            foreach (self::definicionesBase() as $def) {
                if ($def['modulo'] !== self::MODULO_INTERNO) {
                    continue;
                }
                $mapaActividades[$def['area'].':'.$def['nivel']] = [
                    'id' => null,
                    'area' => (string) $def['area'],
                    'etiqueta_area' => self::ETIQUETAS_AREA[$def['area']] ?? (string) $def['area'],
                    'nivel' => (int) $def['nivel'],
                    'nombre' => (string) $def['nombre'],
                    'descripcion' => (string) ($def['descripcion'] ?? ''),
                    'minutos' => (int) $def['minutos_estandar'],
                ];
            }
        }

        $nivelesLimpiados = [];
        $items = [];
        $totalMinutos = 0;

        foreach (self::AREAS_INTERNO as $area) {
            $valorRaw = $nivelesInput[$area] ?? $nivelesInput[strtolower($area)] ?? null;
            $nivel = is_numeric($valorRaw) ? (int) $valorRaw : null;

            if ($nivel !== null && isset($mapaActividades[$area.':'.$nivel])) {
                $meta = $mapaActividades[$area.':'.$nivel];
                $nivelesLimpiados[$area] = $nivel;
                $items[] = $meta;
                $totalMinutos += $meta['minutos'];
            } else {
                $nivelesLimpiados[$area] = null;
            }
        }

        return [
            'niveles' => $nivelesLimpiados,
            'items' => $items,
            'total_minutos' => $totalMinutos,
            'definida' => $items !== [],
        ];
    }

    /**
     * Determina si el vehículo corresponde a categoría Camioneta para aplicar tiempo de pulido de 240 min (4h).
     */
    public static function esCamioneta(?string $clase, ?string $tipoVehiculo = null): bool
    {
        foreach ([$clase, $tipoVehiculo] as $valor) {
            if (! is_string($valor) || trim($valor) === '') {
                continue;
            }

            $normalizado = mb_strtolower(trim($valor), 'UTF-8');
            $sinTildes = str_replace(['á', 'é', 'í', 'ó', 'ú'], ['a', 'e', 'i', 'o', 'u'], $normalizado);

            if (
                str_contains($sinTildes, 'camioneta')
                || str_contains($sinTildes, 'pick up')
                || str_contains($sinTildes, 'pickup')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Calcula los minutos efectivos de una actividad de Alistamiento Externo considerando clase Camioneta para Pulido.
     */
    public static function minutosParaActividadExterna(self $actividad, bool $esCamioneta): int
    {
        if (mb_strtolower(trim($actividad->nombre), 'UTF-8') === 'pulido') {
            if ($esCamioneta) {
                return self::MINUTOS_PULIDO_CAMIONETA;
            }

            return (int) $actividad->minutos_estandar;
        }

        return (int) $actividad->minutos_estandar;
    }
}

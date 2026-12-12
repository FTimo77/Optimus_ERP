<?php

namespace Database\Seeders;

use App\Models\AlistamientoServicioFijo;
use App\Models\AlistamientoTapiceriaPieza;
use App\Models\CatalogoRepuestoAlistamiento;
use Illuminate\Database\Seeder;

class CatalogoAlistamientoEtapa1Seeder extends Seeder
{
    public function run(): void
    {
        $repuestos = [
            'Tapa de motor',
            'Tapa de gasolina',
            'Faros delanteros',
            'Mascarilla',
            'Guardachoque delantero',
            'Soporte de guardachoque',
            'Refuerzo',
            'Puente',
            'Remache',
            'Direccionales',
            'Parabrisa',
            'Tapacubos',
            'Llantas exteriores',
            'Llanta de emergencia',
            'Guardalodo',
            'Guardapolvo',
            'Faros y guías posteriores',
            'Guardachoque posterior',
            'Compuerta posterior',
            'Antena',
            'Molduras exteriores',
            'Espejos y retrovisor',
            'Emblemas',
            'Radio',
            'Perilla',
            'Ductos de ventilación',
            'Viseras',
            'Palancas',
        ];

        foreach ($repuestos as $nombre) {
            $esLlanta = in_array($nombre, ['Llantas exteriores', 'Llanta de emergencia'], true);

            CatalogoRepuestoAlistamiento::query()->firstOrCreate(
                [
                    'nombre' => $nombre,
                    'categoria' => CatalogoRepuestoAlistamiento::CATEGORIA_REPUESTO,
                ],
                [
                    'requiere_estado_llanta' => $esLlanta,
                    'activo' => true,
                ],
            );
        }

        $accesorios = [
            'Carpa',
            'Estribos',
            'Neblineros',
            'Molduras',
            'Aros',
            'Roof rack',
            'Láminas de seguridad',
            'Kit de suspensión',
        ];

        foreach ($accesorios as $nombre) {
            CatalogoRepuestoAlistamiento::query()->firstOrCreate(
                [
                    'nombre' => $nombre,
                    'categoria' => CatalogoRepuestoAlistamiento::CATEGORIA_ACCESORIO,
                ],
                [
                    'requiere_estado_llanta' => false,
                    'activo' => true,
                ],
            );
        }

        $piezasTapiceria = [
            'asiento_conductor' => 'Asiento conductor',
            'asiento_copiloto' => 'Asiento copiloto',
            'asiento_posterior' => 'Asiento posterior',
            'techo' => 'Techo',
            'alfombra_piso' => 'Alfombra / Piso',
            'paneles_puerta' => 'Paneles de puerta',
        ];

        foreach ($piezasTapiceria as $clave => $nombre) {
            AlistamientoTapiceriaPieza::query()->firstOrCreate(
                ['clave' => $clave],
                [
                    'nombre' => $nombre,
                    'proveedor_id' => null,
                    'tarifa_unitaria_proveedor' => null,
                    'activo' => true,
                ],
            );
        }

        AlistamientoServicioFijo::query()->firstOrCreate(
            ['clave' => 'volante'],
            [
                'nombre' => 'Tapizado / Arreglo de Volante',
                'proveedor_id' => null,
                'valor_fijo' => null,
                'activo' => true,
            ],
        );
    }
}

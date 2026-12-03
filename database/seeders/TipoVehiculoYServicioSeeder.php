<?php

namespace Database\Seeders;

use App\Models\Servicio;
use App\Models\TipoVehiculo;
use Illuminate\Database\Seeder;

class TipoVehiculoYServicioSeeder extends Seeder
{
    public function run(): void
    {
        $tiposVehiculo = [
            'SEDAN',
            'SUV',
            'CAMIONETA',
            'HATCHBACK',
            'COUPE',
            'FURGONETA',
            'JEEP',
            'STATION WAGON',
        ];

        foreach ($tiposVehiculo as $nombre) {
            $existe = TipoVehiculo::query()
                ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombre, 'UTF-8')])
                ->exists();

            if (! $existe) {
                TipoVehiculo::firstOrCreate(['nombre' => $nombre]);
            }
        }

        $servicios = [
            'USO PARTICULAR',
            'USO PUBLICO',
            'USO ESTATAL',
            'USO COMERCIAL',
        ];

        foreach ($servicios as $nombre) {
            $existe = Servicio::query()
                ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombre, 'UTF-8')])
                ->exists();

            if (! $existe) {
                Servicio::firstOrCreate(['nombre' => $nombre]);
            }
        }
    }
}

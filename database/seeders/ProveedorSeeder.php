<?php

namespace Database\Seeders;

use App\Models\Proveedor;
use Illuminate\Database\Seeder;

class ProveedorSeeder extends Seeder
{
    public function run(): void
    {
        $existe = Proveedor::query()
            ->whereRaw('LOWER(TRIM(nombre)) = ?', ['fideicomiso'])
            ->exists();

        if (! $existe) {
            Proveedor::query()->firstOrCreate(
                ['nombre' => 'Fideicomiso'],
                [
                    'tipo' => 'Vehiculo',
                    'ruc_cedula' => null,
                ],
            );
        }
    }
}

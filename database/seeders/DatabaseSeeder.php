<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();
        $this->call([
            RolesAndPermissionsSeeder::class,
            TipoContratoSeeder::class,
            TipoClienteSeeder::class,
            CombustibleYTransmisionSeeder::class,
            TasaInteresSeeder::class,
            FuenteVentaSeeder::class,
            TipoVehiculoYServicioSeeder::class,
            CatalogoAlistamientoEtapa1Seeder::class,
            ProveedorSeeder::class,
        ]);

        if (! app()->isProduction() && ! User::query()->where('email', 'test@example.com')->exists()) {
            User::factory()->create([
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);
        }
    }
}

<?php

namespace Database\Seeders;

use App\Models\TasaInteres;
use Illuminate\Database\Seeder;

class TasaInteresSeeder extends Seeder
{
    public function run(): void
    {
        $nombrePlan = 'Financiamiento Optimus (1.7% mes 1-12 · 1.5% desde mes 13)';

        TasaInteres::firstOrCreate(
            ['nombre' => $nombrePlan],
            [
                'descripcion' => 'Tasa fija 1.70% mensual sobre el monto financiado durante los primeros 12 meses y 1.50% mensual a partir del mes 13.',
                'tasa_anual' => 20.40,
                'tasa_nominal_anual' => 20.40,
                'tasa_efectiva_anual' => 22.42,
                'tasa_mensual' => 1.7000,
                'tasa_mensual_desde_mes_13' => 1.5000,
                'tasa_mora' => 5.00,
                'plazo_minimo_meses' => 1,
                'plazo_maximo_meses' => 60,
                'activo' => true,
            ],
        );
    }
}

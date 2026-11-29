<?php

namespace Database\Seeders;

use App\Models\FuenteVenta;
use Illuminate\Database\Seeder;

class FuenteVentaSeeder extends Seeder
{
    public function run(): void
    {
        $fuentes = [
            ['nombre' => 'Patio', 'descripcion' => 'Cliente acudió directamente al concesionario'],
            ['nombre' => 'Marketplace', 'descripcion' => 'Facebook Marketplace'],
            ['nombre' => 'Pauta de Instagram', 'descripcion' => 'Campaña pagada en Instagram'],
            ['nombre' => 'Pauta de Facebook', 'descripcion' => 'Campaña pagada en Facebook'],
            ['nombre' => 'Referido', 'descripcion' => 'Recomendación de cliente o contacto'],
            ['nombre' => 'Web / Redes Orgánicas', 'descripcion' => 'Sitio web o redes sociales sin pauta'],
            ['nombre' => 'Otro', 'descripcion' => 'Otro canal comercial'],
        ];

        foreach ($fuentes as $fuente) {
            FuenteVenta::firstOrCreate(
                ['nombre' => $fuente['nombre']],
                [
                    'descripcion' => $fuente['descripcion'],
                    'activo' => true,
                ],
            );
        }
    }
}

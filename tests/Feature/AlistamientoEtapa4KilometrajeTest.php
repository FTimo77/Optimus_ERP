<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Patio;
use App\Models\User;
use App\Models\Vehiculo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AlistamientoEtapa4KilometrajeTest extends TestCase
{
    use RefreshDatabase;

    public function test_etapa_4_valida_y_actualiza_kilometraje_y_registra_kardex(): void
    {
        $rolAlistamiento = Role::firstOrCreate(['name' => 'Alistamiento']);
        $usuario = User::factory()->create(['name' => 'Técnico Alistamiento']);
        $usuario->assignRole($rolAlistamiento);

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Chevrolet', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Automóvil', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Colombia', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Gris', 'created_at' => now(), 'updated_at' => now()]);
        $idCombustible = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTransmision = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);
        $idEnAlistamiento = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'En Alistamiento', 'created_at' => now(), 'updated_at' => now()]);
        $patio = Patio::create(['nombre' => 'Patio Norte']);

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => 'PBC5678',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idCombustible,
            'id_transmision' => $idTransmision,
            'id_estado' => $idEnAlistamiento,
            'modelo' => 'Onix',
            'anio' => 2023,
            'motor' => 'MTR5678',
            'chasis' => 'CHS5678',
            'cilindraje' => '1200',
            'kilometraje' => 45000,
            'costo_adquisicion' => 12000,
        ]);

        AlistamientoVehiculo::create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'placa_referencia' => $vehiculo->id_vehiculo,
            'estado' => 'en_proceso',
        ]);

        // 1. Rechaza kilometraje menor al previo registrado
        $this->actingAs($usuario)
            ->post(route('alistamiento.finalizar', $vehiculo->id_vehiculo), [
                'id_patio' => $patio->id_patio,
                'kilometraje' => 44000,
            ])
            ->assertSessionHasErrors('kilometraje');

        $this->assertSame(45000, (int) $vehiculo->fresh()->kilometraje);

        // 2. Acepta kilometraje actualizado y registra patio + kilometraje en BD y Kardex
        $this->actingAs($usuario)
            ->post(route('alistamiento.finalizar', $vehiculo->id_vehiculo), [
                'id_patio' => $patio->id_patio,
                'kilometraje' => 45250,
                'observaciones' => 'Listo para exhibición',
            ])
            ->assertSessionHasNoErrors();

        $vehiculo->refresh();
        $this->assertSame($patio->id_patio, (int) $vehiculo->id_patio);
        $this->assertSame(45250, (int) $vehiculo->kilometraje);
        $this->assertSame('Disponible', $vehiculo->estado?->nombre);

        $movimiento = Movimientos_vehiculo::query()
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->latest('id_movimiento')
            ->first();

        $this->assertNotNull($movimiento);
        $this->assertStringContainsString('Etapa 4 finalizada: vehículo asignado a patio Patio Norte con kilometraje verificado de 45.250 km.', (string) $movimiento->descripcion);
    }
}

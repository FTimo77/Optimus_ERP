<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Pais;
use App\Models\Servicio;
use App\Models\TipoVehiculo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogoRapidoVehiculoTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_create_clase_color_and_pais_without_duplicates(): void
    {
        $user = User::factory()->create();

        // 1. Crear color nuevo
        $res1 = $this->actingAs($user)
            ->postJson(route('vehiculos.catalogos.rapido'), [
                'tipo' => 'color',
                'nombre' => 'verde esmeralda',
            ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('creado', true)
            ->assertJsonPath('item.nombre', 'Verde Esmeralda');

        $colorId = $res1->json('item.id_color');
        $this->assertNotNull($colorId);

        // 2. Reenviar con diferente capitalización -> no duplica
        $this->actingAs($user)
            ->postJson(route('vehiculos.catalogos.rapido'), [
                'tipo' => 'color',
                'nombre' => 'VERDE ESMERALDA',
            ])
            ->assertOk()
            ->assertJsonPath('creado', false)
            ->assertJsonPath('item.id_color', $colorId);

        $this->assertSame(1, Color_vehiculo::query()->count());

        // 3. Crear clase y país nuevos
        $this->actingAs($user)
            ->postJson(route('vehiculos.catalogos.rapido'), [
                'tipo' => 'clase',
                'nombre' => 'crossover',
            ])
            ->assertCreated()
            ->assertJsonPath('item.nombre', 'Crossover');

        $this->actingAs($user)
            ->postJson(route('vehiculos.catalogos.rapido'), [
                'tipo' => 'pais',
                'nombre' => 'tailandia',
            ])
            ->assertCreated()
            ->assertJsonPath('item.nombre', 'Tailandia');

        $this->assertSame(1, Clase_Vehiculo::query()->where('nombre', 'Crossover')->count());
        $this->assertSame(1, Pais::query()->where('nombre', 'Tailandia')->count());

        // 4. Crear marca, tipo_vehiculo y tipo_servicio nuevos (sin duplicar por mayúsculas/minúsculas)
        $resMarca = $this->actingAs($user)
            ->postJson(route('vehiculos.catalogos.rapido'), [
                'tipo' => 'marca',
                'nombre' => 'chery motors',
            ])
            ->assertCreated()
            ->assertJsonPath('item.nombre', 'Chery Motors');

        $this->actingAs($user)
            ->postJson(route('vehiculos.catalogos.rapido'), [
                'tipo' => 'marca',
                'nombre' => 'CHERY MOTORS',
            ])
            ->assertOk()
            ->assertJsonPath('creado', false)
            ->assertJsonPath('item.id_marca', $resMarca->json('item.id_marca'));

        $this->actingAs($user)
            ->postJson(route('vehiculos.catalogos.rapido'), [
                'tipo' => 'tipo_vehiculo',
                'nombre' => 'furgoneta',
            ])
            ->assertCreated()
            ->assertJsonPath('item.nombre', 'FURGONETA');

        $this->actingAs($user)
            ->postJson(route('vehiculos.catalogos.rapido'), [
                'tipo' => 'tipo_servicio',
                'nombre' => 'uso diplomatico',
            ])
            ->assertCreated()
            ->assertJsonPath('item.nombre', 'USO DIPLOMATICO');

        $this->assertSame(1, Marca_vehiculo::query()->where('nombre', 'Chery Motors')->count());
        $this->assertSame(1, TipoVehiculo::query()->where('nombre', 'FURGONETA')->count());
        $this->assertSame(1, Servicio::query()->where('nombre', 'USO DIPLOMATICO')->count());
    }

    public function test_invalid_tipo_returns_validation_error(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('vehiculos.catalogos.rapido'), [
                'tipo' => 'invalido',
                'nombre' => 'Algo',
            ])
            ->assertUnprocessable();
    }
}

<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Tipo_combustible;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ParticularAlistamientoFlujoTest extends TestCase
{
    use RefreshDatabase;

    public function test_vehiculo_particular_pasa_por_alistamiento_sin_conductor_y_habilita_venta_al_definir_patio(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $conductor = User::factory()->create();
        $conductor->assignRole('Conductor');

        $vendedor = User::factory()->create();
        $vendedor->assignRole('Vendedor');

        $jefePatio = User::factory()->create();
        $jefePatio->assignRole('Jefe de Patio');

        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'Kia']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']);
        $pais = Pais::firstOrCreate(['nombre' => 'Corea']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'Plata']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Manual']);
        $patioAlistamiento = Patio::firstOrCreate(['nombre' => 'Alistamiento']);
        $patioSur = Patio::firstOrCreate(['nombre' => 'Patio Sur']);
        $estadoAlistamiento = Estado_vehiculo::firstOrCreate(['nombre' => 'En Alistamiento']);

        $vehiculo = Vehiculo::query()->create([
            'id_vehiculo' => 'PBA6001',
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_patio' => $patioAlistamiento->id_patio,
            'id_estado' => $estadoAlistamiento->id_estado,
            'metodo_ingreso' => 'particular',
            'modelo' => 'Sportage',
            'anio' => 2021,
            'motor' => 'MOT6001',
            'chasis' => 'CHA6001',
            'cilindraje' => 2000,
            'kilometraje' => 45000,
            'costo_adquisicion' => 17000,
            'precio_venta' => 20500,
        ]);

        $orden = AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'placa_referencia' => $vehiculo->id_vehiculo,
            'estado' => 'pendiente',
            'conductor_user_id' => null,
            'checklist_verificacion' => [],
        ]);

        // 1) Mientras está En Alistamiento, el Vendedor NO lo ve en su catálogo vendible
        $this->actingAs($vendedor)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('vehiculos', 0));

        // 2) No se permite asignar Conductor a un vehículo de categoría Particular
        $this->actingAs($alistador)
            ->post(route('alistamiento.asignar-conductor', $orden->id_alistamiento), [
                'conductor_user_id' => $conductor->id,
                'prioridad' => 'alta',
            ])
            ->assertStatus(409);

        // 3) Alistamiento define el Patio Sur y finaliza alistamiento
        $this->actingAs($alistador)
            ->post(route('alistamiento.finalizar', $vehiculo->id_vehiculo), [
                'id_patio' => $patioSur->id_patio,
                'observaciones' => 'Lavado y pulido completado',
            ])
            ->assertRedirect();

        $vehiculo->refresh();
        $this->assertSame($patioSur->id_patio, $vehiculo->id_patio);
        $this->assertSame('Disponible', $vehiculo->estado->nombre);

        // 4) Ahora el Vendedor SÍ lo ve en su catálogo vendible y recibió notificación
        $this->actingAs($vendedor)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('vehiculos', 1)
                ->where('vehiculos.0.id_vehiculo', 'PBA6001')
            );

        $this->assertGreaterThanOrEqual(1, $vendedor->unreadNotifications()->count());
        $this->assertGreaterThanOrEqual(1, $jefePatio->unreadNotifications()->count());
    }
}

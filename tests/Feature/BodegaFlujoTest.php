<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\BodegaElemento;
use App\Models\BodegaKardex;
use App\Models\BodegaSolicitudRecepcion;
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

class BodegaFlujoTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoPrueba(string $placa = 'PBA7777'): Vehiculo
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'Chevrolet']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'Automóvil']);
        $pais = Pais::firstOrCreate(['nombre' => 'Ecuador']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'Gris']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Manual']);
        $patio = Patio::firstOrCreate(['nombre' => 'Alistamiento']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'En Alistamiento']);

        return Vehiculo::query()->create([
            'id_vehiculo' => $placa,
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'Onix',
            'anio' => 2023,
            'motor' => 'MOT'.$placa,
            'chasis' => 'CHA'.$placa,
            'cilindraje' => 1200,
            'kilometraje' => 15000,
            'costo_adquisicion' => 12000,
            'precio_venta' => 14500,
        ]);
    }

    public function test_control_acceso_bodega_por_rol(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $bodeguero = User::factory()->create();
        $bodeguero->assignRole('Bodega');

        $vendedor = User::factory()->create();
        $vendedor->assignRole('Vendedor');

        $this->actingAs($bodeguero)
            ->get(route('bodega.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Bodega/Index'));

        $this->actingAs($vendedor)
            ->get(route('bodega.index'))
            ->assertForbidden();
    }

    public function test_flujo_completo_conductor_genera_solicitud_y_bodega_recibe_y_despacha_con_kardex(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $conductor = User::factory()->create();
        $conductor->assignRole('Conductor');

        $bodeguero = User::factory()->create();
        $bodeguero->assignRole('Bodega');

        $vehiculo = $this->crearVehiculoPrueba('PBA8888');

        $orden = AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'placa_referencia' => $vehiculo->id_vehiculo,
            'estado' => 'en_traslado',
            'prioridad' => 'alta',
            'conductor_user_id' => $conductor->id,
            'checklist_verificacion' => [],
        ]);

        // 1) El conductor entrega marcando Gata y Llave de ruedas presentes (sin tapacubos ni llanta)
        $this->actingAs($conductor)->post(
            route('conductor.recibir-y-entregar', $orden->id_alistamiento),
            [
                'checklist_sencillo' => [
                    'gata' => 'presente',
                    'llave_ruedas' => 'presente',
                    'tapacubos' => 'no_aplica',
                    'estado_llanta_emergencia' => 'no_tiene',
                    'todo_electrico_ok' => true,
                    'todo_mecanico_ok' => true,
                ],
                'checklist_documentacion' => [
                    'tiene_matricula' => true,
                    'tiene_rtv' => true,
                    'tiene_llaves' => true,
                    'cantidad_llaves_recibidas' => 2,
                ],
                'observaciones' => 'Herramientas en buen estado en cajuela',
                'entregar_a_alistamiento' => true,
            ],
        )->assertRedirect();

        $solicitud = BodegaSolicitudRecepcion::query()
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->first();

        $this->assertNotNull($solicitud);
        $this->assertSame('pendiente', $solicitud->estado);
        $nombresReportados = collect($solicitud->items_reportados)->pluck('nombre')->all();
        $this->assertSame(['Gata', 'Llave de ruedas'], $nombresReportados);

        // 2) Bodega confirma recepción de los 2 ítems
        $this->actingAs($bodeguero)->post(
            route('bodega.solicitudes.recibir', $solicitud->id),
            [
                'items' => [
                    [
                        'recibido' => true,
                        'nombre' => 'Gata',
                        'categoria' => 'Herramienta Vehicular',
                        'cantidad' => 1,
                        'estado_fisico' => 'Bueno',
                        'ubicacion_bodega' => 'Estante A-1',
                    ],
                    [
                        'recibido' => true,
                        'nombre' => 'Llave de ruedas',
                        'categoria' => 'Herramienta Vehicular',
                        'cantidad' => 1,
                        'estado_fisico' => 'Regular',
                        'ubicacion_bodega' => 'Estante A-1',
                    ],
                ],
                'observaciones_bodega' => 'Recibido conforme',
            ],
        )->assertRedirect();

        $solicitud->refresh();
        $this->assertSame('recibido_completo', $solicitud->estado);
        $this->assertSame($bodeguero->id, $solicitud->bodeguero_user_id);

        $elementos = BodegaElemento::query()->where('id_vehiculo', $vehiculo->id_vehiculo)->get();
        $this->assertCount(2, $elementos);
        $this->assertTrue($elementos->every(fn (BodegaElemento $e): bool => $e->en_custodia));

        $kardexIngresos = BodegaKardex::query()
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->where('tipo_movimiento', 'Ingreso por Recepción')
            ->get();
        $this->assertCount(2, $kardexIngresos);

        // 3) Bodega registra un ingreso manual (Extintor)
        $this->actingAs($bodeguero)->post(
            route('bodega.elementos.store'),
            [
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'nombre' => 'Extintor',
                'cantidad' => 1,
                'estado_fisico' => 'Bueno',
                'ubicacion_bodega' => 'Estante B-2',
            ],
        )->assertRedirect();

        $extintor = BodegaElemento::query()
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->where('nombre', 'Extintor')
            ->firstOrFail();

        // 4) Bodega despacha la Gata de vuelta al vehículo
        $gata = $elementos->firstWhere('nombre', 'Gata');
        $this->actingAs($bodeguero)->post(
            route('bodega.elementos.despachar', $gata->id),
            ['motivo' => 'Entrega al cliente'],
        )->assertRedirect();

        $this->assertFalse($gata->fresh()->en_custodia);
        $this->assertTrue($extintor->fresh()->en_custodia);

        $kardexDespacho = BodegaKardex::query()
            ->where('bodega_elemento_id', $gata->id)
            ->where('tipo_movimiento', 'Asignación a Vehículo / Despacho')
            ->first();

        $this->assertNotNull($kardexDespacho);
        $this->assertSame(1, $kardexDespacho->stock_anterior);
        $this->assertSame(0, $kardexDespacho->stock_nuevo);
    }
}

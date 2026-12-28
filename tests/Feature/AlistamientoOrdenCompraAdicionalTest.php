<?php

namespace Tests\Feature;

use App\Models\Movimientos_vehiculo;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AlistamientoOrdenCompraAdicionalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_alistamiento_puede_crear_orden_de_compra_adicional_con_repuestos_y_accesorios(): void
    {
        $usuario = User::factory()->create(['name' => 'Jefe Alistamiento']);
        $usuario->assignRole('Alistamiento');

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Ford', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Camioneta', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'EEUU', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Azul', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Diésel', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Automática', 'created_at' => now(), 'updated_at' => now()]);
        $idEstado = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'En Alistamiento', 'created_at' => now(), 'updated_at' => now()]);

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => 'PBA6677',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstado,
            'modelo' => 'Ranger',
            'anio' => 2023,
            'motor' => 'MTR6677',
            'chasis' => 'CHS6677',
            'cilindraje' => '2000',
            'costo_adquisicion' => 28000,
        ]);

        // 1. Rechaza si no hay repuestos ni accesorios
        $this->actingAs($usuario)
            ->post(route('alistamiento.ordenes-compra.store'), [
                'vehiculo_id' => $vehiculo->id_vehiculo,
                'repuestos' => [],
                'accesorios' => [],
            ])
            ->assertSessionHasErrors('repuestos');

        // 2. Crea orden adicional con 1 repuesto y 1 accesorio
        $this->actingAs($usuario)
            ->post(route('alistamiento.ordenes-compra.store'), [
                'vehiculo_id' => $vehiculo->id_vehiculo,
                'repuestos' => [
                    ['nombre' => 'Faro delantero derecho', 'cantidad' => 1, 'observacion' => 'Trizado en prueba'],
                ],
                'accesorios' => [
                    ['nombre' => 'Estribos laterales', 'cantidad' => 2, 'observacion' => ''],
                ],
                'observacion_general' => 'Detectado en Etapa 2',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $solicitudes = SolicitudCompraAlistamiento::query()
            ->where('id_vehiculo', 'PBA6677')
            ->where('origen', 'Alistamiento - Orden adicional')
            ->get();

        $this->assertCount(2, $solicitudes);
        foreach ($solicitudes as $sol) {
            $this->assertSame(SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA, $sol->categoria_solicitud);
            $this->assertSame('PBA6677', $sol->placa_referencia);
            $this->assertSame('Ford Ranger 2023', $sol->vehiculo_descripcion);
            $this->assertSame('pendiente', $sol->estado);
        }

        $mov = Movimientos_vehiculo::query()
            ->where('id_vehiculo', 'PBA6677')
            ->latest('id_movimiento')
            ->first();
        $this->assertNotNull($mov);
        $this->assertStringContainsString('Orden de compra adicional creada desde Alistamiento (1 repuesto(s) / 1 accesorio(s)) para vehículo PBA6677', (string) $mov->descripcion);
    }
}

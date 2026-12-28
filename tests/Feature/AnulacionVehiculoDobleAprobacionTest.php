<?php

namespace Tests\Feature;

use App\Models\Movimientos_vehiculo;
use App\Models\SolicitudAnulacionVehiculo;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AnulacionVehiculoDobleAprobacionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_doble_aprobacion_secuencial_inactiva_vehiculo_y_lo_oculta_de_inventario(): void
    {
        $solicitante = User::factory()->create(['name' => 'Asesor Solicitud']);
        $solicitante->assignRole('Administracion');

        $contabilidad = User::factory()->create(['name' => 'Jefe Contabilidad']);
        $contabilidad->assignRole('Contabilidad');

        $admin = User::factory()->create(['name' => 'Super Admin']);
        $admin->assignRole('Administrador');

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Toyota', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Automóvil', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Japón', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Blanco', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);
        $idDisponible = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Disponible', 'created_at' => now(), 'updated_at' => now()]);

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => 'PBA9901',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idDisponible,
            'modelo' => 'Corolla',
            'anio' => 2022,
            'motor' => 'M9901',
            'chasis' => 'C9901',
            'cilindraje' => '1800',
            'costo_adquisicion' => 20000,
        ]);

        // 1. Solicitar anulación -> queda en pendiente_contabilidad, vehículo sigue Disponible
        $this->actingAs($solicitante)
            ->post(route('vehiculos.anulacion.solicitar', $vehiculo->id_vehiculo), [
                'motivo' => 'Registro duplicado por error de digitación',
            ])
            ->assertSessionHasNoErrors();

        $solicitud = SolicitudAnulacionVehiculo::where('id_vehiculo', 'PBA9901')->firstOrFail();
        $this->assertSame('pendiente_contabilidad', $solicitud->estado);
        $vehiculo->refresh();
        $this->assertSame('Disponible', $vehiculo->estado->nombre);

        // 2. Administrador NO puede aprobar antes de Contabilidad
        $this->actingAs($admin)
            ->post(route('vehiculos.anulacion.aprobar-admin', $solicitud->id))
            ->assertSessionHasErrors('solicitud');

        $solicitud->refresh();
        $this->assertSame('pendiente_contabilidad', $solicitud->estado);

        // 3. Contabilidad aprueba -> pasa a pendiente_admin, vehículo aún sigue Disponible
        $this->actingAs($contabilidad)
            ->post(route('vehiculos.anulacion.aprobar-contabilidad', $solicitud->id))
            ->assertSessionHasNoErrors();

        $solicitud->refresh();
        $vehiculo->refresh();
        $this->assertSame('pendiente_admin', $solicitud->estado);
        $this->assertSame($contabilidad->id, $solicitud->aprobado_contabilidad_user_id);
        $this->assertNotNull($solicitud->aprobado_contabilidad_at);
        $this->assertSame('Disponible', $vehiculo->estado->nombre);

        // En Inventario aparece con solicitud_anulacion_activa en pendiente_admin
        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $vehiculos = collect($page->toArray()['props']['vehiculos']);
                $auto = $vehiculos->firstWhere('id_vehiculo', 'PBA9901');
                $this->assertNotNull($auto);
                $this->assertSame('pendiente_admin', $auto['solicitud_anulacion_activa']['estado']);
            });

        // 4. Administrador aprueba -> pasa a aprobada, vehículo pasa a Inactivo y desaparece del Inventario
        $this->actingAs($admin)
            ->post(route('vehiculos.anulacion.aprobar-admin', $solicitud->id))
            ->assertSessionHasNoErrors();

        $solicitud->refresh();
        $vehiculo->refresh();
        $this->assertSame('aprobada', $solicitud->estado);
        $this->assertSame($admin->id, $solicitud->aprobado_admin_user_id);
        $this->assertSame('Inactivo', $vehiculo->estado->nombre);

        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $vehiculos = collect($page->toArray()['props']['vehiculos']);
                $this->assertNull($vehiculos->firstWhere('id_vehiculo', 'PBA9901'));
            });

        // Se conserva en BD y con constancia en Kardex
        $this->assertNotNull(Vehiculo::find('PBA9901'));
        $this->assertGreaterThanOrEqual(
            3,
            Movimientos_vehiculo::where('id_vehiculo', 'PBA9901')->count(),
        );
    }

    public function test_rechazo_de_anulacion_mantiene_vehiculo_activo(): void
    {
        $contabilidad = User::factory()->create(['name' => 'Contabilidad']);
        $contabilidad->assignRole('Contabilidad');

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Kia', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'SUV', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Corea', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Negro', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);
        $idDisponible = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Disponible', 'created_at' => now(), 'updated_at' => now()]);

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => 'PBA9902',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idDisponible,
            'modelo' => 'Seltos',
            'anio' => 2023,
            'motor' => 'M9902',
            'chasis' => 'C9902',
            'cilindraje' => '1600',
            'costo_adquisicion' => 22000,
        ]);

        $solicitud = SolicitudAnulacionVehiculo::create([
            'id_vehiculo' => 'PBA9902',
            'solicitado_por_user_id' => $contabilidad->id,
            'motivo' => 'Verificación contable',
            'estado' => SolicitudAnulacionVehiculo::ESTADO_PENDIENTE_CONTABILIDAD,
        ]);

        $this->actingAs($contabilidad)
            ->post(route('vehiculos.anulacion.rechazar', $solicitud->id), [
                'observacion_rechazo' => 'Vehículo válido, no procede anulación.',
            ])
            ->assertSessionHasNoErrors();

        $solicitud->refresh();
        $vehiculo->refresh();
        $this->assertSame('rechazada', $solicitud->estado);
        $this->assertSame('Disponible', $vehiculo->estado->nombre);
    }
}

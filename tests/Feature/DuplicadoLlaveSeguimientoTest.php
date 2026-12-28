<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DuplicadoLlaveSeguimientoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_tres_escenarios_duplicado_llave_y_confirmacion_posterior_en_inventario(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Llaves']);
        $admin->assignRole('Administrador');

        // 1. Verificar lógica pura del resolver en los 3 escenarios
        $caso1 = AlistamientoVehiculo::resolverEstadoDuplicadoLlave([
            'recibio_duplicado' => true,
            'cantidad_llaves_recibidas' => 3,
        ]);
        $this->assertSame(3, $caso1['cantidad_llaves']);
        $this->assertTrue($caso1['recibio_duplicado']);
        $this->assertTrue($caso1['tiene_segunda_llave']);
        $this->assertSame('recibido', $caso1['estado_duplicado_llave']);

        $caso2 = AlistamientoVehiculo::resolverEstadoDuplicadoLlave([
            'recibio_duplicado' => false,
            'tiene_segunda_llave' => true,
        ]);
        $this->assertSame(1, $caso2['cantidad_llaves']);
        $this->assertFalse($caso2['recibio_duplicado']);
        $this->assertTrue($caso2['tiene_segunda_llave']);
        $this->assertSame('pendiente_seguimiento', $caso2['estado_duplicado_llave']);

        $caso3 = AlistamientoVehiculo::resolverEstadoDuplicadoLlave([
            'recibio_duplicado' => false,
            'tiene_segunda_llave' => false,
        ]);
        $this->assertSame(1, $caso3['cantidad_llaves']);
        $this->assertFalse($caso3['recibio_duplicado']);
        $this->assertFalse($caso3['tiene_segunda_llave']);
        $this->assertSame('sin_duplicado', $caso3['estado_duplicado_llave']);

        // 2. Crear vehículo con duplicado pendiente de seguimiento y verificar en Inventario
        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Honda', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Automóvil', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Japón', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Negro', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Automática', 'created_at' => now(), 'updated_at' => now()]);
        $idEstado = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Disponible', 'created_at' => now(), 'updated_at' => now()]);

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => 'PBA3344',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstado,
            'metodo_ingreso' => 'particular',
            'modelo' => 'Civic',
            'anio' => 2021,
            'motor' => 'MTR3344',
            'chasis' => 'CHS3344',
            'cilindraje' => '2000',
            'costo_adquisicion' => 17000,
        ]);

        $validacion = ValidacionDocumento::create([
            'placa' => 'PBA3344',
            'categoria_ingreso' => 'particular',
            'estado_revision' => 'aprobada',
            'ruta_documento' => 'validacion-documentos/test.pdf',
            'mime_type' => 'application/pdf',
            'subido_por' => $admin->id,
            'datos_ingreso' => [],
            'datos_documento' => [],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
        ]);

        // Guardar checklist del vendedor indicando que NO recibió duplicado pero SÍ tiene 2da llave pendiente
        $this->withoutExceptionHandling()
            ->actingAs($admin)
            ->post(route('validacion-documentos.checklist-recepcion.store', $validacion->id), [
                'checklist_sencillo' => [
                    'gata' => 'presente',
                    'llave_ruedas' => 'presente',
                    'palancas' => 'no_aplica',
                    'tapacubos' => 'presente',
                    'estado_llanta_emergencia' => 'buen_estado',
                    'todo_electrico_ok' => true,
                    'todo_mecanico_ok' => true,
                ],
                'checklist_documentacion' => [
                    'tiene_matricula' => true,
                    'tiene_rtv' => false,
                    'recibio_duplicado' => false,
                    'tiene_segunda_llave' => true,
                ],
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $v = collect($page->toArray()['props']['vehiculos'])->firstWhere('id_vehiculo', 'PBA3344');
                $this->assertNotNull($v);
                $this->assertSame(1, $v['cantidad_llaves']);
                $this->assertSame('pendiente_seguimiento', $v['estado_duplicado_llave']);
                $this->assertTrue($v['alerta_duplicado_llave']);
                $this->assertTrue($v['llaves_pendiente_recibir']);
                $this->assertSame('Admin Llaves', $v['llaves_poseedor_nombre']);
            });

        // 3. Confirmar recepción posterior del duplicado de llave
        $this->actingAs($admin)
            ->post(route('vehiculos.confirmar-duplicado-llave', $vehiculo->id_vehiculo))
            ->assertSessionHasNoErrors();

        $vehiculo->refresh();
        $this->assertTrue($vehiculo->recibio_duplicado);
        $this->assertSame('recibido', $vehiculo->estado_duplicado_llave);
        $this->assertSame(2, (int) $vehiculo->cantidad_llaves_fisicas);

        $mov = Movimientos_vehiculo::query()
            ->where('id_vehiculo', 'PBA3344')
            ->latest('id_movimiento')
            ->first();
        $this->assertNotNull($mov);
        $this->assertStringContainsString('Duplicado de llave (2da llave) recibido y confirmado', (string) $mov->descripcion);
    }
}

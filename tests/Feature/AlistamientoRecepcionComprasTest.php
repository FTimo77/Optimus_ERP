<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_combustible;
use App\Models\TipoVehiculo;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AlistamientoRecepcionComprasTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoEnAlistamiento(string $placa, string $tipoVehiculoNombre, string $claseNombre): array
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'TOYOTA']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => $claseNombre]);
        $tipoVehiculo = TipoVehiculo::firstOrCreate(['nombre' => $tipoVehiculoNombre]);
        $pais = Pais::firstOrCreate(['nombre' => 'JAPON']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'BLANCO']);
        $combustible = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $transmision = Transmision::firstOrCreate(['nombre' => 'Manual']);
        $patio = Patio::firstOrCreate(['nombre' => 'Matriz']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'En Alistamiento']);

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => $placa,
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_tipo_vehiculo' => $tipoVehiculo->id_tipo_vehiculo,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $combustible->id_tipo_combustible,
            'id_transmision' => $transmision->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'HILUX',
            'anio' => 2024,
            'motor' => 'MOT'.$placa,
            'chasis' => 'CHS'.$placa,
            'cilindraje' => '2400',
            'kilometraje' => 12000,
            'costo_adquisicion' => 25000,
        ]);

        $orden = AlistamientoVehiculo::create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'placa_referencia' => $vehiculo->id_vehiculo,
            'estado' => 'pendiente',
            'fecha_inicio' => now(),
        ]);

        return [$vehiculo, $orden];
    }

    public function test_palancas_es_condicional_para_camioneta_vs_sedan(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $this->crearVehiculoEnAlistamiento('PCAM101', 'CAMIONETA', 'CAMIONETA');
        $this->crearVehiculoEnAlistamiento('PSED202', 'SEDAN', 'AUTOMOVIL');

        $this->actingAs($alistador)
            ->get(route('alistamiento.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Alistamiento/Index')
                ->has('vehiculos', 2)
                ->where('vehiculos', function ($vehiculos): bool {
                    $porPlaca = collect($vehiculos)->keyBy('placa');

                    return $porPlaca['PCAM101']['requiere_palancas'] === true
                        && $porPlaca['PSED202']['requiere_palancas'] === false;
                }),
            );
    }

    public function test_recepcion_con_fotos_y_faltantes_genera_alerta_automatica_en_compras(): void
    {
        Storage::fake('local');
        config(['filesystems.default' => 'local']);

        $this->seed(RolesAndPermissionsSeeder::class);

        $alistador = User::factory()->create(['name' => 'Carlos Alistamiento']);
        $alistador->assignRole('Alistamiento');

        $comprasUser = User::factory()->create(['name' => 'Ana Compras']);
        $comprasUser->assignRole('Compras');

        $vendedor = User::factory()->create(['name' => 'Luis Vendedor']);
        $vendedor->assignRole('Vendedor');

        [$vehiculo, $orden] = $this->crearVehiculoEnAlistamiento('PCAM999', 'CAMIONETA', 'CAMIONETA');

        $foto1 = UploadedFile::fake()->image('golpe_puerta.jpg', 800, 600);
        $foto2 = UploadedFile::fake()->image('rayon_parachoques.png', 800, 600);

        // 1. Registrar recepción física con fotos, faltantes, llanta ausente y fallos eléctricos
        $this->actingAs($alistador)
            ->post(route('alistamiento.recepcion.store', $orden), [
                'fotos_recepcion' => [$foto1, $foto2],
                'checklist_sencillo' => [
                    'gata' => 'faltante',
                    'gata_observacion' => 'No vino en cajuela',
                    'llave_ruedas' => 'presente',
                    'palancas' => 'faltante',
                    'palancas_observacion' => 'Falta palanca de gata',
                    'tapacubos' => 'no_aplica',
                    'estado_llanta_emergencia' => 'no_tiene',
                    'llanta_emergencia_observacion' => 'Espacio vacío',
                    'todo_electrico_ok' => false,
                    'fallos_electricos' => ['Batería', 'Luces'],
                    'fallos_electricos_detalle' => 'Faro derecho quemado',
                ],
                'checklist_completo' => [
                    'items' => [
                        'revision_mecanica' => true,
                        'carroceria_pintura' => false,
                    ],
                    'repuestos_requeridos' => 'Foco H4 derecho',
                ],
                'observaciones' => 'Vehículo recibido con rayón lateral',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $ordenActualizada = $orden->fresh();
        $this->assertNotNull($ordenActualizada->fecha_recepcion_fisica);
        $this->assertCount(2, $ordenActualizada->fotos_recepcion ?? []);
        Storage::disk('local')->assertExists($ordenActualizada->fotos_recepcion[0]);

        // 2. Foto privada servida por ruta protegida
        $this->actingAs($alistador)
            ->get(route('alistamiento.fotos.ver', [$ordenActualizada->id_alistamiento, 0]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // 3. Se crean 5 solicitudes individuales en Compras (una por cada ítem faltante/novedad)
        $alertas = SolicitudCompraAlistamiento::where('id_alistamiento', $ordenActualizada->id_alistamiento)->get();
        $this->assertCount(5, $alertas);
        foreach ($alertas as $alertaItem) {
            $this->assertSame('pendiente', $alertaItem->estado);
            $this->assertCount(1, $alertaItem->items_faltantes);
        }

        // 4. Control de acceso en /compras (Vendedor 403, Compras 200 con 5 requerimientos agrupados en PCAM999)
        $this->actingAs($vendedor)
            ->get(route('compras.index'))
            ->assertForbidden();

        $this->actingAs($comprasUser)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Compras/Index')
                ->where('resumen.pendientes', 5)
                ->where('compras_pendientes_count', 5)
                ->where('vehiculos.0.placa', 'PCAM999')
                ->where('vehiculos.0.total_pendientes', 5)
                ->has('vehiculos.0.solicitudes', 5),
            );

        // 5. Compras actualiza una solicitud individual a 'comprado' -> pendientes baja de 5 a 4
        $primeraAlerta = $alertas->first();
        $this->actingAs($comprasUser)
            ->patch(route('compras.estado.update', $primeraAlerta), [
                'estado' => 'comprado',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('comprado', $primeraAlerta->fresh()->estado);

        $this->actingAs($comprasUser)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('resumen.pendientes', 4)
                ->where('resumen.saldados', 1)
                ->where('compras_pendientes_count', 4),
            );
    }
}

<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Tipo_combustible;
use App\Models\TipoContrato;
use App\Models\TipoVehiculo;
use App\Models\Transmision;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ParticularAlistamientoFlujoTest extends TestCase
{
    use RefreshDatabase;

    private function crearCatalogosBase(): array
    {
        return [
            'marca' => Marca_vehiculo::firstOrCreate(['nombre' => 'Kia']),
            'clase' => Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']),
            'pais' => Pais::firstOrCreate(['nombre' => 'Corea']),
            'color' => Color_vehiculo::firstOrCreate(['nombre' => 'Plata']),
            'comb' => Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']),
            'trans' => Transmision::firstOrCreate(['nombre' => 'Manual']),
            'tipoVeh' => TipoVehiculo::firstOrCreate(['nombre' => 'JEEP']),
            'contrato' => TipoContrato::firstOrCreate(
                ['nombre' => 'Contrato de compra y venta'],
                ['requiere_documento' => true, 'cantidad_documentos' => 1],
            ),
            'patioAlistamiento' => Patio::firstOrCreate(['nombre' => 'Alistamiento']),
            'patioSur' => Patio::firstOrCreate(['nombre' => 'Patio Sur']),
            'estadoAlistamiento' => Estado_vehiculo::firstOrCreate(['nombre' => 'En Alistamiento']),
        ];
    }

    public function test_vehiculo_particular_entra_a_asignacion_conductor_y_permite_omitir_si_ya_en_concesionario(): void
    {
        $disk = config('filesystems.default', 'local');
        Storage::fake($disk);
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $conductor = User::factory()->create();
        $conductor->assignRole('Conductor');

        $vendedor = User::factory()->create();
        $vendedor->assignRole('Vendedor');

        $jefePatio = User::factory()->create();
        $jefePatio->assignRole('Jefe de Patio');

        $cat = $this->crearCatalogosBase();
        Storage::disk($disk)->put('validacion-documentos/pba6001.jpg', 'contenido');

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'PBA6001',
            'categoria_ingreso' => 'particular',
            'forma_pago' => 'contado',
            'ruta_documento' => 'validacion-documentos/pba6001.jpg',
            'estado_revision' => 'pendiente_comprobante',
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'PBA6001'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => [
                'id_vehiculo' => 'PBA6001',
                'id_marca' => $cat['marca']->id_marca,
                'id_clase' => $cat['clase']->id_clase,
                'id_pais' => $cat['pais']->id_pais,
                'id_color' => $cat['color']->id_color,
                'id_tipo_combustible' => $cat['comb']->id_tipo_combustible,
                'id_transmision' => $cat['trans']->id_transmision,
                'id_tipo_vehiculo' => $cat['tipoVeh']->id_tipo_vehiculo,
                'id_tipo_contrato' => $cat['contrato']->id_tipo_contrato,
                'modelo' => 'Sportage',
                'anio' => 2021,
                'motor' => 'MOT6001',
                'chasis' => 'CHA6001',
                'cilindraje' => '2000',
                'kilometraje' => 45000,
                'costo_adquisicion' => 17000,
                'precio_venta' => 20500,
            ],
        ]);

        // Al registrar pago en Particular, entra a Alistamiento en estado listo_para_retirar
        $this->actingAs($admin)
            ->post(route('validacion-documentos.pago.store', $validacion), [
                'forma_pago' => 'contado',
                'documento_comprobante' => UploadedFile::fake()->image('pago.jpg'),
                'monto' => 17000,
                'fecha_pago' => '2026-12-15',
            ])
            ->assertSessionHasNoErrors();

        $vehiculo = Vehiculo::query()->findOrFail('PBA6001');
        $orden = AlistamientoVehiculo::query()->where('id_vehiculo', 'PBA6001')->firstOrFail();

        $this->assertSame('listo_para_retirar', $orden->estado);
        $this->assertFalse($orden->ya_en_concesionario);
        $this->assertFalse($vehiculo->ya_en_concesionario);

        // 1) Mientras está En Alistamiento, el Vendedor NO lo ve en su catálogo vendible
        $this->actingAs($vendedor)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('vehiculos', 0));

        // 2) En Particular, si no marca ya_en_concesionario exige conductor_user_id
        $this->actingAs($alistador)
            ->post(route('alistamiento.asignar-conductor', $orden->id_alistamiento), [
                'ya_en_concesionario' => false,
                'prioridad' => 'alta',
            ])
            ->assertSessionHasErrors('conductor_user_id');

        // 3) Al marcar ya_en_concesionario = true sin conductor, pasa directo a Etapa 1 ('pendiente') y registra Kardex
        $this->actingAs($alistador)
            ->post(route('alistamiento.asignar-conductor', $orden->id_alistamiento), [
                'ya_en_concesionario' => true,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $orden->refresh();
        $vehiculo->refresh();

        $this->assertSame('pendiente', $orden->estado);
        $this->assertTrue($orden->ya_en_concesionario);
        $this->assertNull($orden->conductor_user_id);
        $this->assertTrue($vehiculo->ya_en_concesionario);

        $mov = Movimientos_vehiculo::query()
            ->where('id_vehiculo', 'PBA6001')
            ->latest('id_movimiento')
            ->first();
        $this->assertNotNull($mov);
        $this->assertStringContainsString('Vehículo Particular confirmado en concesionario sin asignación de conductor', $mov->descripcion);

        // 4) Alistamiento define el Patio Sur y finaliza alistamiento
        $this->actingAs($alistador)
            ->post(route('alistamiento.finalizar', $vehiculo->id_vehiculo), [
                'id_patio' => $cat['patioSur']->id_patio,
                'observaciones' => 'Lavado y pulido completado',
            ])
            ->assertRedirect();

        $vehiculo->refresh();
        $this->assertSame($cat['patioSur']->id_patio, $vehiculo->id_patio);
        $this->assertSame('Disponible', $vehiculo->estado->nombre);

        // 5) Ahora el Vendedor SÍ lo ve en su catálogo vendible y recibió notificación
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

    public function test_particular_puede_asignar_conductor_y_empresa_siempre_exige_conductor(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $conductor = User::factory()->create();
        $conductor->assignRole('Conductor');

        $cat = $this->crearCatalogosBase();

        // Particular asignando conductor
        $vehPart = Vehiculo::query()->create([
            'id_vehiculo' => 'PBA6002',
            'id_marca' => $cat['marca']->id_marca,
            'id_clase' => $cat['clase']->id_clase,
            'id_pais' => $cat['pais']->id_pais,
            'id_color' => $cat['color']->id_color,
            'id_tipo_combustible' => $cat['comb']->id_tipo_combustible,
            'id_transmision' => $cat['trans']->id_transmision,
            'id_patio' => $cat['patioAlistamiento']->id_patio,
            'id_estado' => $cat['estadoAlistamiento']->id_estado,
            'metodo_ingreso' => 'particular',
            'modelo' => 'Rio',
            'anio' => 2022,
            'motor' => 'MOT6002',
            'chasis' => 'CHA6002',
            'cilindraje' => 1400,
            'kilometraje' => 20000,
            'costo_adquisicion' => 13000,
            'precio_venta' => 15500,
        ]);

        $ordenPart = AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $vehPart->id_vehiculo,
            'placa_referencia' => $vehPart->id_vehiculo,
            'estado' => 'listo_para_retirar',
            'ya_en_concesionario' => false,
        ]);

        $this->actingAs($alistador)
            ->post(route('alistamiento.asignar-conductor', $ordenPart->id_alistamiento), [
                'ya_en_concesionario' => false,
                'conductor_user_id' => $conductor->id,
                'prioridad' => 'alta',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $ordenPart->refresh();
        $this->assertSame('pendiente_retiro', $ordenPart->estado);
        $this->assertSame($conductor->id, $ordenPart->conductor_user_id);
        $this->assertFalse($ordenPart->ya_en_concesionario);
        $this->assertGreaterThanOrEqual(1, $conductor->unreadNotifications()->count());

        // Empresa nunca puede omitir conductor aunque envíe ya_en_concesionario = true
        $vehEmp = Vehiculo::query()->create([
            'id_vehiculo' => 'EMP6003',
            'id_marca' => $cat['marca']->id_marca,
            'id_clase' => $cat['clase']->id_clase,
            'id_pais' => $cat['pais']->id_pais,
            'id_color' => $cat['color']->id_color,
            'id_tipo_combustible' => $cat['comb']->id_tipo_combustible,
            'id_transmision' => $cat['trans']->id_transmision,
            'id_patio' => $cat['patioAlistamiento']->id_patio,
            'id_estado' => $cat['estadoAlistamiento']->id_estado,
            'metodo_ingreso' => 'empresa',
            'modelo' => 'Seltos',
            'anio' => 2023,
            'motor' => 'MOT6003',
            'chasis' => 'CHA6003',
            'cilindraje' => 1600,
            'kilometraje' => 12000,
            'costo_adquisicion' => 19000,
            'precio_venta' => 22000,
        ]);

        $ordenEmp = AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $vehEmp->id_vehiculo,
            'placa_referencia' => $vehEmp->id_vehiculo,
            'estado' => 'listo_para_retirar',
            'ya_en_concesionario' => false,
        ]);

        $this->actingAs($alistador)
            ->post(route('alistamiento.asignar-conductor', $ordenEmp->id_alistamiento), [
                'ya_en_concesionario' => true,
            ])
            ->assertSessionHasErrors('conductor_user_id');
    }
}

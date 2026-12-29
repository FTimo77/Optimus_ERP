<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Proveedor;
use App\Models\TipoContrato;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EmpresaVehiculoFacturadoFlujoTest extends TestCase
{
    use RefreshDatabase;

    public function test_empresa_crea_vehiculo_no_facturado_visible_en_alistamiento_y_se_habilita_en_inventario_al_facturar(): void
    {
        Storage::fake('local');
        Storage::fake(config('filesystems.default', 'r2'));
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create(['name' => 'Admin Facturado']);
        $admin->assignRole('Administrador');

        $vendedor = User::factory()->create(['name' => 'Vendedor Facturado']);
        $vendedor->assignRole('Vendedor');

        $proveedor = Proveedor::create([
            'tipo' => 'Vehiculo',
            'ruc_cedula' => '1790099112001',
            'cedula' => '1790099112001',
            'nombre' => 'Corporación Automotriz SA',
            'correo' => 'corp@auto.ec',
            'telefono' => '0991112233',
            'direccion' => 'Av. Amazonas',
            'ruta_cedula' => '',
        ]);

        TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Toyota', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Camioneta', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Japón', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Blanco', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);

        // 1. Ingreso de vehículo Empresa -> se crea inmediatamente en vehiculos con facturado = false
        $this->actingAs($admin)
            ->post(route('vehiculos.store'), [
                'categoria_ingreso' => 'empresa',
                'id_vehiculo' => 'EMP7410',
                'id_proveedor' => $proveedor->id_proveedor,
                'id_marca' => $idMarca,
                'id_clase' => $idClase,
                'id_pais' => $idPais,
                'id_color' => $idColor,
                'id_tipo_combustible' => $idComb,
                'id_transmision' => $idTrans,
                'modelo' => 'Hilux',
                'anio' => 2024,
                'motor' => 'MTR7410',
                'chasis' => 'CHS7410',
                'cilindraje' => '2400',
                'costo_adquisicion' => 31000,
                'lugar_retiro' => 'Patio Corporativo Norte',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $vehiculo = Vehiculo::query()->find('EMP7410');
        $this->assertNotNull($vehiculo);
        $this->assertFalse($vehiculo->facturado);
        $this->assertNull($vehiculo->fecha_facturacion);
        $this->assertSame('empresa', $vehiculo->metodo_ingreso);

        $validacion = ValidacionDocumento::query()->where('placa', 'EMP7410')->firstOrFail();
        $orden = AlistamientoVehiculo::query()->where('validacion_documento_id', $validacion->id)->firstOrFail();

        // Orden de alistamiento vinculada directamente al id_vehiculo real desde el ingreso
        $this->assertSame('EMP7410', $orden->id_vehiculo);
        $this->assertSame('pendiente_validacion_documental', $orden->estado);

        // Evento inicial registrado en el Kardex
        $this->assertTrue(
            Movimientos_vehiculo::query()
                ->where('id_vehiculo', 'EMP7410')
                ->where('descripcion', 'like', '%pendiente de facturación%')
                ->exists(),
        );

        // 2. NO debe aparecer en Inventario ni para Administrador ni para Vendedor mientras facturado = false
        $this->actingAs($admin)
            ->get(route('vehiculos.inventario'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Vehiculos/Inventario')
                ->has('vehiculos', 0),
            );

        $this->actingAs($vendedor)
            ->get(route('vehiculos.inventario'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Vehiculos/Inventario')
                ->has('vehiculos', 0),
            );

        // 3. Sin subir documentos ni factura, "Confirmar Listo para Retirar" funciona desde el inicio
        $this->actingAs($admin)
            ->post(route('validacion-documentos.listo-para-retirar', $validacion))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $orden->refresh();
        $this->assertSame('listo_para_retirar', $orden->estado);
        $this->assertSame('EMP7410', $orden->id_vehiculo);

        // 4. Al aprobar y subir la factura en Documentos -> marca facturado = true y habilita en Inventario
        $validacion->update(['estado_revision' => 'pendiente_comprobante']);

        $this->actingAs($admin)
            ->post(route('validacion-documentos.factura.store', $validacion), [
                'documento_factura' => UploadedFile::fake()->create('factura-emp7410.pdf', 100, 'application/pdf'),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $vehiculo->refresh();
        $this->assertTrue($vehiculo->facturado);
        $this->assertNotNull($vehiculo->fecha_facturacion);
        $this->assertSame(1, Vehiculo::query()->whereKey('EMP7410')->count());

        $this->assertTrue(
            Movimientos_vehiculo::query()
                ->where('id_vehiculo', 'EMP7410')
                ->where('descripcion', 'like', '%Factura registrada. Vehículo marcado como facturado y habilitado en Inventario.%')
                ->exists(),
        );

        // Ahora SÍ aparece en Inventario
        $this->actingAs($admin)
            ->get(route('vehiculos.inventario'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Vehiculos/Inventario')
                ->has('vehiculos', 1)
                ->where('vehiculos.0.id_vehiculo', 'EMP7410'),
            );
    }
}

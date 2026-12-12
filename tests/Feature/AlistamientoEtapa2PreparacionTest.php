<?php

namespace Tests\Feature;

use App\Models\AlistamientoPreparacionServicio;
use App\Models\AlistamientoVehiculo;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\CostoVehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\ProveedorLavanderia;
use App\Models\ProveedorPintura;
use App\Models\RegistroPago;
use App\Models\Tipo_combustible;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AlistamientoEtapa2PreparacionTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoEnAlistamiento(string $placa): array
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'Chevrolet']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'Automóvil']);
        $pais = Pais::firstOrCreate(['nombre' => 'Ecuador']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'Plata']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Manual']);
        $patio = Patio::firstOrCreate(['nombre' => 'Alistamiento']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'En Alistamiento']);

        $vehiculo = Vehiculo::query()->create([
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
            'motor' => "MOT{$placa}",
            'chasis' => "CHA{$placa}",
            'cilindraje' => 1200,
            'kilometraje' => 22000,
            'costo_adquisicion' => 13000,
            'gastos_acumulados' => 0,
            'precio_venta' => 16500,
        ]);

        $orden = AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'placa_referencia' => $vehiculo->id_vehiculo,
            'estado' => 'pendiente',
            'fecha_inicio' => now(),
            'checklist_sencillo' => [
                'todo_electrico_ok' => false,
                'fallos_electricos' => ['Alertas tablero', 'Batería'],
                'fallos_electricos_detalle' => 'Testigo check engine encendido',
                'todo_mecanico_ok' => false,
                'fallos_mecanicos' => ['Aceite', 'Pastillas de frenos'],
                'fallos_mecanicos_detalle' => 'Pastillas delanteras gastadas',
            ],
        ]);

        return [$vehiculo, $orden];
    }

    public function test_catalogos_gestiona_proveedores_lavanderia_y_pintura_para_admin_y_administracion(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $administracion = User::factory()->create();
        $administracion->assignRole('Administracion');

        // Crear proveedor de lavandería
        $this->actingAs($administracion)
            ->post(route('admin.catalogos.store', 'proveedores_lavanderia'), [
                'nombre' => 'Lavado Premium Norte',
                'ruc_ci' => '1791234567001',
                'telefono' => '0991234567',
                'direccion' => 'Av. Galo Plaza Lasso',
                'tarifa_referencial' => 35.00,
                'activo' => true,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // Crear proveedor de pintura
        $this->actingAs($administracion)
            ->post(route('admin.catalogos.store', 'proveedores_pintura'), [
                'nombre' => 'Enderezada & Pintura El Maestro',
                'ruc_ci' => '1797654321001',
                'telefono' => '0987654321',
                'tarifa_por_pieza' => 85.00,
                'activo' => true,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('proveedores_lavanderia', [
            'nombre' => 'Lavado Premium Norte',
            'tarifa_referencial' => 35.00,
        ]);
        $this->assertDatabaseHas('proveedores_pintura', [
            'nombre' => 'Enderezada & Pintura El Maestro',
            'tarifa_por_pieza' => 85.00,
        ]);

        $this->actingAs($administracion)
            ->get(route('admin.catalogos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Catalogos/Index')
                ->has('catalogos.proveedores_lavanderia.items', 1)
                ->has('catalogos.proveedores_pintura.items', 1));
    }

    public function test_etapa2_arrastra_fallos_conductor_salda_servicios_en_privado_y_suma_a_costos_vehiculo(): void
    {
        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);

        $alistador = User::factory()->create(['name' => 'Marco Alistamiento']);
        $alistador->assignRole('Alistamiento');

        $admin = User::factory()->create(['name' => 'Admin ERP']);
        $admin->assignRole('Administrador');

        $lavanderia = ProveedorLavanderia::query()->create([
            'nombre' => 'AutoSpa Express',
            'tarifa_referencial' => 30.00,
            'activo' => true,
        ]);
        $pintura = ProveedorPintura::query()->create([
            'nombre' => 'Pintura Pro Quito',
            'tarifa_por_pieza' => 90.00,
            'activo' => true,
        ]);

        [$vehiculo] = $this->crearVehiculoEnAlistamiento('PBA8820');

        // 1. Al cargar Alistamiento, Etapa 2 arrastra automáticamente los fallos eléctricos y mecánicos del Conductor
        $this->actingAs($alistador)
            ->get(route('alistamiento.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $page->component('Alistamiento/Index')
                    ->has('proveedoresLavanderia', 1)
                    ->has('proveedoresPintura', 1);

                $auto = collect($page->toArray()['props']['vehiculos'])->firstWhere('placa', 'PBA8820');
                $this->assertNotNull($auto);
                $etapa2 = $auto['etapa2_servicios'];

                $this->assertSame('pendiente', $etapa2['lavanderia']['estado']);
                $this->assertSame('no_aplica', $etapa2['pintura']['estado']);
                $this->assertSame('pendiente', $etapa2['electronica']['estado']);
                $this->assertContains('Alertas tablero', $etapa2['electronica']['items_arrastrados_conductor']);
                $this->assertContains('Batería', $etapa2['electronica']['items_arrastrados_conductor']);
                $this->assertSame('pendiente', $etapa2['mecanica']['estado']);
                $this->assertContains('Aceite', $etapa2['mecanica']['items_arrastrados_conductor']);
                $this->assertContains('Pastillas de frenos', $etapa2['mecanica']['items_arrastrados_conductor']);
            });

        // 2. Saldar Lavandería con Factura + Comprobante privados (OCR metadata)
        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa2.saldar', $vehiculo->id_vehiculo), [
                'tipo_servicio' => 'lavanderia',
                'proveedor_lavanderia_id' => $lavanderia->id,
                'descripcion_trabajo' => 'Lavado completo interior y motor',
                'monto_final' => 35.00,
                'numero_factura' => '001-001-000801',
                'archivo_factura' => UploadedFile::fake()->create('fact_lav.pdf', 100, 'application/pdf'),
                'archivo_comprobante' => UploadedFile::fake()->image('comp_lav.jpg'),
                'fecha_comprobante' => '2026-12-09',
                'nombre_pagador' => 'OPTIMUS AUTOMOTRIZ S.A.',
                'numero_comprobante' => 'COMP-LAV-01',
                'banco_comprobante' => 'Banco Pichincha',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // 3. Saldar Pintura (2 piezas * $90 = $180)
        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa2.saldar', $vehiculo->id_vehiculo), [
                'tipo_servicio' => 'pintura',
                'proveedor_pintura_id' => $pintura->id,
                'cantidad_piezas' => 2,
                'descripcion_trabajo' => 'Guardachoque delantero y puerta copiloto',
                'monto_final' => 180.00,
                'numero_factura' => '001-002-000902',
                'archivo_factura' => UploadedFile::fake()->create('fact_pint.pdf', 100, 'application/pdf'),
                'archivo_comprobante' => UploadedFile::fake()->image('comp_pint.jpg'),
                'fecha_comprobante' => '2026-12-09',
                'numero_comprobante' => 'COMP-PINT-02',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // 4. Marcar Electrónica como resuelto internamente sin costo externo
        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa2.configurar', $vehiculo->id_vehiculo), [
                'tipo_servicio' => 'electronica',
                'estado' => 'no_aplica',
                'descripcion_trabajo' => 'Reset de testigo realizado internamente en taller',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // Verificar archivos privados y descarga protegida
        $srvLav = AlistamientoPreparacionServicio::query()
            ->where('id_vehiculo', 'PBA8820')
            ->where('tipo_servicio', 'lavanderia')
            ->firstOrFail();

        Storage::disk('local')->assertExists($srvLav->ruta_factura);
        Storage::disk('local')->assertExists($srvLav->ruta_comprobante);

        $this->actingAs($alistador)
            ->get(route('alistamiento.etapa2.archivo.ver', [$srvLav->id, 'factura']))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->actingAs($alistador)
            ->get(route('alistamiento.etapa2.archivo.ver', [$srvLav->id, 'comprobante']))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Verificar sincronización financiera: costo_adquisicion puro (13,000) + gastos_acumulados (35 + 180 = 215)
        $vehiculo->refresh();
        $this->assertEquals(13000.00, (float) $vehiculo->costo_adquisicion);
        $this->assertEquals(215.00, (float) $vehiculo->gastos_acumulados);
        $this->assertSame(2, CostoVehiculo::query()->where('id_vehiculo', 'PBA8820')->where('origen_modulo', 'Alistamiento - Etapa 2')->count());
        $this->assertSame(2, RegistroPago::query()->where('modulo_origen', 'alistamiento_etapa2')->count());
        $this->assertSame(3, Movimientos_vehiculo::query()->where('id_vehiculo', 'PBA8820')->count());

        // Abrir Pagos y Costos del vehículo: NO duplica y muestra Costo Total Real = 13,215
        $this->actingAs($admin)
            ->get(route('costos-vehiculos.show', 'PBA8820'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('CostosVehiculos/Show')
                ->where('vehiculo.costo_adquisicion', 13000)
                ->where('vehiculo.gastos_acumulados', 215)
                ->where('vehiculo.costo_total_real', 13215)
                ->has('gastos', 2));
    }
}

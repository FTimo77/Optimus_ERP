<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\CostoVehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\ProveedorAlistamiento;
use App\Models\SolicitudCompraAlistamiento;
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

class ProveedoresAlistamientoTarifarioFlujoTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoConClase(string $placa, Clase_Vehiculo $clase): Vehiculo
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'Hyundai']);
        $pais = Pais::firstOrCreate(['nombre' => 'Corea']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'Gris']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Automática']);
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
            'modelo' => 'Tucson',
            'anio' => 2024,
            'motor' => "MOT{$placa}",
            'chasis' => "CHA{$placa}",
            'cilindraje' => 2000,
            'kilometraje' => 18000,
            'costo_adquisicion' => 22000,
            'gastos_acumulados' => 0,
            'precio_venta' => 27500,
        ]);

        AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'placa_referencia' => $vehiculo->id_vehiculo,
            'estado' => 'en_proceso',
            'fecha_inicio' => now(),
        ]);

        return $vehiculo;
    }

    public function test_flujo_completo_catalogos_tarifario_etapa1_compras_y_costos(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('local');

        $admin = User::factory()->create();
        $admin->assignRole('Administracion');

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $comprador = User::factory()->create();
        $comprador->assignRole('Compras');

        $claseSedan = Clase_Vehiculo::firstOrCreate(['nombre' => 'Automóvil']);
        $claseSuv = Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']);

        // 1. Crear proveedores en Catálogos con tarifas diferenciadas por clase de vehículo
        $this->actingAs($admin)
            ->post(route('admin.catalogos.store', 'proveedores_tapiceria'), [
                'nombre' => 'Tapicería Maestro Cuero',
                'ruc_ci' => '1791112223001',
                'telefono' => '0991234567',
                'modalidad_cobro' => 'por_pieza',
                'tarifa_base' => 40.00,
                'activo' => true,
                'tarifas' => [
                    [
                        'id_clase' => $claseSedan->id_clase,
                        'modalidad_cobro' => 'por_pieza',
                        'precio_unitario' => 42.00,
                        'descripcion_item' => 'Tapizado asiento Sedán',
                    ],
                    [
                        'id_clase' => $claseSuv->id_clase,
                        'modalidad_cobro' => 'por_pieza',
                        'precio_unitario' => 55.00,
                        'descripcion_item' => 'Tapizado asiento SUV',
                    ],
                ],
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->post(route('admin.catalogos.store', 'proveedores_volantes'), [
                'nombre' => 'Volantes Pro Cuero',
                'modalidad_cobro' => 'por_orden',
                'tarifa_base' => 75.00,
                'activo' => true,
                'tarifas' => [
                    [
                        'id_clase' => $claseSuv->id_clase,
                        'modalidad_cobro' => 'por_orden',
                        'precio_unitario' => 95.00,
                        'descripcion_item' => 'Tapizado volante cuero SUV',
                    ],
                ],
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->post(route('admin.catalogos.store', 'proveedores_placas'), [
                'nombre' => 'Placas Express EC',
                'modalidad_cobro' => 'por_orden',
                'tarifa_base' => 40.00,
                'activo' => true,
                'tarifas' => [],
            ])
            ->assertRedirect();

        $this->actingAs($admin)
            ->post(route('admin.catalogos.store', 'proveedores_plasticos'), [
                'nombre' => 'Plásticos Automotrices Quito',
                'modalidad_cobro' => 'por_pieza',
                'tarifa_base' => 20.00,
                'activo' => true,
                'tarifas' => [
                    [
                        'id_clase' => $claseSuv->id_clase,
                        'modalidad_cobro' => 'por_pieza',
                        'precio_unitario' => 22.50,
                        'descripcion_item' => 'Reparación moldura plástica SUV',
                    ],
                ],
            ])
            ->assertRedirect();

        $provTap = ProveedorAlistamiento::query()->where('rubro', 'tapiceria')->firstOrFail();
        $provVol = ProveedorAlistamiento::query()->where('rubro', 'volantes')->firstOrFail();
        $provPla = ProveedorAlistamiento::query()->where('rubro', 'placas')->firstOrFail();
        $provPlas = ProveedorAlistamiento::query()->where('rubro', 'plasticos')->firstOrFail();

        $this->assertDatabaseCount('proveedor_alistamiento_tarifas', 4);

        // Verificar que Catálogos expone los 4 nuevos rubros y clasesVehiculo
        $this->actingAs($admin)
            ->get(route('admin.catalogos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Catalogos/Index')
                ->has('clasesVehiculo')
                ->has('catalogos.proveedores_tapiceria.items', 1)
                ->has('catalogos.proveedores_volantes.items', 1)
                ->has('catalogos.proveedores_placas.items', 1)
                ->has('catalogos.proveedores_plasticos.items', 1)
            );

        // 2. Registrar Etapa 1 para un SUV seleccionando los 4 proveedores
        $suv = $this->crearVehiculoConClase('PTF1001', $claseSuv);

        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa1.guardar', $suv->id_vehiculo), [
                'inspeccion' => [
                    'estado_placa' => 'mal_estado',
                    'placa_proveedor_id' => $provPla->id,
                    'placa_observacion' => 'Placa delantera doblada',
                    'requiere_tapiceria' => true,
                    'tapiceria_proveedor_id' => $provTap->id,
                    'tapiceria_cantidad_piezas' => 3,
                    'tapiceria_observacion' => 'Asiento conductor y copiloto',
                    'requiere_volante' => true,
                    'volante_proveedor_id' => $provVol->id,
                    'volante_observacion' => 'Desgaste aro superior',
                    'requiere_plasticos' => true,
                    'plasticos_proveedor_id' => $provPlas->id,
                    'plasticos_cantidad_piezas' => 2,
                    'plasticos_detalle' => 'Consola y consola puerta',
                ],
            ])
            ->assertRedirect();

        $solTap = SolicitudCompraAlistamiento::query()->where('id_vehiculo', 'PTF1001')->where('tipo_orden', 'tapiceria')->firstOrFail();
        $solVol = SolicitudCompraAlistamiento::query()->where('id_vehiculo', 'PTF1001')->where('tipo_orden', 'volante')->firstOrFail();
        $solPla = SolicitudCompraAlistamiento::query()->where('id_vehiculo', 'PTF1001')->where('tipo_orden', 'placa')->firstOrFail();
        $solPlas = SolicitudCompraAlistamiento::query()->where('id_vehiculo', 'PTF1001')->where('tipo_orden', 'plasticos')->firstOrFail();

        // Tapicería SUV: 3 piezas × $55.00 = $165.00
        $this->assertSame($provTap->id, $solTap->proveedor_alistamiento_id);
        $this->assertSame('por_pieza', $solTap->modalidad_cobro);
        $this->assertSame(3, $solTap->cantidad_piezas);
        $this->assertEquals(165.00, (float) $solTap->monto_estimado);

        // Volante SUV: Por orden = $95.00
        $this->assertSame($provVol->id, $solVol->proveedor_alistamiento_id);
        $this->assertSame('por_orden', $solVol->modalidad_cobro);
        $this->assertEquals(95.00, (float) $solVol->monto_estimado);

        // Placa: tarifa_base = $40.00
        $this->assertSame($provPla->id, $solPla->proveedor_alistamiento_id);
        $this->assertEquals(40.00, (float) $solPla->monto_estimado);

        // Plásticos SUV: 2 piezas × $22.50 = $45.00
        $this->assertSame($provPlas->id, $solPlas->proveedor_alistamiento_id);
        $this->assertSame('por_pieza', $solPlas->modalidad_cobro);
        $this->assertSame(2, $solPlas->cantidad_piezas);
        $this->assertEquals(45.00, (float) $solPlas->monto_estimado);

        // 3. Verificar que los servicios externos NO aparecen en Compras y SÍ en Alistamiento -> Servicios Externos, y liquidarlos
        $this->actingAs($comprador)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Compras/Index')
                ->has('proveedoresAlistamiento', 4)
                ->has('vehiculos', 0)
            );

        $this->actingAs($alistador)
            ->get(route('alistamiento.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Alistamiento/Index')
                ->where('resumenServicios.pendientes', 4)
                ->has('serviciosExternos', 4)
            );

        $this->actingAs($alistador)
            ->post(route('alistamiento.servicios.checklist-electrico', $solTap->id), ['todo_electrico_ok' => true])
            ->assertRedirect();

        $this->actingAs($alistador)
            ->post(route('alistamiento.servicios.completar', $solTap->id), [
                'proveedor_alistamiento_id' => $provTap->id,
                'valor_servicio' => 165.00,
                'numero_factura' => '001-005-000100',
                'archivo_factura' => UploadedFile::fake()->create('fact_tap.pdf', 100, 'application/pdf'),
                'archivo_comprobante' => UploadedFile::fake()->image('comp_tap.jpg'),
                'fecha_comprobante' => '2026-12-11',
            ])
            ->assertRedirect();

        $this->actingAs($alistador)
            ->post(route('alistamiento.servicios.checklist-electrico', $solPla->id), ['todo_electrico_ok' => true])
            ->assertRedirect();

        $this->actingAs($alistador)
            ->post(route('alistamiento.servicios.completar', $solPla->id), [
                'proveedor_alistamiento_id' => $provPla->id,
                'valor_servicio' => 40.00,
                'numero_factura' => '001-005-000101',
                'archivo_factura' => UploadedFile::fake()->create('fact_pla.pdf', 100, 'application/pdf'),
                'archivo_comprobante' => UploadedFile::fake()->image('comp_pla.jpg'),
                'fecha_comprobante' => '2026-12-11',
            ])
            ->assertRedirect();

        // 4. Verificar reflejo automático en Pagos y Costos (costos_vehiculos + gastos_acumulados)
        $this->assertEquals(205.00, (float) $suv->fresh()->gastos_acumulados);

        $costoTap = CostoVehiculo::query()
            ->where('id_vehiculo', 'PTF1001')
            ->where('referencia_origen_id', $solTap->id)
            ->firstOrFail();

        $this->assertSame('Estética / Tapicería / Lavado', $costoTap->categoria);
        $this->assertStringContainsString('Tapicería (3 piezas — SUV)', $costoTap->concepto);
        $this->assertNotNull($costoTap->proveedor_id);
        $this->assertEquals(165.00, (float) $costoTap->monto);

        $costoPla = CostoVehiculo::query()
            ->where('id_vehiculo', 'PTF1001')
            ->where('referencia_origen_id', $solPla->id)
            ->firstOrFail();

        $this->assertSame('Trámites / Matrícula / Multas', $costoPla->categoria);
        $this->assertEquals(40.00, (float) $costoPla->monto);
    }

    public function test_etapa1_placa_envia_cantidad_y_tipo_trabajo_y_calcula_por_pieza_en_compras(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $comprador = User::factory()->create();
        $comprador->assignRole('Compras');

        $claseSuv = Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']);
        $suv = $this->crearVehiculoConClase('PTF2002', $claseSuv);

        $provPlacasPorPieza = ProveedorAlistamiento::query()->create([
            'rubro' => 'placas',
            'nombre' => 'Placas por Unidad EC',
            'modalidad_cobro' => 'por_pieza',
            'tarifa_base' => 25.00,
            'activo' => true,
        ]);

        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa1.guardar', $suv->id_vehiculo), [
                'inspeccion' => [
                    'estado_placa' => 'mal_estado',
                    'cantidad_placas' => 2,
                    'tipo_trabajo_placa' => '1_restauracion_1_fabricacion',
                    'placa_proveedor_id' => $provPlacasPorPieza->id,
                    'placa_observacion' => 'Delantera rota, posterior despintada',
                ],
            ])
            ->assertRedirect();

        $orden = AlistamientoVehiculo::query()->where('id_vehiculo', 'PTF2002')->firstOrFail();
        $this->assertSame(2, $orden->cantidad_placas);
        $this->assertSame('1_restauracion_1_fabricacion', $orden->tipo_trabajo_placa);

        $solPlaca = SolicitudCompraAlistamiento::query()
            ->where('id_vehiculo', 'PTF2002')
            ->where('tipo_orden', 'placa')
            ->firstOrFail();

        $this->assertSame(2, $solPlaca->cantidad_placas);
        $this->assertSame(2, $solPlaca->cantidad_piezas);
        $this->assertSame('1_restauracion_1_fabricacion', $solPlaca->tipo_trabajo_placa);
        // 2 placas × $25.00 = $50.00
        $this->assertEquals(50.00, (float) $solPlaca->monto_estimado);
        $this->assertSame(
            'Placas físicas (2 placas: 1 Restauración + 1 Fabricación desde cero)',
            $solPlaca->items_faltantes[0]['item'] ?? null,
        );

        $this->actingAs($comprador)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Compras/Index')
                ->has('vehiculos', 0)
            );

        $this->actingAs($alistador)
            ->get(route('alistamiento.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Alistamiento/Index')
                ->where('serviciosExternos.0.cantidad_placas', 2)
                ->where('serviciosExternos.0.tipo_trabajo_placa', '1_restauracion_1_fabricacion')
                ->where('serviciosExternos.0.tipo_trabajo_placa_etiqueta', '1 Restauración + 1 Fabricación desde cero')
            );
    }

    public function test_etapa1_tapiceria_diferencia_piezas_tapiceria_y_esponja_con_tarifas_y_saldado(): void
    {
        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $comprador = User::factory()->create();
        $comprador->assignRole('Compras');

        $claseSuv = Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']);
        $suv = $this->crearVehiculoConClase('PTF3003', $claseSuv);

        // 1. Crear proveedor de Tapicería en Catálogos con tarifa diferenciada por pieza de tapicería y de esponja
        $this->actingAs($admin)
            ->post(route('admin.catalogos.store', 'proveedores_tapiceria'), [
                'nombre' => 'Tapicería Esponja Pro',
                'modalidad_cobro' => 'por_pieza',
                'tarifa_base' => 40.00,
                'tarifa_esponja_base' => 15.00,
                'activo' => true,
                'tarifas' => [
                    [
                        'id_clase' => $claseSuv->id_clase,
                        'modalidad_cobro' => 'por_pieza',
                        'precio_unitario' => 55.00,
                        'precio_esponja' => 20.00,
                        'descripcion_item' => 'Asiento + esponja SUV',
                    ],
                ],
            ])
            ->assertRedirect();

        $provTap = ProveedorAlistamiento::query()->where('nombre', 'Tapicería Esponja Pro')->firstOrFail();

        // 2. Guardar Etapa 1 con 3 piezas de tapicería + 2 piezas de esponja
        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa1.guardar', $suv->id_vehiculo), [
                'inspeccion' => [
                    'requiere_tapiceria' => true,
                    'tapiceria_proveedor_id' => $provTap->id,
                    'tapiceria_cantidad_piezas' => 3,
                    'piezas_esponja' => 2,
                    'tapiceria_observacion' => 'Reconstruir laterales de asiento piloto',
                ],
            ])
            ->assertRedirect();

        $orden = AlistamientoVehiculo::query()->where('id_vehiculo', 'PTF3003')->firstOrFail();
        $this->assertSame(2, $orden->piezas_esponja);

        $solTap = SolicitudCompraAlistamiento::query()
            ->where('id_vehiculo', 'PTF3003')
            ->where('tipo_orden', 'tapiceria')
            ->firstOrFail();

        // Fórmula: (3 × $55.00) + (2 × $20.00) = $205.00
        $this->assertSame(3, $solTap->cantidad_piezas);
        $this->assertSame(2, $solTap->piezas_esponja);
        $this->assertEquals(205.00, (float) $solTap->monto_estimado);
        $this->assertSame(
            'Tapicería: 3 piezas tapicería + 2 piezas esponja (SUV)',
            $solTap->items_faltantes[0]['item'] ?? null,
        );

        // 3. Verificar exposición en Servicios Externos de Alistamiento y liquidar hacia Pagos y Costos
        $this->actingAs($comprador)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Compras/Index')
                ->has('vehiculos', 0)
            );

        $this->actingAs($alistador)
            ->get(route('alistamiento.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Alistamiento/Index')
                ->where('serviciosExternos.0.cantidad_piezas', 3)
                ->where('serviciosExternos.0.piezas_esponja', 2)
            );

        $this->actingAs($alistador)
            ->post(route('alistamiento.servicios.checklist-electrico', $solTap->id), ['todo_electrico_ok' => true])
            ->assertRedirect();

        $this->actingAs($alistador)
            ->post(route('alistamiento.servicios.completar', $solTap->id), [
                'proveedor_alistamiento_id' => $provTap->id,
                'valor_servicio' => 205.00,
                'numero_factura' => '001-009-000303',
                'archivo_factura' => UploadedFile::fake()->create('fact_esponja.pdf', 100, 'application/pdf'),
                'archivo_comprobante' => UploadedFile::fake()->image('comp_esponja.jpg'),
                'fecha_comprobante' => '2026-12-11',
            ])
            ->assertRedirect();

        $this->assertEquals(205.00, (float) $suv->fresh()->gastos_acumulados);

        $costo = CostoVehiculo::query()
            ->where('id_vehiculo', 'PTF3003')
            ->where('referencia_origen_id', $solTap->id)
            ->firstOrFail();

        $this->assertSame('Tapicería: 3 piezas tapicería + 2 piezas esponja (SUV)', $costo->concepto);
        $this->assertEquals(205.00, (float) $costo->monto);
    }
}

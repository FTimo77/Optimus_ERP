<?php

namespace Tests\Feature;

use App\Models\AlistamientoPreparacionServicio;
use App\Models\AlistamientoVehiculo;
use App\Models\BodegaElemento;
use App\Models\BodegaKardex;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\CostoVehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Proveedor;
use App\Models\Servicio;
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

class FlujoServiciosComprasBodegaTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoEnAlistamiento(string $placa = 'PBC8899'): Vehiculo
    {
        $marca = Marca_vehiculo::create(['nombre' => 'Chevrolet']);
        $clase = Clase_Vehiculo::create(['nombre' => 'SUV']);
        $pais = Pais::create(['nombre' => 'Ecuador']);
        $color = Color_vehiculo::create(['nombre' => 'Blanco']);
        $comb = Tipo_combustible::create(['nombre' => 'Gasolina']);
        $trans = Transmision::create(['nombre' => 'Manual']);
        $tipoVeh = TipoVehiculo::create(['nombre' => 'Jeep']);
        $serv = Servicio::create(['nombre' => 'Particular']);
        $patio = Patio::create(['nombre' => 'Patio Alistamiento']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'En Alistamiento']);

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => $placa,
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_tipo_vehiculo' => $tipoVeh->id_tipo_vehiculo,
            'id_servicio' => $serv->id_servicio,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'Tracker',
            'anio' => 2021,
            'cilindraje' => '1800',
            'chasis' => '9BGTR0000123456',
            'motor' => 'MTR0000123456',
            'kilometraje' => 35000,
            'metodo_ingreso' => 'particular',
            'costo_adquisicion' => 14000,
            'gastos_acumulados' => 0,
            'precio_venta' => 17500,
        ]);

        AlistamientoVehiculo::create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'placa_referencia' => $vehiculo->id_vehiculo,
            'estado' => 'en_proceso',
            'checklist_verificacion' => [],
            'fecha_inicio' => now(),
        ]);

        return $vehiculo;
    }

    public function test_servicios_van_a_alistamiento_y_repuestos_van_de_compras_a_bodega(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $alistUser = User::factory()->create(['name' => 'Juan Alistamiento']);
        $alistUser->assignRole('Alistamiento');

        $comprasUser = User::factory()->create(['name' => 'Ana Compras']);
        $comprasUser->assignRole('Compras');

        $bodegaUser = User::factory()->create(['name' => 'Luis Bodega']);
        $bodegaUser->assignRole('Bodega');

        $vehiculo = $this->crearVehiculoEnAlistamiento('PBC8899');
        $proveedor = Proveedor::create([
            'nombre' => 'Taller Integral Quito',
            'ruc_cedula' => '1798888888001',
        ]);

        // 1. Etapa 1 marca un Servicio (Tapicería) y un Repuesto (Gata hidráulica)
        $this->actingAs($alistUser)
            ->post(route('alistamiento.etapa1.guardar', $vehiculo), [
                'inspeccion' => [
                    'requiere_tapiceria' => true,
                    'tapiceria_cantidad_piezas' => 2,
                    'repuestos' => [
                        [
                            'nombre' => 'Faro delantero derecho',
                            'cantidad' => 1,
                            'observacion' => 'Faro roto',
                        ],
                    ],
                ],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $solServicio = SolicitudCompraAlistamiento::query()
            ->where('id_vehiculo', 'PBC8899')
            ->where('categoria_solicitud', SolicitudCompraAlistamiento::CATEGORIA_SERVICIO)
            ->firstOrFail();

        $solRepuesto = SolicitudCompraAlistamiento::query()
            ->where('id_vehiculo', 'PBC8899')
            ->where('categoria_solicitud', SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA)
            ->firstOrFail();

        // 2. Compras SOLO ve el repuesto, NO el servicio
        $this->actingAs($comprasUser)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('vehiculos', 1)
                ->has('vehiculos.0.solicitudes', 1)
                ->where('vehiculos.0.solicitudes.0.id', $solRepuesto->id)
            );

        // 3. Alistamiento ve el servicio en su pestaña Servicios Externos; primero exige verificación del Sistema Eléctrico
        $this->actingAs($alistUser)
            ->get(route('alistamiento.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('resumenServicios.pendientes', 1)
                ->where('serviciosExternos.0.id', $solServicio->id)
                ->where('serviciosExternos.0.checklist_electrico_completado', false)
            );

        // Intentar liquidar sin verificación eléctrica -> bloqueado con error checklist_electrico
        $this->actingAs($alistUser)
            ->post(route('alistamiento.servicios.completar', $solServicio), [
                'proveedor_id' => $proveedor->id_proveedor,
                'valor_servicio' => 120.50,
                'numero_factura' => 'FAC-SRV-001',
                'archivo_factura' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
                'archivo_comprobante' => UploadedFile::fake()->image('comprobante.jpg'),
            ])
            ->assertSessionHasErrors('checklist_electrico');

        // Guardar verificación del Sistema Eléctrico (Paso 1 obligatorio)
        $this->actingAs($alistUser)
            ->post(route('alistamiento.servicios.checklist-electrico', $solServicio), [
                'todo_electrico_ok' => false,
                'fallos_electricos' => ['Luces', 'Batería'],
                'fallos_electricos_detalle' => 'Luz baja derecha quemada',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $solServicio->refresh();
        $this->assertTrue($solServicio->checklist_electrico_completado);
        $this->assertSame($alistUser->id, $solServicio->checklist_electrico_user_id);

        $ordenActualizada = AlistamientoVehiculo::query()->where('id_vehiculo', 'PBC8899')->firstOrFail();
        $this->assertFalse((bool) ($ordenActualizada->checklist_sencillo['todo_electrico_ok'] ?? true));
        $this->assertSame(['Luces', 'Batería'], $ordenActualizada->checklist_sencillo['fallos_electricos'] ?? []);

        // Ahora sí permite liquidar el servicio con proveedor, factura y comprobante
        $this->actingAs($alistUser)
            ->post(route('alistamiento.servicios.completar', $solServicio), [
                'proveedor_id' => $proveedor->id_proveedor,
                'valor_servicio' => 120.50,
                'numero_factura' => 'FAC-SRV-001',
                'archivo_factura' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
                'archivo_comprobante' => UploadedFile::fake()->image('comprobante.jpg'),
                'observaciones' => 'Tapicería completada',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $solServicio->refresh();
        $this->assertSame('comprado', $solServicio->estado);
        $this->assertNotNull($solServicio->servicio_completado_at);
        $this->assertSame($alistUser->id, $solServicio->servicio_completado_user_id);
        Storage::disk('local')->assertExists($solServicio->ruta_factura);
        Storage::disk('local')->assertExists($solServicio->ruta_comprobante);

        $costoServicio = CostoVehiculo::query()
            ->where('id_vehiculo', 'PBC8899')
            ->where('origen_modulo', 'Alistamiento - Servicios')
            ->where('referencia_origen_id', $solServicio->id)
            ->first();
        $this->assertNotNull($costoServicio);
        $this->assertEquals(120.50, (float) $costoServicio->monto);

        // 4. Compras salda el repuesto -> se activa pendiente_recepcion_bodega y aparece en Bodega
        $this->actingAs($comprasUser)
            ->post(route('compras.saldar', $solRepuesto), [
                'proveedor_id' => $proveedor->id_proveedor,
                'monto_final' => 250.00,
                'numero_factura' => 'FAC-REP-009',
                'archivo_factura' => UploadedFile::fake()->create('fac_rep.pdf', 100, 'application/pdf'),
                'archivo_comprobante' => UploadedFile::fake()->image('comp_rep.jpg'),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $solRepuesto->refresh();
        $this->assertSame('comprado', $solRepuesto->estado);
        $this->assertTrue($solRepuesto->pendiente_recepcion_bodega);
        $this->assertFalse($solRepuesto->recibido_bodega);

        $this->actingAs($bodegaUser)
            ->get(route('bodega.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('resumen.recepciones_compra_pendientes', 1)
                ->where('recepcionesPendientesCompra.0.id', $solRepuesto->id)
                ->where('recepcionesPendientesCompra.0.id_vehiculo', 'PBC8899')
            );

        // 5. Bodega confirma la recepción física vinculada a la placa
        $this->actingAs($bodegaUser)
            ->post(route('bodega.recepciones-compra.confirmar', $solRepuesto), [
                'ubicacion_bodega' => 'Estante A-2',
                'observacion_bodega' => 'Caja revisada y completa',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $solRepuesto->refresh();
        $this->assertFalse($solRepuesto->pendiente_recepcion_bodega);
        $this->assertTrue($solRepuesto->recibido_bodega);
        $this->assertSame($bodegaUser->id, $solRepuesto->recibido_bodega_user_id);
        $this->assertNotNull($solRepuesto->recibido_bodega_at);

        $elementoBodega = BodegaElemento::query()
            ->where('id_vehiculo', 'PBC8899')
            ->where('nombre', 'Faro delantero derecho')
            ->first();
        $this->assertNotNull($elementoBodega);
        $this->assertTrue($elementoBodega->en_custodia);
        $this->assertSame('Estante A-2', $elementoBodega->ubicacion_bodega);

        $this->assertDatabaseHas((new BodegaKardex)->getTable(), [
            'bodega_elemento_id' => $elementoBodega->id,
            'id_vehiculo' => 'PBC8899',
            'tipo_movimiento' => 'Ingreso por Compra',
        ]);

        $movKardexVehiculo = Movimientos_vehiculo::query()
            ->where('id_vehiculo', 'PBC8899')
            ->where('descripcion', 'like', '%Recepción física confirmada en Bodega%')
            ->first();
        $this->assertNotNull($movKardexVehiculo);

        // 6. Etapa 2 envía solicitudes opcionales directamente a la pestaña Servicios (sin pedir factura/comprobante ahí)
        $this->actingAs($alistUser)
            ->post(route('alistamiento.etapa2.guardar', $vehiculo), [
                'servicios' => [
                    'lavanderia' => ['requiere' => true, 'descripcion_trabajo' => 'Lavado completo y detailing'],
                    'pintura' => ['requiere' => true, 'descripcion_trabajo' => 'Retoque guardachoque delantero'],
                    'electronica' => ['requiere' => false, 'descripcion_trabajo' => ''],
                    'mecanica' => ['requiere' => false, 'descripcion_trabajo' => ''],
                ],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $solLavanderia = SolicitudCompraAlistamiento::query()
            ->where('id_vehiculo', 'PBC8899')
            ->where('origen', 'Etapa 2')
            ->where('tipo_orden', 'lavanderia')
            ->firstOrFail();
        $this->assertSame(SolicitudCompraAlistamiento::CATEGORIA_SERVICIO, $solLavanderia->categoria_solicitud);

        // Completar verificación eléctrica y liquidar Lavandería -> sincroniza Etapa 2 a 'saldado'
        $this->actingAs($alistUser)
            ->post(route('alistamiento.servicios.checklist-electrico', $solLavanderia), [
                'todo_electrico_ok' => true,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->actingAs($alistUser)
            ->post(route('alistamiento.servicios.completar', $solLavanderia), [
                'proveedor_id' => $proveedor->id_proveedor,
                'valor_servicio' => 45.00,
                'numero_factura' => 'FAC-LAV-01',
                'archivo_factura' => UploadedFile::fake()->create('fac_lav.pdf', 100, 'application/pdf'),
                'archivo_comprobante' => UploadedFile::fake()->image('comp_lav.jpg'),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $prepLav = AlistamientoPreparacionServicio::query()
            ->where('id_vehiculo', 'PBC8899')
            ->where('tipo_servicio', 'lavanderia')
            ->firstOrFail();
        $this->assertSame('saldado', $prepLav->estado);
    }
}

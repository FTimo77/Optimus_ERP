<?php

namespace Tests\Feature;

use App\Models\Notaria;
use App\Models\OrdenPagoProveedor;
use App\Models\Proveedor;
use App\Models\TipoContrato;
use App\Models\User;
use App\Models\ValidacionDocumento;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PagoProveedoresNotariaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_proveedor_guarda_notaria_y_tarifas_y_validacion_genera_orden_automatica(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['name' => 'Admin Notaría']);
        $admin->assignRole('Administrador');

        $tipoContrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true],
        );

        // 1. Crear notaría con tarifas desde el módulo de Catálogos
        $this->actingAs($admin)
            ->post(route('admin.catalogos.store', 'notarias'), [
                'nombre' => 'Notaría Quinta',
                'numero_notaria' => '5ta',
                'ciudad' => 'Quito',
                'ruc' => '1790011223001',
                'telefono' => '0991112233',
                'correo' => 'quinta@notaria.ec',
                'direccion' => 'Av. Amazonas N12',
                'activo' => true,
                'tarifas_notaria' => [
                    ['concepto' => 'Contrato de compra y venta', 'monto' => 85.50, 'activo' => true],
                    ['concepto' => 'Poder', 'monto' => 45.00, 'activo' => true],
                ],
            ])
            ->assertSessionHasNoErrors();

        $notaria = Notaria::where('nombre', 'Notaría Quinta')->firstOrFail();
        $this->assertCount(2, $notaria->tarifas);

        // 2. Crear proveedor de vehículo asignándole únicamente la notaría (sin tarifas)
        $this->actingAs($admin)
            ->post(route('proveedores.store'), [
                'tipo' => 'Vehiculo',
                'notaria_id' => $notaria->id,
                'ruc_cedula' => '1790099887001',
                'nombre' => 'Automotores del Valle',
                'telefono' => '0994445566',
                'direccion' => 'Av. 6 de Diciembre',
            ])
            ->assertSessionHasNoErrors();

        $proveedorVehiculo = Proveedor::where('ruc_cedula', '1790099887001')->firstOrFail();
        $this->assertSame($notaria->id, $proveedorVehiculo->notaria_id);

        // 3. Crear expediente pendiente (con CUV para particular o empresa sin pago previo)
        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Kia', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'SUV', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Corea', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Rojo', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Automática', 'created_at' => now(), 'updated_at' => now()]);

        $expediente = ValidacionDocumento::create([
            'placa' => 'PBA8100',
            'categoria_ingreso' => 'particular',
            'estado_revision' => 'pendiente',
            'ruta_documento' => 'validacion-documentos/test/matricula.pdf',
            'ruta_cuv' => 'validacion-documentos/test/cuv.pdf',
            'datos_documento' => ['placa' => 'PBA8100'],
            'datos_oficiales' => ['placa' => 'PBA8100'],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'subido_por' => $admin->id,
            'datos_ingreso' => [
                'id_vehiculo' => 'PBA8100',
                'id_marca' => $idMarca,
                'id_clase' => $idClase,
                'id_pais' => $idPais,
                'id_color' => $idColor,
                'id_tipo_combustible' => $idComb,
                'id_transmision' => $idTrans,
                'id_proveedor' => $proveedorVehiculo->id_proveedor,
                'modelo' => 'Sportage',
                'anio' => 2022,
                'motor' => 'MTR8100',
                'chasis' => 'CHS8100',
                'cilindraje' => '2000',
                'costo_adquisicion' => 22000,
                'precio_venta_sugerido' => 25500,
            ],
        ]);

        // 4. Aprobar expediente -> genera orden pendiente a Notaría Quinta por $85.50
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.decidir', $expediente->id), [
                'decision' => 'aprobada',
                'id_tipo_contrato' => $tipoContrato->id_tipo_contrato,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('warning');

        $orden = OrdenPagoProveedor::where('expediente_id', $expediente->id)->first();
        $this->assertNotNull($orden);
        $this->assertSame($notaria->id, $orden->notaria_id);
        $this->assertSame($proveedorVehiculo->id_proveedor, $orden->proveedor_id);
        $this->assertSame($proveedorVehiculo->id_proveedor, $orden->proveedor_origen_id);
        $this->assertSame('PBA8100', $orden->vehiculo_id);
        $this->assertSame('Contrato de compra y venta', $orden->tipo_contrato);
        $this->assertSame('pendiente', $orden->estado);
        $this->assertEquals(85.50, (float) $orden->monto);

        // 5. Consultar listado JSON con filtro por placa
        $this->actingAs($admin)
            ->getJson(route('pagos-proveedores.index', ['estado' => 'pendiente', 'buscar' => 'PBA8100']))
            ->assertOk()
            ->assertJsonPath('resumen.pendientes', 1)
            ->assertJsonPath('ordenes.0.numero_orden', $orden->numero_orden);

        // 6. Marcar como pagada con comprobante en disco privado local
        $this->actingAs($admin)
            ->post(route('pagos-proveedores.marcar-pagado', $orden->id), [
                'comprobante_pago' => UploadedFile::fake()->create('comprobante.pdf', 50, 'application/pdf'),
                'observaciones' => 'Transferencia Banco Pichincha #12345',
            ])
            ->assertSessionHasNoErrors();

        $orden->refresh();
        $this->assertSame('pagado', $orden->estado);
        $this->assertNotNull($orden->fecha_pago);
        $this->assertSame($admin->id, $orden->pagado_por);
        $this->assertNotNull($orden->ruta_comprobante_pago);
        Storage::disk('local')->assertExists($orden->ruta_comprobante_pago);

        $this->actingAs($admin)
            ->get(route('pagos-proveedores.comprobante.ver', $orden->id))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // No permite anular una orden ya pagada
        $this->actingAs($admin)
            ->post(route('pagos-proveedores.anular', $orden->id), ['motivo' => 'Error'])
            ->assertSessionHasErrors('orden');
    }

    public function test_aprobacion_sin_notaria_o_tarifa_no_bloquea_y_emite_advertencia(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Sin Notaría']);
        $admin->assignRole('Administrador');

        $tipoContrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true],
        );

        $proveedorSinNotaria = Proveedor::create([
            'tipo' => 'Vehiculo',
            'ruc_cedula' => '1790055443001',
            'cedula' => '1790055443001',
            'nombre' => 'Proveedor Sin Notaría',
            'correo' => 'sinnotaria@test.ec',
            'telefono' => '0990001122',
            'direccion' => 'Quito',
            'ruta_cedula' => '',
        ]);

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Nissan', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Automóvil', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'México', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Negro', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);

        $expediente = ValidacionDocumento::create([
            'placa' => 'PBA8200',
            'categoria_ingreso' => 'particular',
            'estado_revision' => 'pendiente',
            'ruta_documento' => 'validacion-documentos/test/matricula2.pdf',
            'ruta_cuv' => 'validacion-documentos/test/cuv2.pdf',
            'datos_documento' => ['placa' => 'PBA8200'],
            'datos_oficiales' => ['placa' => 'PBA8200'],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'subido_por' => $admin->id,
            'datos_ingreso' => [
                'id_vehiculo' => 'PBA8200',
                'id_marca' => $idMarca,
                'id_clase' => $idClase,
                'id_pais' => $idPais,
                'id_color' => $idColor,
                'id_tipo_combustible' => $idComb,
                'id_transmision' => $idTrans,
                'id_proveedor' => $proveedorSinNotaria->id_proveedor,
                'modelo' => 'Versa',
                'anio' => 2021,
                'motor' => 'MTR8200',
                'chasis' => 'CHS8200',
                'cilindraje' => '1600',
                'costo_adquisicion' => 15000,
                'precio_venta_sugerido' => 18000,
            ],
        ]);

        $this->actingAs($admin)
            ->patch(route('validacion-documentos.decidir', $expediente->id), [
                'decision' => 'aprobada',
                'id_tipo_contrato' => $tipoContrato->id_tipo_contrato,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning');

        $expediente->refresh();
        $this->assertSame('pendiente_comprobante', $expediente->estado_revision);
        $this->assertSame(0, OrdenPagoProveedor::where('expediente_id', $expediente->id)->count());

        // Probar anulación de una orden pendiente
        $ordenManual = OrdenPagoProveedor::create([
            'numero_orden' => OrdenPagoProveedor::generarNumeroOrden(),
            'vehiculo_id' => 'PBA8200',
            'expediente_id' => $expediente->id,
            'proveedor_id' => $proveedorSinNotaria->id_proveedor,
            'concepto' => 'Trámite de prueba',
            'monto' => 50.00,
            'estado' => OrdenPagoProveedor::ESTADO_PENDIENTE,
            'fecha_emision' => now(),
            'creado_por' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->post(route('pagos-proveedores.anular', $ordenManual->id), ['motivo' => 'Duplicada'])
            ->assertSessionHasNoErrors();

        $ordenManual->refresh();
        $this->assertSame('anulado', $ordenManual->estado);
        $this->assertStringContainsString('Duplicada', (string) $ordenManual->observaciones);
    }

    public function test_monto_de_orden_pendiente_es_editable_conservando_referencia_y_se_bloquea_al_pagar(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['name' => 'Admin Notaria']);
        $admin->assignRole('Administrador');

        $proveedor = Proveedor::create([
            'tipo' => 'Vehiculo',
            'ruc_cedula' => '1790099112001',
            'cedula' => '1790099112001',
            'nombre' => 'Proveedor Editorial',
            'correo' => 'ed@test.ec',
            'telefono' => '0991112233',
            'direccion' => 'Quito',
            'ruta_cedula' => '',
        ]);

        $orden = OrdenPagoProveedor::create([
            'numero_orden' => OrdenPagoProveedor::generarNumeroOrden(),
            'vehiculo_id' => 'PBA8300',
            'proveedor_id' => $proveedor->id_proveedor,
            'concepto' => 'Notaría — Contrato de compra y venta',
            'categoria_pago' => OrdenPagoProveedor::CATEGORIA_NOTARIA,
            'subtotal' => 45.00,
            'iva' => 0.00,
            'retencion' => 0.00,
            'monto' => 45.00,
            'monto_referencia' => 45.00,
            'estado' => OrdenPagoProveedor::ESTADO_PENDIENTE,
            'fecha_emision' => now(),
            'creado_por' => $admin->id,
        ]);

        // 1. Editar monto mientras está pendiente -> actualiza monto y conserva monto_referencia ($45.00)
        $this->actingAs($admin)
            ->patch(route('pagos-proveedores.monto.update', $orden->id), [
                'monto' => 62.50,
                'observaciones' => 'Factura notaría #001-002-004521 · 6 hojas',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $orden->refresh();
        $this->assertEquals(62.50, (float) $orden->monto);
        $this->assertEquals(45.00, (float) $orden->monto_referencia);
        $this->assertEquals(62.50, (float) $orden->subtotal);
        $this->assertStringContainsString('6 hojas', (string) $orden->observaciones);

        // 2. Verificar que el listado JSON devuelve monto y monto_referencia
        $this->actingAs($admin)
            ->getJson(route('pagos-proveedores.index'))
            ->assertOk()
            ->assertJsonPath('ordenes.0.monto', 62.5)
            ->assertJsonPath('ordenes.0.monto_referencia', 45);

        // 3. Marcar como pagada
        $this->actingAs($admin)
            ->post(route('pagos-proveedores.marcar-pagado', $orden->id), [
                'comprobante_pago' => UploadedFile::fake()->create('comp-notaria.pdf', 40, 'application/pdf'),
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(OrdenPagoProveedor::ESTADO_PAGADO, $orden->fresh()->estado);

        // 4. Intentar editar monto ya pagada -> rechazado con 422
        $this->actingAs($admin)
            ->patchJson(route('pagos-proveedores.monto.update', $orden->id), [
                'monto' => 99.00,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('monto');

        $this->assertEquals(62.50, (float) $orden->fresh()->monto);
    }

    public function test_vehiculo_nuevos_genera_orden_pago_matricula_en_inventario_y_refleja_pago(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['name' => 'Admin Inventario']);
        $admin->assignRole('Administrador');

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Toyota', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'SUV', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Japón', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Blanco', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Automática', 'created_at' => now(), 'updated_at' => now()]);
        $idEstado = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Disponible', 'created_at' => now(), 'updated_at' => now()]);

        $vehNuevo = \App\Models\Vehiculo::create([
            'id_vehiculo' => 'NVO1001',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstado,
            'metodo_ingreso' => 'nuevos',
            'modelo' => 'Corolla Cross',
            'anio' => 2025,
            'motor' => 'MTR1001',
            'chasis' => 'CHS1001',
            'cilindraje' => '1800',
            'costo_adquisicion' => 28000,
            'facturado' => true,
        ]);

        $vehParticular = \App\Models\Vehiculo::create([
            'id_vehiculo' => 'PBA1002',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstado,
            'metodo_ingreso' => 'particular',
            'modelo' => 'Yaris',
            'anio' => 2022,
            'motor' => 'MTR1002',
            'chasis' => 'CHS1002',
            'cilindraje' => '1500',
            'costo_adquisicion' => 15000,
            'facturado' => true,
        ]);

        // 1. Particular queda rechazado en este endpoint exclusivo de Nuevos
        $this->actingAs($admin)
            ->postJson(route('vehiculos.orden-pago-matricula.store', $vehParticular->id_vehiculo), [
                'monto' => 300,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('monto');

        // 2. Vehículo Nuevos genera la orden en ordenes_pago_proveedores
        $this->actingAs($admin)
            ->post(route('vehiculos.orden-pago-matricula.store', $vehNuevo->id_vehiculo), [
                'monto' => 420.50,
                'observaciones' => 'Matrícula inicial ANT Quito',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $orden = OrdenPagoProveedor::query()
            ->where('vehiculo_id', 'NVO1001')
            ->where('categoria_pago', OrdenPagoProveedor::CATEGORIA_MATRICULA)
            ->firstOrFail();

        $this->assertNull($orden->proveedor_id);
        $this->assertEquals(420.50, (float) $orden->monto);
        $this->assertSame('Pago de Matrícula — NVO1001', $orden->concepto);
        $this->assertSame(OrdenPagoProveedor::ESTADO_PENDIENTE, $orden->estado);

        // 3. Evita duplicar orden activa
        $this->actingAs($admin)
            ->postJson(route('vehiculos.orden-pago-matricula.store', $vehNuevo->id_vehiculo), [
                'monto' => 420.50,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('monto');

        // 4. Visible en Pago a Proveedores con etiqueta 'Matrícula Vehicular'
        $this->actingAs($admin)
            ->getJson(route('pagos-proveedores.index'))
            ->assertOk()
            ->assertJsonPath('ordenes.0.numero_orden', $orden->numero_orden)
            ->assertJsonPath('ordenes.0.proveedor_nombre', 'Matrícula Vehicular')
            ->assertJsonPath('ordenes.0.categoria_pago', 'matricula');

        // 5. Al saldarla en Pago a Proveedores, el estado 'pagado' se refleja en Inventario
        $this->actingAs($admin)
            ->post(route('pagos-proveedores.marcar-pagado', $orden->id), [
                'comprobante_pago' => UploadedFile::fake()->create('comp-mat.pdf', 50, 'application/pdf'),
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('vehiculos.0.id_vehiculo', 'NVO1001')
                ->where('vehiculos.0.tramites_administrativos.orden_pago_matricula.estado', 'pagado')
                ->where('vehiculos.0.tramites_administrativos.orden_pago_matricula.monto', 420.5));
    }
}

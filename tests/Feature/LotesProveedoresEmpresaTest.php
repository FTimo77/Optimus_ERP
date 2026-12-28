<?php

namespace Tests\Feature;

use App\Models\LotePagoProveedor;
use App\Models\LoteProveedor;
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
use Tests\TestCase;

class LotesProveedoresEmpresaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_dos_vehiculos_empresa_mismo_dia_y_proveedor_comparten_lote_y_validacion_solo_pide_factura(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['name' => 'Admin Lotes']);
        $admin->assignRole('Administrador');

        $proveedor = Proveedor::create([
            'tipo' => 'Vehiculo',
            'ruc_cedula' => '1790088776001',
            'cedula' => '1790088776001',
            'nombre' => 'Flota Corporativa S.A.',
            'correo' => 'flota@test.ec',
            'telefono' => '0998887766',
            'direccion' => 'Av. República',
            'ruta_cedula' => '',
        ]);

        TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Toyota', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Camioneta', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Ecuador', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Blanco', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Diésel', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);

        $basePayload = [
            'categoria_ingreso' => 'empresa',
            'id_proveedor' => $proveedor->id_proveedor,
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'modelo' => 'Hilux',
            'anio' => 2023,
            'cilindraje' => '2400',
            'forma_pago' => 'contado',
            'lugar_retiro' => 'Patio Norte',
        ];

        // 1. Ingresar primer vehículo Empresa
        $this->actingAs($admin)
            ->post(route('vehiculos.store'), [
                ...$basePayload,
                'id_vehiculo' => 'PBA9101',
                'motor' => 'MTR9101',
                'chasis' => 'CHS9101',
                'costo_adquisicion' => 30000,
                'precio_venta' => 34000,
            ])
            ->assertSessionHasNoErrors();

        // 2. Ingresar segundo vehículo Empresa mismo día y proveedor
        $this->actingAs($admin)
            ->post(route('vehiculos.store'), [
                ...$basePayload,
                'id_vehiculo' => 'PBA9102',
                'motor' => 'MTR9102',
                'chasis' => 'CHS9102',
                'costo_adquisicion' => 32000,
                'precio_venta' => 36000,
            ])
            ->assertSessionHasNoErrors();

        $exp1 = ValidacionDocumento::where('placa', 'PBA9101')->firstOrFail();
        $exp2 = ValidacionDocumento::where('placa', 'PBA9102')->firstOrFail();

        $this->assertNotNull($exp1->id_lote_proveedor);
        $this->assertSame($exp1->id_lote_proveedor, $exp2->id_lote_proveedor);
        $this->assertSame(1, LoteProveedor::count());

        $lote = LoteProveedor::findOrFail($exp1->id_lote_proveedor);
        $this->assertSame(sprintf('LOT-%s-P%d', now()->format('Ymd'), $proveedor->id_proveedor), $lote->numero_lote);
        $this->assertEquals(62000.00, (float) $lote->monto_total);
        $this->assertEquals(62000.00, (float) $lote->saldo_pendiente);
        $this->assertSame('pendiente', $lote->estado);

        // 3. Si el lote estaba pagado y se agrega un 3er vehículo el mismo día -> vuelve a parcialmente_pagado
        LotePagoProveedor::create([
            'id_lote_proveedor' => $lote->id,
            'modalidad' => 'contado_lote',
            'monto' => 62000,
            'estado' => LotePagoProveedor::ESTADO_PAGADO,
            'fecha_pago' => now()->toDateString(),
            'user_id' => $admin->id,
        ]);
        $lote->recalcularTotales();
        $this->assertSame('pagado', $lote->estado);

        $this->actingAs($admin)
            ->post(route('vehiculos.store'), [
                ...$basePayload,
                'id_vehiculo' => 'PBA9103',
                'motor' => 'MTR9103',
                'chasis' => 'CHS9103',
                'costo_adquisicion' => 28000,
                'precio_venta' => 32000,
            ])
            ->assertSessionHasNoErrors();

        $lote->refresh();
        $this->assertSame('parcialmente_pagado', $lote->estado);
        $this->assertEquals(90000.00, (float) $lote->monto_total);
        $this->assertEquals(28000.00, (float) $lote->saldo_pendiente);

        // 4. Aprobar expediente 1 y verificar que registrarFormaPago se bloquea para Empresa
        $exp1->update(['estado_revision' => 'pendiente_comprobante']);

        $this->actingAs($admin)
            ->post(route('validacion-documentos.pago.store', $exp1->id), [
                'forma_pago' => 'contado',
            ])
            ->assertSessionHasErrors('forma_pago');

        // 5. Subir únicamente la Factura en disco privado local -> crea vehículo con lote y Kardex
        $this->actingAs($admin)
            ->post(route('validacion-documentos.factura.store', $exp1->id), [
                'documento_factura' => UploadedFile::fake()->create('factura-pba9101.pdf', 80, 'application/pdf'),
            ])
            ->assertSessionHasNoErrors();

        $exp1->refresh();
        $this->assertSame('aprobada', $exp1->estado_revision);
        $this->assertNotNull($exp1->ruta_factura);
        Storage::disk('local')->assertExists($exp1->ruta_factura);

        $vehiculo1 = Vehiculo::find('PBA9101');
        $this->assertNotNull($vehiculo1);
        $this->assertSame($lote->id, $vehiculo1->id_lote_proveedor);
        $this->assertSame('pendiente', $vehiculo1->estado_pago_proveedor);

        // Total del lote no se duplica al crear el Vehiculo desde el expediente
        $lote->refresh();
        $this->assertEquals(90000.00, (float) $lote->monto_total);

        $this->assertTrue(
            Movimientos_vehiculo::where('id_vehiculo', 'PBA9101')
                ->where('descripcion', 'like', "%{$lote->numero_lote}%")
                ->exists(),
        );

        $this->actingAs($admin)
            ->get(route('validacion-documentos.factura.ver', $exp1->id))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_cuatro_modalidades_de_pago_en_lote_y_saldar_cuotas_con_comprobante_privado(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['name' => 'Admin Pagos Lotes']);
        $admin->assignRole('Administrador');

        $proveedor = Proveedor::create([
            'tipo' => 'Vehiculo',
            'ruc_cedula' => '1790011998001',
            'cedula' => '1790011998001',
            'nombre' => 'Automotores Corporativos',
            'correo' => 'corp@test.ec',
            'telefono' => '0991234567',
            'direccion' => 'Quito',
            'ruta_cedula' => '',
        ]);

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Chevrolet', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Camioneta', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Ecuador', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Gris', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Diésel', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);
        $idEstado = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Disponible', 'created_at' => now(), 'updated_at' => now()]);

        $lote1 = LoteProveedor::obtenerOCrear($proveedor->id_proveedor, now());

        $v1 = Vehiculo::create([
            'id_vehiculo' => 'PBA9201',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstado,
            'id_proveedor' => $proveedor->id_proveedor,
            'id_lote_proveedor' => $lote1->id,
            'estado_pago_proveedor' => 'pendiente',
            'modelo' => 'D-Max',
            'anio' => 2023,
            'motor' => 'M9201',
            'chasis' => 'C9201',
            'cilindraje' => '2500',
            'costo_adquisicion' => 20000,
        ]);

        $v2 = Vehiculo::create([
            'id_vehiculo' => 'PBA9202',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstado,
            'id_proveedor' => $proveedor->id_proveedor,
            'id_lote_proveedor' => $lote1->id,
            'estado_pago_proveedor' => 'pendiente',
            'modelo' => 'D-Max',
            'anio' => 2023,
            'motor' => 'M9202',
            'chasis' => 'C9202',
            'cilindraje' => '2500',
            'costo_adquisicion' => 30000,
        ]);

        $lote1->recalcularTotales();
        $this->assertEquals(50000.00, (float) $lote1->monto_total);

        // Modalidad 2: Contado por vehículo (v1 = $20,000) -> lote pasa a parcialmente_pagado
        $this->actingAs($admin)
            ->post(route('pagos-proveedores.lotes.pagos.store', $lote1->id), [
                'modalidad' => 'contado_vehiculo',
                'id_vehiculo' => $v1->id_vehiculo,
                'comprobante' => UploadedFile::fake()->create('comp-v1.pdf', 50, 'application/pdf'),
                'nombre_pagador' => 'Tesorería',
                'numero_comprobante' => 'TRF-001',
            ])
            ->assertSessionHasNoErrors();

        $lote1->refresh();
        $v1->refresh();
        $this->assertSame('pagado', $v1->estado_pago_proveedor);
        $this->assertSame('parcialmente_pagado', $lote1->estado);
        $this->assertEquals(30000.00, (float) $lote1->saldo_pendiente);

        // Modalidad 3: 50%/50% a 30 días sobre el saldo restante ($30,000 -> $15,000 hoy + $15,000 en 30 días)
        $this->actingAs($admin)
            ->post(route('pagos-proveedores.lotes.pagos.store', $lote1->id), [
                'modalidad' => '50_50',
                'alcance' => 'vehiculo',
                'id_vehiculo' => $v2->id_vehiculo,
                'comprobante' => UploadedFile::fake()->create('comp-50.pdf', 50, 'application/pdf'),
            ])
            ->assertSessionHasNoErrors();

        $lote1->refresh();
        $v2->refresh();
        $this->assertSame('parcialmente_pagado', $v2->estado_pago_proveedor);
        $this->assertEquals(35000.00, (float) $lote1->monto_pagado);
        $this->assertEquals(15000.00, (float) $lote1->saldo_pendiente);

        $cuotaPendiente50 = LotePagoProveedor::where('id_lote_proveedor', $lote1->id)
            ->where('estado', 'pendiente')
            ->firstOrFail();
        $this->assertEquals(15000.00, (float) $cuotaPendiente50->monto);
        $this->assertSame(now()->addDays(30)->toDateString(), $cuotaPendiente50->fecha_vencimiento->format('Y-m-d'));

        // Saldar la segunda cuota del 50% -> lote y v2 pasan a pagado
        $this->actingAs($admin)
            ->post(route('pagos-proveedores.lotes.cuotas.saldar', [$lote1->id, $cuotaPendiente50->id]), [
                'comprobante' => UploadedFile::fake()->create('comp-50-final.pdf', 50, 'application/pdf'),
                'numero_comprobante' => 'TRF-002',
            ])
            ->assertSessionHasNoErrors();

        $lote1->refresh();
        $v2->refresh();
        $cuotaPendiente50->refresh();
        $this->assertSame('pagado', $lote1->estado);
        $this->assertSame('pagado', $v2->estado_pago_proveedor);
        $this->assertEquals(0.00, (float) $lote1->saldo_pendiente);
        Storage::disk('local')->assertExists($cuotaPendiente50->ruta_comprobante);

        $this->actingAs($admin)
            ->get(route('pagos-proveedores.lotes.cuotas.comprobante', [$lote1->id, $cuotaPendiente50->id]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Modalidad 4: Crédito total en un 2do lote (fecha distinta)
        $lote2 = LoteProveedor::obtenerOCrear($proveedor->id_proveedor, now()->subDay());
        Vehiculo::create([
            'id_vehiculo' => 'PBA9203',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstado,
            'id_proveedor' => $proveedor->id_proveedor,
            'id_lote_proveedor' => $lote2->id,
            'estado_pago_proveedor' => 'pendiente',
            'modelo' => 'Colorado',
            'anio' => 2024,
            'motor' => 'M9203',
            'chasis' => 'C9203',
            'cilindraje' => '2800',
            'costo_adquisicion' => 40000,
        ]);
        $lote2->recalcularTotales();

        $this->actingAs($admin)
            ->post(route('pagos-proveedores.lotes.pagos.store', $lote2->id), [
                'modalidad' => 'credito_total',
                'alcance' => 'lote',
                'cuotas' => [
                    ['monto' => 20000, 'fecha_vencimiento' => now()->subDays(2)->toDateString()],
                    ['monto' => 20000, 'fecha_vencimiento' => now()->addDays(28)->toDateString()],
                ],
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->getJson(route('pagos-proveedores.index'))
            ->assertOk()
            ->assertJsonPath('alertasLotes.lotes_pendientes', 1)
            ->assertJsonPath('alertasLotes.cuotas_vencidas', 1);
    }
}

<?php

namespace Tests\Feature;

use App\Models\AsientoContable;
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

    public function test_saldo_dinamico_con_iva_y_retencion_y_validacion_monto_real_pagado(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['name' => 'Admin Saldo Dinamico']);
        $admin->assignRole('Administrador');

        $proveedor = Proveedor::create([
            'tipo' => 'Vehiculo',
            'ruc_cedula' => '1790055443001',
            'cedula' => '1790055443001',
            'nombre' => 'Proveedor Retencion S.A.',
            'correo' => 'ret@test.ec',
            'telefono' => '0995554433',
            'direccion' => 'Quito',
            'ruta_cedula' => '',
        ]);

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Nissan', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Sedan', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Ecuador', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Negro', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);
        $idEstado = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Disponible', 'created_at' => now(), 'updated_at' => now()]);

        $lote = LoteProveedor::obtenerOCrear($proveedor->id_proveedor, now());

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => 'PBA9301',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstado,
            'id_proveedor' => $proveedor->id_proveedor,
            'id_lote_proveedor' => $lote->id,
            'estado_pago_proveedor' => 'pendiente',
            'modelo' => 'Versa',
            'anio' => 2024,
            'motor' => 'M9301',
            'chasis' => 'C9301',
            'cilindraje' => '1600',
            'costo_adquisicion' => 1000,
        ]);

        $exp = ValidacionDocumento::create([
            'placa' => 'PBA9301',
            'categoria_ingreso' => 'empresa',
            'estado_revision' => 'aprobada',
            'id_lote_proveedor' => $lote->id,
            'datos_documento' => ['placa' => 'PBA9301'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'datos_ingreso' => ['costo_adquisicion' => 1000, 'id_proveedor' => $proveedor->id_proveedor],
            'subido_por' => $admin->id,
        ]);

        // Factura con Subtotal = $1000, IVA = $150, Retención = $100 => Total real a pagar = $1050.00
        AsientoContable::create([
            'tipo_movimiento' => AsientoContable::TIPO_CXP,
            'origen_modulo' => 'Validacion Documentos',
            'referencia_tabla' => 'validacion_documentos',
            'referencia_id' => $exp->id,
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'id_proveedor' => $proveedor->id_proveedor,
            'user_id' => $admin->id,
            'numero_factura' => '001-001-000000777',
            'subtotal_0' => 0,
            'subtotal_iva' => 1000.00,
            'porcentaje_iva' => 15.00,
            'valor_iva' => 150.00,
            'total_factura' => 1150.00,
            'valor_retencion_ir' => 70.00,
            'valor_retencion_iva' => 30.00,
            'total_neto_a_pagar' => 1050.00,
            'estado' => AsientoContable::ESTADO_PENDIENTE,
        ]);

        // 1. Con Pagado = $0, Saldo debe ser $1050.00 (no $1000.00)
        $this->actingAs($admin)
            ->getJson(route('pagos-proveedores.lotes.show', $lote->id))
            ->assertOk()
            ->assertJsonPath('lote.total_lote', 1050)
            ->assertJsonPath('lote.total_saldo_lote', 1050)
            ->assertJsonPath('lote.saldo_pendiente', 1050)
            ->assertJsonPath('vehiculos.0.total_neto', 1050)
            ->assertJsonPath('vehiculos.0.saldo_pendiente', 1050)
            ->assertJsonPath('vehiculos.0.estado_pago_proveedor', 'pendiente');

        // 2. Intentar pagar $1100 (> $1050) debe ser rechazado con 422
        $this->actingAs($admin)
            ->postJson(route('pagos-proveedores.lotes.pagos.store', $lote->id), [
                'modalidad' => 'contado_vehiculo',
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'monto' => 1100,
                'comprobante' => UploadedFile::fake()->create('comp-exceso.pdf', 50, 'application/pdf'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('monto');

        // 3. Registrar abono parcial de $500 => Saldo = $550.00 y Estado = parcialmente_pagado
        $this->actingAs($admin)
            ->post(route('pagos-proveedores.lotes.pagos.store', $lote->id), [
                'modalidad' => 'contado_vehiculo',
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'monto' => 500,
                'comprobante' => UploadedFile::fake()->create('comp-500.pdf', 50, 'application/pdf'),
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->getJson(route('pagos-proveedores.lotes.show', $lote->id))
            ->assertOk()
            ->assertJsonPath('lote.monto_pagado', 500)
            ->assertJsonPath('lote.total_saldo_lote', 550)
            ->assertJsonPath('vehiculos.0.monto_pagado', 500)
            ->assertJsonPath('vehiculos.0.saldo_pendiente', 550)
            ->assertJsonPath('vehiculos.0.estado_pago_proveedor', 'parcialmente_pagado');

        // 4. Pagar los $550.00 restantes => Saldo = $0.00 y Estado = pagado
        $this->actingAs($admin)
            ->post(route('pagos-proveedores.lotes.pagos.store', $lote->id), [
                'modalidad' => 'contado_vehiculo',
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'monto' => 550,
                'comprobante' => UploadedFile::fake()->create('comp-550.pdf', 50, 'application/pdf'),
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->getJson(route('pagos-proveedores.lotes.show', $lote->id))
            ->assertOk()
            ->assertJsonPath('lote.monto_pagado', 1050)
            ->assertJsonPath('lote.total_saldo_lote', 0)
            ->assertJsonPath('lote.estado', 'pagado')
            ->assertJsonPath('vehiculos.0.monto_pagado', 1050)
            ->assertJsonPath('vehiculos.0.saldo_pendiente', 0)
            ->assertJsonPath('vehiculos.0.estado_pago_proveedor', 'pagado');
    }

    public function test_empresa_no_lote_no_agrupa_en_lote_permite_comprobante_y_marca_factura_pendiente(): void
    {
        Storage::fake('local');

        $admin = User::factory()->create(['name' => 'Admin No Lote']);
        $admin->assignRole('Administrador');

        $proveedor = Proveedor::create([
            'tipo' => 'Vehiculo',
            'ruc_cedula' => '1790077665001',
            'cedula' => '1790077665001',
            'nombre' => 'Automotores Individuales S.A.',
            'correo' => 'ind@test.ec',
            'telefono' => '0997776655',
            'direccion' => 'Quito',
            'ruta_cedula' => '',
        ]);

        TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Kia', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'SUV', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Corea', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Rojo', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Automática', 'created_at' => now(), 'updated_at' => now()]);

        $basePayload = [
            'categoria_ingreso' => 'empresa',
            'id_proveedor' => $proveedor->id_proveedor,
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'modelo' => 'Sportage',
            'anio' => 2024,
            'cilindraje' => '2000',
            'lugar_retiro' => 'Patio Sur',
        ];

        // 1. Vehículo Empresa CON ingreso por lote = true -> crea lote
        $this->actingAs($admin)
            ->post(route('vehiculos.store'), [
                ...$basePayload,
                'id_vehiculo' => 'PBA9401',
                'motor' => 'MTR9401',
                'chasis' => 'CHS9401',
                'costo_adquisicion' => 25000,
                'precio_venta' => 29000,
                'es_ingreso_lote' => true,
            ])
            ->assertSessionHasNoErrors();

        // 2. Vehículo Empresa CON ingreso por lote = false (mismo día y mismo proveedor) -> NO debe agruparse en lote
        $this->actingAs($admin)
            ->post(route('vehiculos.store'), [
                ...$basePayload,
                'id_vehiculo' => 'PBA9402',
                'motor' => 'MTR9402',
                'chasis' => 'CHS9402',
                'costo_adquisicion' => 22000,
                'precio_venta' => 26000,
                'es_ingreso_lote' => false,
            ])
            ->assertSessionHasNoErrors();

        $expLote = ValidacionDocumento::where('placa', 'PBA9401')->firstOrFail();
        $expNoLote = ValidacionDocumento::where('placa', 'PBA9402')->firstOrFail();
        $vehNoLote = Vehiculo::findOrFail('PBA9402');

        $this->assertTrue((bool) $expLote->es_ingreso_lote);
        $this->assertNotNull($expLote->id_lote_proveedor);

        $this->assertFalse((bool) $expNoLote->es_ingreso_lote);
        $this->assertNull($expNoLote->id_lote_proveedor);
        $this->assertFalse((bool) $vehNoLote->es_ingreso_lote);
        $this->assertNull($vehNoLote->id_lote_proveedor);

        // El lote solo debe contener los $25,000 del primer vehículo (no $47,000)
        $lote = LoteProveedor::findOrFail($expLote->id_lote_proveedor);
        $this->assertEquals(25000.00, (float) $lote->monto_total);

        // 3. Aprobar ambos expedientes -> el de lote rechaza comprobante, el NO lote lo acepta y habilita inventario
        $expLote->update(['estado_revision' => 'pendiente_comprobante']);
        $expNoLote->update(['estado_revision' => 'pendiente_comprobante']);

        $this->actingAs($admin)
            ->post(route('validacion-documentos.comprobante.store', $expLote->id), [
                'documento_comprobante' => UploadedFile::fake()->create('comp-lote.pdf', 50, 'application/pdf'),
            ])
            ->assertSessionHasErrors('documento_comprobante');

        $this->actingAs($admin)
            ->post(route('validacion-documentos.comprobante.store', $expNoLote->id), [
                'documento_comprobante' => UploadedFile::fake()->create('comp-nolote.pdf', 50, 'application/pdf'),
                'monto' => 22000.00,
                'fecha_comprobante' => now()->toDateString(),
                'nombre_pagador' => 'Tesorería Optimus',
                'beneficiario' => 'Automotores Individuales S.A.',
                'numero_comprobante' => 'TRF-9402',
                'banco_comprobante' => 'Banco Pichincha',
                'observaciones' => 'Pago directo, factura pendiente',
            ])
            ->assertSessionHasNoErrors();

        $expNoLote->refresh();
        $vehNoLote->refresh();
        $this->assertSame('aprobada', $expNoLote->estado_revision);
        $this->assertTrue((bool) $expNoLote->factura_pendiente);
        $this->assertTrue((bool) $vehNoLote->facturado);
        $this->assertTrue((bool) $vehNoLote->factura_pendiente);
        Storage::disk('local')->assertExists($expNoLote->ruta_comprobante_pago);

        // Verificar persistencia en pagos_vehiculos y asiento contable inmediato sin duplicados
        $pagoGuardado = \App\Models\PagoVehiculo::where('validacion_documento_id', $expNoLote->id)
            ->where('tipo_pago', 'empresa_individual')
            ->firstOrFail();
        $this->assertEquals(22000.00, (float) $pagoGuardado->monto);
        $this->assertSame('TRF-9402', $pagoGuardado->numero_comprobante);
        $this->assertSame('Banco Pichincha', $pagoGuardado->banco_comprobante);

        $asientoComprobante = AsientoContable::where('referencia_tabla', 'validacion_documentos')
            ->where('referencia_id', $expNoLote->id)
            ->firstOrFail();
        $this->assertSame('egreso', $asientoComprobante->tipo_movimiento);
        $this->assertSame('pagado', $asientoComprobante->estado);
        $this->assertSame('TRF-9402', $asientoComprobante->numero_comprobante);
        $this->assertEquals(22000.00, (float) $asientoComprobante->total_factura);

        // 4. Subir factura después -> complementa el mismo asiento sin duplicar y limpia factura_pendiente
        $this->actingAs($admin)
            ->post(route('validacion-documentos.factura.store', $expNoLote->id), [
                'archivo_factura' => UploadedFile::fake()->create('fac-nolote.pdf', 80, 'application/pdf'),
                'numero_factura' => '001-001-000009402',
                'subtotal_iva' => 20000.00,
                'valor_iva' => 3000.00,
                'total_factura' => 23000.00,
            ])
            ->assertSessionHasNoErrors();

        $expNoLote->refresh();
        $vehNoLote->refresh();
        $this->assertFalse((bool) $expNoLote->factura_pendiente);
        $this->assertFalse((bool) $vehNoLote->factura_pendiente);
        $this->assertNull($vehNoLote->id_lote_proveedor);

        $this->assertSame(
            1,
            AsientoContable::where('referencia_tabla', 'validacion_documentos')
                ->where('referencia_id', $expNoLote->id)
                ->count(),
        );
        $asiento = AsientoContable::where('referencia_tabla', 'validacion_documentos')
            ->where('referencia_id', $expNoLote->id)
            ->firstOrFail();
        $this->assertSame($asientoComprobante->id, $asiento->id);
        $this->assertSame('egreso', $asiento->tipo_movimiento);
        $this->assertSame('pagado', $asiento->estado);
        $this->assertSame('001-001-000009402', $asiento->numero_factura);
        $this->assertSame('TRF-9402', $asiento->numero_comprobante);
        $this->assertEquals(20000.00, (float) $asiento->subtotal_iva);
        $this->assertEquals(3000.00, (float) $asiento->valor_iva);
        $this->assertNotNull($asiento->ruta_factura);
        $this->assertNotNull($asiento->ruta_comprobante);
    }

    public function test_proveedor_tipo_banco_permite_aprobar_empresa_sin_matricula_y_proveedor_normal_la_exige(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Banco']);
        $admin->assignRole('Administrador');

        // 1. Crear proveedor Tipo Banco y proveedor normal vía ProveedorController
        $this->actingAs($admin)
            ->post(route('proveedores.store'), [
                'tipo' => 'Vehiculo',
                'es_tipo_banco' => true,
                'ruc_cedula' => '1790011223001',
                'nombre' => 'Banco Pichincha Remates',
                'telefono' => '0991112222',
                'direccion' => 'Av. Amazonas',
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($admin)
            ->post(route('proveedores.store'), [
                'tipo' => 'Vehiculo',
                'es_tipo_banco' => false,
                'ruc_cedula' => '1790099887001',
                'nombre' => 'Concesionario Normal S.A.',
                'telefono' => '0993334444',
                'direccion' => 'Av. 6 de Diciembre',
            ])
            ->assertSessionHasNoErrors();

        $provBanco = Proveedor::where('ruc_cedula', '1790011223001')->firstOrFail();
        $provNormal = Proveedor::where('ruc_cedula', '1790099887001')->firstOrFail();
        $this->assertTrue($provBanco->es_tipo_banco);
        $this->assertFalse($provNormal->es_tipo_banco);

        $tipoContrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Hyundai', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'SUV', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Corea', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Gris', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);

        $datosIngresoBase = [
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'modelo' => 'Tucson',
            'anio' => 2023,
            'cilindraje' => '2000',
            'costo_adquisicion' => 19000,
            'precio_venta' => 23000,
            'lugar_retiro' => 'Patio Norte',
        ];

        $expBanco = ValidacionDocumento::create([
            'placa' => 'BNC1001',
            'categoria_ingreso' => 'empresa',
            'estado_revision' => 'pendiente',
            'ruta_documento' => null,
            'datos_documento' => ['placa' => 'BNC1001'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'datos_ingreso' => [
                ...$datosIngresoBase,
                'id_vehiculo' => 'BNC1001',
                'motor' => 'MOTBNC1',
                'chasis' => 'CHSBNC1',
                'id_proveedor' => $provBanco->id_proveedor,
            ],
            'subido_por' => $admin->id,
        ]);

        $expNormal = ValidacionDocumento::create([
            'placa' => 'NRM1002',
            'categoria_ingreso' => 'empresa',
            'estado_revision' => 'pendiente',
            'ruta_documento' => null,
            'datos_documento' => ['placa' => 'NRM1002'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'datos_ingreso' => [
                ...$datosIngresoBase,
                'id_vehiculo' => 'NRM1002',
                'motor' => 'MOTNRM2',
                'chasis' => 'CHSNRM2',
                'id_proveedor' => $provNormal->id_proveedor,
            ],
            'subido_por' => $admin->id,
        ]);

        // 2. show() expone proveedor.es_tipo_banco = true para Banco y false para Normal
        $this->actingAs($admin)
            ->get(route('validacion-documentos.show', $expBanco->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('validacion.proveedor.es_tipo_banco', true)
                ->where('validacion.proveedor_es_tipo_banco', true));

        // 3. Expediente de proveedor normal SIN matrícula -> bloqueado al aprobar
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.decidir', $expNormal->id), [
                'decision' => 'aprobada',
                'id_tipo_contrato' => $tipoContrato->id_tipo_contrato,
            ])
            ->assertSessionHasErrors('matricula');

        $this->assertSame('pendiente', $expNormal->fresh()->estado_revision);

        // 4. Expediente de proveedor Tipo Banco SIN matrícula -> permite aprobar sin error
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.decidir', $expBanco->id), [
                'decision' => 'aprobada',
                'id_tipo_contrato' => $tipoContrato->id_tipo_contrato,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('pendiente_comprobante', $expBanco->fresh()->estado_revision);
    }
}

<?php

namespace Tests\Feature;

use App\Models\AsientoContable;
use App\Models\Clase_Vehiculo;
use App\Models\Cliente;
use App\Models\Color_vehiculo;
use App\Models\ConfiguracionRetencion;
use App\Models\CostoVehiculo;
use App\Models\Credito;
use App\Models\CuotaCredito;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\OrdenPagoProveedor;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Proveedor;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_combustible;
use App\Models\Tipo_movimiento;
use App\Models\Transmision;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use App\Models\Venta;
use App\Services\ContabilidadService;
use App\Services\Costos\CostoVehiculoService;
use App\Services\VehiculoIngreso\AxisCloudService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AuditoriaFase1CriticaTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoBase(string $placa = 'PBA1234', string $estadoNombre = 'Disponible'): Vehiculo
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'TOYOTA']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']);
        $pais = Pais::firstOrCreate(['nombre' => 'JAPON']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'BLANCO']);
        $combustible = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $transmision = Transmision::firstOrCreate(['nombre' => 'Automática']);
        $patio = Patio::firstOrCreate(['nombre' => 'Patio Matriz']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => $estadoNombre]);

        return Vehiculo::create([
            'id_vehiculo' => $placa,
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $combustible->id_tipo_combustible,
            'id_transmision' => $transmision->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'RAV4',
            'anio' => 2024,
            'motor' => 'MOT'.$placa,
            'chasis' => 'CHS'.$placa,
            'cilindraje' => 2000,
            'kilometraje' => 1000,
            'costo_adquisicion' => 20000,
            'precio_venta' => 25000,
        ]);
    }

    public function test_seg01_axiscloud_rejects_malicious_plate_without_executing_shell(): void
    {
        $service = app(AxisCloudService::class);

        foreach (['../etc/passwd; calc', '../', '<script>', '', '   ', 'AB-12'] as $placaInvalida) {
            $ejecutado = false;
            $response = $service->consultarPorPlaca(
                $placaInvalida,
                function () use (&$ejecutado): int {
                    $ejecutado = true;

                    return 0;
                },
            );

            $this->assertFalse($ejecutado, "La placa inválida [{$placaInvalida}] no debió ejecutar el script.");
            $this->assertSame(422, $response->getStatusCode(), "La placa inválida [{$placaInvalida}] debió devolver 422.");
        }

        foreach ([
            'ABC-1234' => 'ABC1234',
            'abc-1234' => 'ABC1234',
            'ABC1234' => 'ABC1234',
            'TBL-8411' => 'TBL8411',
            '  tbl - 8411  ' => 'TBL8411',
        ] as $entrada => $esperada) {
            $placaRecibida = null;
            $response = $service->consultarPorPlaca(
                $entrada,
                function (string $placa, string $archivoTemp) use (&$placaRecibida): int {
                    $placaRecibida = $placa;
                    file_put_contents($archivoTemp, json_encode(['datos' => []]));

                    return 0;
                },
            );

            $this->assertSame($esperada, $placaRecibida, "Entrada [{$entrada}] no se normalizó a [{$esperada}].");
            $this->assertNotSame(422, $response->getStatusCode(), "La placa válida [{$entrada}] no debió ser rechazada con 422.");
        }
    }

    public function test_seg02_inventario_blocks_unauthorized_roles_and_users_without_roles(): void
    {
        $vehiculo = $this->crearVehiculoBase('PBA9001');
        $sinRol = User::factory()->create();

        $rolConductor = Role::firstOrCreate(['name' => 'Conductor']);
        $conductor = User::factory()->create();
        $conductor->assignRole($rolConductor);

        $rolBodega = Role::firstOrCreate(['name' => 'Bodega']);
        $bodega = User::factory()->create();
        $bodega->assignRole($rolBodega);

        $this->actingAs($sinRol)->get(route('vehiculos.index'))->assertForbidden();
        $this->actingAs($conductor)->get(route('vehiculos.index'))->assertForbidden();
        $this->actingAs($bodega)->get(route('vehiculos.inventario.exportar-excel'))->assertForbidden();
        $this->actingAs($bodega)->get(route('vehiculos.documentos.descargar', [$vehiculo, 'matricula']))->assertForbidden();
        $this->actingAs($sinRol)->get(route('vehiculos.inventario.exportar-excel'))->assertForbidden();
        $this->actingAs($sinRol)->get(route('vehiculos.documentos.descargar', [$vehiculo, 'matricula']))->assertForbidden();
    }

    public function test_seg03_vendedor_cannot_access_empresa_expediente_or_admin_mutations(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('validacion-documentos/doc.pdf', '%PDF-1.4 test');

        $rolVendedor = Role::firstOrCreate(['name' => 'Vendedor']);
        $vendedor = User::factory()->create();
        $vendedor->assignRole($rolVendedor);

        $expEmpresa = ValidacionDocumento::create([
            'placa' => 'EMP1234',
            'categoria_ingreso' => 'empresa',
            'estado_revision' => 'pendiente',
            'ruta_documento' => 'validacion-documentos/doc.pdf',
            'datos_documento' => ['placa' => 'EMP1234'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'subido_por' => $vendedor->id,
        ]);

        $expParticular = ValidacionDocumento::create([
            'placa' => 'PAR1234',
            'categoria_ingreso' => 'particular',
            'estado_revision' => 'pendiente',
            'ruta_documento' => 'validacion-documentos/doc.pdf',
            'datos_documento' => ['placa' => 'PAR1234'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'subido_por' => $vendedor->id,
        ]);

        // Vendedor bloqueado en expedientes de categoría empresa
        $this->actingAs($vendedor)->get(route('validacion-documentos.documento', $expEmpresa))->assertForbidden();
        $this->actingAs($vendedor)->patch(route('validacion-documentos.placa.update', $expEmpresa), ['placa' => 'EMP9999'])->assertForbidden();

        // Vendedor bloqueado en mutaciones administrativas incluso en categoría particular
        $this->actingAs($vendedor)->patch(route('validacion-documentos.placa.update', $expParticular), ['placa' => 'PAR9999'])->assertForbidden();
        $this->actingAs($vendedor)->patch(route('validacion-documentos.tramites-opcionales.configurar', $expParticular), [
            'requiere_transferencia_dominio' => true,
            'requiere_generar_matricula' => false,
        ])->assertForbidden();
    }

    public function test_con01_registrar_pago_credito_does_not_crash_on_venta_bloqueada(): void
    {
        Storage::fake('local');
        $rolVendedor = Role::firstOrCreate(['name' => 'Vendedor']);
        $vendedor = User::factory()->create();
        $vendedor->assignRole($rolVendedor);

        $vehiculo = $this->crearVehiculoBase('PBA2001', 'Vendido');
        $cliente = Cliente::create([
            'nombre' => 'Juan',
            'apellido' => 'Perez',
            'cedula' => '1712345678',
            'telefono' => '0999999999',
        ]);

        $venta = Venta::create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'id_cliente' => $cliente->id_cliente,
            'id_user' => $vendedor->id,
            'fecha_venta' => now(),
            'precio_base' => 25000,
            'precio_venta' => 25000,
            'estado' => 'vendido',
            'forma_pago' => 'credito',
        ]);

        $credito = Credito::create([
            'id_venta' => $venta->id_venta,
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'id_cliente' => $cliente->id_cliente,
            'user_id' => $vendedor->id,
            'monto_total' => 25000,
            'monto_inicial' => 5000,
            'monto_financiado' => 20000,
            'saldo_pendiente' => 20000,
            'numero_cuotas' => 1,
            'fecha_inicio' => now()->toDateString(),
            'fecha_vencimiento' => now()->addMonth()->toDateString(),
            'estado' => 'activo',
        ]);

        $cuota = CuotaCredito::create([
            'id_credito' => $credito->id_credito,
            'id_venta' => $venta->id_venta,
            'numero_cuota' => 1,
            'fecha_vencimiento' => now()->addMonth()->toDateString(),
            'monto_capital' => 20000,
            'monto_interes' => 0,
            'monto_mora' => 0,
            'valor_cuota' => 20000,
            'monto_pagado' => 0,
            'estado' => 'pendiente',
        ]);

        $this->actingAs($vendedor)
            ->post(route('mis-ventas.credito.pagos.store', $venta), [
                'id_cuota_credito' => $cuota->id_cuota_credito,
                'monto_pagado' => 20000,
                'metodo_pago' => 'transferencia',
                'fecha_pago' => now()->toDateString(),
                'comprobante' => UploadedFile::fake()->create('comprobante.pdf', 100, 'application/pdf'),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame('pagada', $cuota->fresh()->estado);
        $this->assertSame('cancelado', $credito->fresh()->estado);
    }

    public function test_con02_and_con04_sri_order_only_retentions_and_contabilidad_kpis_segregated(): void
    {
        Storage::fake('local');
        $rolAdmin = Role::firstOrCreate(['name' => 'Administrador']);
        $admin = User::factory()->create();
        $admin->assignRole($rolAdmin);

        $retIr = ConfiguracionRetencion::create([
            'tipo' => 'IR',
            'codigo_sri' => '312',
            'nombre' => 'Bienes',
            'porcentaje' => 1.75,
            'activo' => true,
        ]);

        $proveedor = Proveedor::create([
            'nombre' => 'Automotores SA',
            'ruc_cedula' => '1790011223001',
            'retencion_ir_id' => $retIr->id,
        ]);

        $vehiculo = $this->crearVehiculoBase('EMP5001');
        $vehiculo->update(['id_proveedor' => $proveedor->id_proveedor, 'facturado' => false]);

        $exp = ValidacionDocumento::create([
            'placa' => 'EMP5001',
            'categoria_ingreso' => 'empresa',
            'estado_revision' => 'pendiente_comprobante',
            'datos_documento' => ['placa' => 'EMP5001'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'datos_ingreso' => [
                'id_proveedor' => $proveedor->id_proveedor,
                'costo_adquisicion' => 11500,
            ],
            'subido_por' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->post(route('validacion-documentos.factura.store', $exp), [
                'documento_factura' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
                'numero_factura' => '001-001-000000123',
                'subtotal_0' => 0,
                'subtotal_iva' => 10000,
                'porcentaje_iva' => 15,
                'valor_iva' => 1500,
                'total_factura' => 11500,
                'retencion_ir_id' => $retIr->id,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // Orden SRI debe ser SOLO retención ($175.00), NO IVA compra ($1,500) + retención ($175)
        $ordenSri = OrdenPagoProveedor::query()
            ->where('expediente_id', $exp->id)
            ->where('categoria_pago', OrdenPagoProveedor::CATEGORIA_IMPUESTOS_SRI)
            ->firstOrFail();

        $this->assertEquals(175.00, (float) $ordenSri->monto);

        // Pagar orden SRI NO debe duplicar un asiento egreso adicional en asientos_contables
        $asientosAntes = AsientoContable::query()->count();
        $this->actingAs($admin)
            ->post(route('pagos-proveedores.marcar-pagado', $ordenSri), [
                'comprobante_pago' => UploadedFile::fake()->create('sri.pdf', 50, 'application/pdf'),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame($asientosAntes, AsientoContable::query()->count());
        $this->assertSame(OrdenPagoProveedor::ESTADO_PAGADO, $ordenSri->fresh()->estado);

        // Verificar que ContabilidadService respeta aplicar_retencion_proveedor_default = false
        $asientoSinRet = app(ContabilidadService::class)->registrarDesdeModulo([
            'tipo_movimiento' => 'cxp',
            'origen_modulo' => 'Pago a Proveedores',
            'referencia_tabla' => 'test_sin_ret',
            'referencia_id' => 999,
            'id_proveedor' => $proveedor->id_proveedor,
            'aplicar_retencion_proveedor_default' => false,
            'total_factura' => 500,
            'estado' => 'pendiente',
        ]);
        $this->assertEquals(0.0, (float) $asientoSinRet->valor_retencion_ir);
        $this->assertEquals(500.0, (float) $asientoSinRet->total_neto_a_pagar);
    }

    public function test_con03_costo_vehiculo_service_does_not_duplicate_alistamiento_services(): void
    {
        $vehiculo = $this->crearVehiculoBase('PBA3001');
        $admin = User::factory()->create();

        SolicitudCompraAlistamiento::create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'placa_referencia' => $vehiculo->id_vehiculo,
            'solicitante_user_id' => $admin->id,
            'categoria_solicitud' => 'servicio',
            'tipo_orden' => 'pintura',
            'items_faltantes' => ['Pintura parcial'],
            'descripcion_solicitud' => 'Pintura parcial',
            'estado' => 'comprado',
            'costo_real' => 350.00,
            'comprado_en' => now(),
        ]);

        CostoVehiculoService::sincronizarDesdeModulosExternos($vehiculo);

        $this->assertSame(
            0,
            CostoVehiculo::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->where('modulo_origen', 'Compras')
                ->count(),
        );
    }

    public function test_con05_subir_factura_venta_uses_nombre_apellido_and_deterministic_reference(): void
    {
        Storage::fake('local');
        $rolAdmin = Role::firstOrCreate(['name' => 'Administrador']);
        $admin = User::factory()->create();
        $admin->assignRole($rolAdmin);

        $vehiculo = $this->crearVehiculoBase('PBA4001', 'Vendido');
        $cliente = Cliente::create([
            'nombre' => 'Maria',
            'apellido' => 'Lopez',
            'cedula' => '1722334455',
            'telefono' => '0988888888',
        ]);

        $venta = Venta::create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'id_cliente' => $cliente->id_cliente,
            'id_user' => $admin->id,
            'fecha_venta' => now(),
            'precio_base' => 23000,
            'precio_venta' => 23000,
            'estado' => 'vendido',
            'forma_pago' => 'contado',
        ]);

        $this->actingAs($admin)
            ->post(route('vehiculos.subir-factura-venta', $vehiculo), [
                'archivo_factura' => UploadedFile::fake()->create('factura_venta.pdf', 100, 'application/pdf'),
                'numero_factura' => '001-002-000000055',
                'total_factura' => 23000,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $asiento = AsientoContable::query()
            ->where('referencia_tabla', 'ventas_facturas')
            ->where('referencia_id', $venta->id_venta)
            ->firstOrFail();

        $this->assertSame('Maria Lopez', $asiento->nombre_pagador);
        $this->assertSame('ingreso', $asiento->tipo_movimiento);
    }

    public function test_bd03_movimientos_vehiculos_accepts_null_id_usuario(): void
    {
        $vehiculo = $this->crearVehiculoBase('PBA6001');
        $tipo = Tipo_movimiento::firstOrCreate(['nombre' => 'Alerta Automática']);

        $mov = Movimientos_vehiculo::create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'id_tipo_movimiento' => $tipo->id_tipo_movimiento,
            'id_usuario' => null,
            'descripcion' => 'Movimiento generado por comando cron sin usuario.',
            'fecha_movimiento' => now(),
        ]);

        $this->assertNull($mov->fresh()->id_usuario);
    }
}

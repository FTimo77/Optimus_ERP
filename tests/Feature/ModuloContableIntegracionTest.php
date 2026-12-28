<?php

namespace Tests\Feature;

use App\Models\AsientoContable;
use App\Models\ConfiguracionRetencion;
use App\Models\Proveedor;
use App\Models\User;
use App\Services\ContabilidadService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ModuloContableIntegracionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_cinco_modulos_se_registran_idempotentemente_con_retenciones_y_suman_en_kpis(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $retIr = ConfiguracionRetencion::query()->where('tipo', 'IR')->where('porcentaje', 1.75)->firstOrFail();
        $retIva = ConfiguracionRetencion::query()->where('tipo', 'IVA')->where('porcentaje', 30.00)->firstOrFail();

        $proveedor = Proveedor::create([
            'tipo' => 'Repuestos',
            'ruc_cedula' => '1790012345001',
            'cedula' => '1790012345001',
            'nombre' => 'Repuestos Andes S.A.',
            'telefono' => '0999999999',
            'direccion' => 'Av. Principal',
            'retencion_ir_id' => $retIr->id,
            'retencion_iva_id' => $retIva->id,
        ]);

        $svc = app(ContabilidadService::class);
        $this->assertSame(15.0, $svc->obtenerIvaVigente());

        // 1. Compras (con retenciones heredadas automáticamente del proveedor: sub_iva=100, iva=15, total=115, ir=1.75, ret_iva=4.50, neto=108.75)
        $svc->registrarDesdeModulo([
            'tipo_movimiento' => 'egreso',
            'origen_modulo' => 'Compras',
            'referencia_tabla' => 'solicitudes_compra_alistamiento',
            'referencia_id' => 101,
            'id_vehiculo' => 'PBA1234',
            'id_proveedor' => $proveedor->id_proveedor,
            'subtotal_iva' => 100.00,
            'estado' => 'pagado',
        ]);

        // Re-guardar mismo registro -> debe actualizar sin duplicar
        $svc->registrarDesdeModulo([
            'tipo_movimiento' => 'egreso',
            'origen_modulo' => 'Compras',
            'referencia_tabla' => 'solicitudes_compra_alistamiento',
            'referencia_id' => 101,
            'id_vehiculo' => 'PBA1234',
            'id_proveedor' => $proveedor->id_proveedor,
            'subtotal_iva' => 100.00,
            'numero_factura' => '001-001-000000101',
            'estado' => 'pagado',
        ]);

        // 2. Costos (manual, $50 sin IVA -> neto $50)
        $svc->registrarDesdeModulo([
            'tipo_movimiento' => 'egreso',
            'origen_modulo' => 'Costos',
            'referencia_tabla' => 'costos_vehiculos',
            'referencia_id' => 202,
            'id_vehiculo' => 'PBA1234',
            'total_factura' => 50.00,
            'estado' => 'pagado',
        ]);

        // 3. Alistamiento - Etapa 2 ($80 sin IVA -> neto $80)
        $svc->registrarDesdeModulo([
            'tipo_movimiento' => 'egreso',
            'origen_modulo' => 'Alistamiento - Etapa 2',
            'referencia_tabla' => 'alistamiento_preparacion_servicios',
            'referencia_id' => 303,
            'id_vehiculo' => 'PBA1234',
            'total_factura' => 80.00,
            'estado' => 'pagado',
        ]);

        // 4. Pago a Proveedores (pendiente $40 CxP)
        $svc->registrarDesdeModulo([
            'tipo_movimiento' => 'cxp',
            'origen_modulo' => 'Pago a Proveedores',
            'referencia_tabla' => 'ordenes_pago_proveedores',
            'referencia_id' => 404,
            'id_vehiculo' => 'PBA1234',
            'total_factura' => 40.00,
            'estado' => 'pendiente',
        ]);

        // 5. Validación de Documentos ($1000 pagado)
        $svc->registrarDesdeModulo([
            'tipo_movimiento' => 'egreso',
            'origen_modulo' => 'Validacion Documentos',
            'referencia_tabla' => 'pagos_vehiculos',
            'referencia_id' => 505,
            'id_vehiculo' => 'PBA1234',
            'total_factura' => 1000.00,
            'estado' => 'pagado',
        ]);

        $this->assertSame(5, AsientoContable::query()->count());

        // Verificar Libro Central y KPIs exactos:
        // Total facturado: 115 + 50 + 80 + 40 + 1000 = 1285.00
        // Total IVA: 15.00
        // Total Retenciones: 1.75 + 4.50 = 6.25
        // Total Neto Pagado: 108.75 + 50 + 80 + 1000 = 1238.75
        // Pendiente por Pagar: 40.00
        $this->actingAs($admin)
            ->get(route('contabilidad.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Contabilidad/Index')
                ->where('kpis.total_facturado', 1285)
                ->where('kpis.total_iva', 15)
                ->where('kpis.total_retenciones', 6.25)
                ->where('kpis.total_neto_pagado', 1238.75)
                ->where('kpis.pendiente_por_pagar', 40)
                ->has('asientos.data', 5)
            );
    }
}

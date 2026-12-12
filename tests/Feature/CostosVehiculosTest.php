<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Cliente;
use App\Models\Color_vehiculo;
use App\Models\CostoVehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Proveedor;
use App\Models\RegistroPago;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_combustible;
use App\Models\Transmision;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use App\Models\Venta;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CostosVehiculosTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoBase(
        string $placa,
        float $costoAdquisicion = 14000.00,
        float $precioVenta = 17500.00,
        string $estadoNombre = 'Disponible',
    ): Vehiculo {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'Toyota']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'Automóvil']);
        $pais = Pais::firstOrCreate(['nombre' => 'Japón']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'Gris']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Automática']);
        $patio = Patio::firstOrCreate(['nombre' => 'Patio Norte']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => $estadoNombre]);

        return Vehiculo::query()->create([
            'id_vehiculo' => $placa,
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'Corolla',
            'anio' => 2021,
            'motor' => "MOT{$placa}",
            'chasis' => "CHA{$placa}",
            'cilindraje' => 1800,
            'kilometraje' => 45000,
            'costo_adquisicion' => $costoAdquisicion,
            'gastos_acumulados' => 0,
            'precio_venta' => $precioVenta,
        ]);
    }

    public function test_control_de_acceso_por_roles_en_pagos_y_costos(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $vendedor = User::factory()->create();
        $vendedor->assignRole('Vendedor');

        $contabilidad = User::factory()->create();
        $contabilidad->assignRole('Contabilidad');

        $this->actingAs($vendedor)
            ->get(route('costos-vehiculos.index'))
            ->assertForbidden();

        $this->actingAs($contabilidad)
            ->get(route('costos-vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('CostosVehiculos/Index'));
    }

    public function test_registra_edita_y_elimina_gasto_manual_con_archivos_privados_kardex_y_recalculo(): void
    {
        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $proveedor = Proveedor::query()->create([
            'tipo' => 'Taller',
            'nombre' => 'Lavado Express Quito',
            'ruc_cedula' => '1799887766001',
        ]);

        $vehiculo = $this->crearVehiculoBase('PBA4100', 10000.00, 13000.00);

        // 1. Registrar gasto manual con comprobante y factura privados + OCR metadata
        $this->actingAs($admin)
            ->post(route('costos-vehiculos.store', $vehiculo->id_vehiculo), [
                'categoria' => 'Estética / Tapicería / Lavado',
                'concepto' => 'Lavado completo y pulido de faros',
                'monto' => 85.50,
                'fecha_comprobante' => '2026-12-09',
                'proveedor_id' => $proveedor->id_proveedor,
                'nombre_pagador' => 'OPTIMUS AUTOMOTRIZ S.A.',
                'numero_comprobante' => 'COMP-5501',
                'numero_factura' => '001-001-000999',
                'banco_comprobante' => 'Banco Pichincha',
                'archivo_comprobante' => UploadedFile::fake()->image('comprobante.jpg'),
                'archivo_factura' => UploadedFile::fake()->create('factura.pdf', 120, 'application/pdf'),
                'lectura_manual_forzada' => false,
                'datos_ocr_comprobante' => json_encode(['confianza' => ['monto' => 'alta']]),
                'observaciones' => 'Listo para exhibición',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $vehiculo->refresh();
        $this->assertEquals(10000.00, (float) $vehiculo->costo_adquisicion);
        $this->assertEquals(85.50, (float) $vehiculo->gastos_acumulados);

        $costo = CostoVehiculo::query()->where('id_vehiculo', 'PBA4100')->firstOrFail();
        $this->assertSame('Manual', $costo->origen_modulo);
        $this->assertNotNull($costo->ruta_comprobante);
        $this->assertNotNull($costo->ruta_factura);
        Storage::disk('local')->assertExists($costo->ruta_comprobante);
        Storage::disk('local')->assertExists($costo->ruta_factura);

        // Registro centralizado en registro_pagos y Kardex
        $this->assertDatabaseHas('registro_pagos', [
            'modulo_origen' => 'costos_vehiculos',
            'referencia_id' => $costo->id,
            'id_vehiculo' => 'PBA4100',
            'numero_comprobante' => 'COMP-5501',
        ]);
        $this->assertSame(1, Movimientos_vehiculo::query()->where('id_vehiculo', 'PBA4100')->count());

        // Descarga protegida de archivos privados
        $this->actingAs($admin)
            ->get(route('costos-vehiculos.archivo.ver', ['PBA4100', $costo->id, 'comprobante']))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->actingAs($admin)
            ->get(route('costos-vehiculos.archivo.ver', ['PBA4100', $costo->id, 'factura']))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // 2. Editar gasto manual recalcula gastos_acumulados y registra Kardex
        $this->actingAs($admin)
            ->put(route('costos-vehiculos.update', ['PBA4100', $costo->id]), [
                'categoria' => 'Estética / Tapicería / Lavado',
                'concepto' => 'Lavado completo + encerado cerámico',
                'monto' => 110.00,
                'fecha_pago' => '2026-12-09',
                'proveedor_id' => $proveedor->id_proveedor,
            ])
            ->assertRedirect();

        $this->assertEquals(110.00, (float) $vehiculo->fresh()->gastos_acumulados);
        $this->assertSame(2, Movimientos_vehiculo::query()->where('id_vehiculo', 'PBA4100')->count());

        // 3. Eliminar gasto manual limpia archivos, recalcula a 0 y registra Kardex
        $rutaComp = $costo->ruta_comprobante;
        $rutaFact = $costo->ruta_factura;

        $this->actingAs($admin)
            ->delete(route('costos-vehiculos.destroy', ['PBA4100', $costo->id]))
            ->assertRedirect();

        $this->assertEquals(0.00, (float) $vehiculo->fresh()->gastos_acumulados);
        Storage::disk('local')->assertMissing($rutaComp);
        Storage::disk('local')->assertMissing($rutaFact);
        $this->assertSame(0, RegistroPago::query()->where('modulo_origen', 'costos_vehiculos')->count());
        $this->assertSame(3, Movimientos_vehiculo::query()->where('id_vehiculo', 'PBA4100')->count());
    }

    public function test_sincroniza_compras_y_tramites_sin_duplicar_y_compara_contra_precio_venta_final(): void
    {
        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $vehiculo = $this->crearVehiculoBase('PBA4200', 12000.00, 15000.00, 'Vendido');

        // Gasto previo saldado en Compras
        SolicitudCompraAlistamiento::query()->create([
            'id_vehiculo' => 'PBA4200',
            'placa_referencia' => 'PBA4200',
            'origen' => 'Alistamiento - Etapa 1',
            'categoria_item' => 'Repuesto',
            'items_faltantes' => [
                ['categoria' => 'Repuesto', 'item' => 'Pastillas de frenos', 'motivo' => 'Desgaste', 'detalle' => ''],
            ],
            'monto_final' => 140.00,
            'numero_factura' => '001-002-000300',
            'estado' => 'comprado',
            'saldado_por_user_id' => $admin->id,
            'fecha_saldado' => now(),
        ]);

        // Trámite previo saldado en Validación Documental (transferencia de dominio)
        ValidacionDocumento::query()->create([
            'placa' => 'PBA4200',
            'categoria_ingreso' => 'particular',
            'ruta_documento' => 'validacion-documentos/test.jpg',
            'nombre_archivo_original' => 'test.jpg',
            'mime_type' => 'image/jpeg',
            'estado_revision' => 'aprobada',
            'subido_por' => $admin->id,
            'revisado_por' => $admin->id,
            'datos_documento' => ['placa' => 'PBA4200'],
            'datos_oficiales' => ['placa' => 'PBA4200'],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => ['id_vehiculo' => 'PBA4200', 'costo_adquisicion' => 12000],
            'requiere_transferencia_dominio' => true,
            'transferencia_dominio_saldada' => true,
            'monto_transferencia_dominio' => 160.00,
            'transferencia_dominio_saldada_en' => now(),
        ]);

        // Venta cerrada con precio final 16,000.00 (diferente al sugerido 15,000.00)
        $cliente = Cliente::query()->create([
            'nombre' => 'Carlos',
            'apellido' => 'Mendoza',
            'cedula' => '1712345678',
            'telefono' => '0991112222',
        ]);
        Venta::query()->create([
            'id_cliente' => $cliente->id_cliente,
            'id_vehiculo' => 'PBA4200',
            'id_user' => $admin->id,
            'precio_base' => 15000.00,
            'precio_acordado' => 16000.00,
            'precio_venta' => 16000.00,
            'fecha_venta' => '2026-12-09',
            'estado' => 'vendido',
        ]);

        // Abrir Index dos veces y Show una vez: NO debe duplicar gastos sincronizados
        $this->actingAs($admin)->get(route('costos-vehiculos.index'))->assertOk();
        $this->actingAs($admin)->get(route('costos-vehiculos.index'))->assertOk();

        // Costo adquisición = 12,000; Gastos = 140 + 160 = 300; Costo total = 12,300
        // Precio final venta = 16,000 -> Utilidad neta = 3,700 -> Margen = 23.13%
        $this->actingAs($admin)
            ->get(route('costos-vehiculos.show', 'PBA4200'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('CostosVehiculos/Show')
                ->where('vehiculo.costo_adquisicion', 12000)
                ->where('vehiculo.gastos_acumulados', 300)
                ->where('vehiculo.costo_total_real', 12300)
                ->where('vehiculo.precio_venta', 16000)
                ->where('vehiculo.tipo_precio_venta', 'vendido')
                ->where('vehiculo.utilidad_neta', 3700)
                ->where('vehiculo.margen_porcentaje', 23.13)
                ->has('gastos', 2));

        $this->assertSame(2, CostoVehiculo::query()->where('id_vehiculo', 'PBA4200')->count());
        $this->assertEquals(300.00, (float) $vehiculo->fresh()->gastos_acumulados);
    }
}

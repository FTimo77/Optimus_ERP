<?php

namespace Tests\Feature;

use App\Models\Movimientos_vehiculo;
use App\Models\Proveedor;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ComprasCreditoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_compra_a_credito_permite_saldar_sin_documentos_y_regularizar_posteriormente(): void
    {
        Storage::fake('local');

        $usuarioCompras = User::factory()->create(['name' => 'Operador Compras']);
        $usuarioCompras->assignRole('Compras');

        $proveedor = Proveedor::create([
            'nombre' => 'Repuestos Crédito S.A.',
            'tipo' => 'Repuestos',
        ]);

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Toyota', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Automóvil', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Japón', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Blanco', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);
        $idEstado = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'En Alistamiento', 'created_at' => now(), 'updated_at' => now()]);

        Vehiculo::create([
            'id_vehiculo' => 'PBA6600',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstado,
            'modelo' => 'Yaris',
            'anio' => 2020,
            'motor' => 'MTR6600',
            'chasis' => 'CHS6600',
            'cilindraje' => '1500',
            'costo_adquisicion' => 14000,
        ]);

        $solicitud = SolicitudCompraAlistamiento::create([
            'id_vehiculo' => 'PBA6600',
            'placa_referencia' => 'PBA6600',
            'categoria_solicitud' => SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA,
            'categoria_item' => 'Herramienta / Accesorio',
            'items_faltantes' => [['item' => 'Llave de ruedas', 'detalle' => 'Faltante']],
            'estado' => 'pendiente',
        ]);

        // 1. Sin marcar crédito: sigue exigiendo factura y comprobante
        $this->actingAs($usuarioCompras)
            ->post(route('compras.saldar', $solicitud->id), [
                'proveedor_id' => $proveedor->id_proveedor,
                'monto_final' => 35.00,
                'es_credito' => false,
            ])
            ->assertSessionHasErrors(['archivo_factura', 'archivo_comprobante']);

        // 2. Marcando crédito: permite confirmar sin factura ni comprobante y envía a Bodega
        $this->actingAs($usuarioCompras)
            ->post(route('compras.saldar', $solicitud->id), [
                'proveedor_id' => $proveedor->id_proveedor,
                'monto_final' => 35.00,
                'es_credito' => true,
            ])
            ->assertSessionHasNoErrors();

        $solicitud->refresh();
        $this->assertSame('comprado', $solicitud->estado);
        $this->assertTrue($solicitud->es_credito);
        $this->assertTrue($solicitud->docs_credito_pendientes);
        $this->assertTrue($solicitud->pendiente_recepcion_bodega);
        $this->assertNull($solicitud->ruta_factura);
        $this->assertNull($solicitud->ruta_comprobante);

        // Aparece en comprasCreditoPendientes en index()
        $this->actingAs($usuarioCompras)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $props = $page->toArray()['props'];
                $this->assertSame(1, $props['totalCreditoPendientes']);
                $this->assertTrue($props['comprasCreditoPendientes'][0]['falta_factura']);
                $this->assertTrue($props['comprasCreditoPendientes'][0]['falta_comprobante']);
            });

        // 3. Subir solo factura -> sigue pendiente comprobante
        $this->actingAs($usuarioCompras)
            ->post(route('compras.subir-docs-credito', $solicitud->id), [
                'archivo_factura' => UploadedFile::fake()->create('factura.pdf', 100, 'application/pdf'),
                'numero_factura' => '001-002-000999',
            ])
            ->assertSessionHasNoErrors();

        $solicitud->refresh();
        $this->assertNotNull($solicitud->ruta_factura);
        $this->assertTrue($solicitud->docs_credito_pendientes);
        Storage::disk('local')->assertExists($solicitud->ruta_factura);

        // 4. Subir comprobante -> queda regularizada y sale de pendientes
        $this->actingAs($usuarioCompras)
            ->post(route('compras.subir-docs-credito', $solicitud->id), [
                'archivo_comprobante' => UploadedFile::fake()->image('comprobante.jpg'),
            ])
            ->assertSessionHasNoErrors();

        $solicitud->refresh();
        $this->assertNotNull($solicitud->ruta_comprobante);
        $this->assertFalse($solicitud->docs_credito_pendientes);
        $this->assertNotNull($solicitud->docs_credito_regularizado_at);

        $mov = Movimientos_vehiculo::query()
            ->where('id_vehiculo', 'PBA6600')
            ->latest('id_movimiento')
            ->first();
        $this->assertNotNull($mov);
        $this->assertStringContainsString('regularizada con factura y comprobante', (string) $mov->descripcion);

        $this->actingAs($usuarioCompras)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $this->assertSame(0, $page->toArray()['props']['totalCreditoPendientes']);
            });
    }
}

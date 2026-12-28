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

class ComprasCreditoProveedorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_compra_a_credito_permite_confirmar_sin_docs_y_regularizar_despues(): void
    {
        Storage::fake('local');

        $usuario = User::factory()->create(['name' => 'Operador Compras']);
        $usuario->assignRole('Compras');

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Nissan', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Automóvil', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Japón', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Rojo', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);
        $idEstado = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'En Alistamiento', 'created_at' => now(), 'updated_at' => now()]);

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => 'PBA4455',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstado,
            'modelo' => 'Versa',
            'anio' => 2022,
            'motor' => 'MTR4455',
            'chasis' => 'CHS4455',
            'cilindraje' => '1600',
            'costo_adquisicion' => 14000,
        ]);

        $proveedor = Proveedor::create(['nombre' => 'Repuestos del Norte']);

        $solicitud = SolicitudCompraAlistamiento::create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'placa_referencia' => $vehiculo->id_vehiculo,
            'origen' => 'Checklist Documentos (Particular)',
            'categoria_solicitud' => SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA,
            'categoria_item' => 'Herramienta / Accesorio',
            'items_faltantes' => [['categoria' => 'Checklist Sencillo', 'item' => 'Gata', 'detalle' => 'Faltante']],
            'estado' => 'pendiente',
        ]);

        // 1. Sin marcar crédito: sigue exigiendo factura y comprobante
        $this->actingAs($usuario)
            ->post(route('compras.saldar', $solicitud->id), [
                'es_credito' => false,
                'proveedor_id' => $proveedor->id_proveedor,
                'monto_final' => 35.00,
            ])
            ->assertSessionHasErrors(['archivo_factura', 'archivo_comprobante']);

        // 2. Marcando crédito: permite confirmar sin factura ni comprobante y envía a Bodega
        $this->actingAs($usuario)
            ->post(route('compras.saldar', $solicitud->id), [
                'es_credito' => true,
                'proveedor_id' => $proveedor->id_proveedor,
                'monto_final' => 35.00,
            ])
            ->assertSessionHasNoErrors();

        $solicitud->refresh();
        $this->assertSame('comprado', $solicitud->estado);
        $this->assertTrue($solicitud->es_credito);
        $this->assertTrue($solicitud->docs_credito_pendientes);
        $this->assertNull($solicitud->docs_credito_regularizado_at);
        $this->assertTrue($solicitud->pendiente_recepcion_bodega);

        $mov = Movimientos_vehiculo::query()
            ->where('id_vehiculo', 'PBA4455')
            ->latest('id_movimiento')
            ->first();
        $this->assertNotNull($mov);
        $this->assertStringContainsString('Compra registrada a crédito con proveedor Repuestos del Norte', (string) $mov->descripcion);

        // Aparece en comprasCreditoPendientes con ambos faltantes
        $this->actingAs($usuario)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $props = $page->toArray()['props'];
                $this->assertSame(1, $props['totalCreditoPendientes']);
                $this->assertTrue($props['comprasCreditoPendientes'][0]['falta_factura']);
                $this->assertTrue($props['comprasCreditoPendientes'][0]['falta_comprobante']);
            });

        // 3. Subir solo factura -> sigue pendiente comprobante
        $this->actingAs($usuario)
            ->post(route('compras.subir-docs-credito', $solicitud->id), [
                'archivo_factura' => UploadedFile::fake()->create('factura.pdf', 50, 'application/pdf'),
                'numero_factura' => '001-002-000999',
            ])
            ->assertSessionHasNoErrors();

        $solicitud->refresh();
        $this->assertTrue($solicitud->docs_credito_pendientes);
        $this->assertNotNull($solicitud->ruta_factura);
        $this->assertNull($solicitud->ruta_comprobante);

        // 4. Subir comprobante -> regularizada completamente
        $this->actingAs($usuario)
            ->post(route('compras.subir-docs-credito', $solicitud->id), [
                'archivo_comprobante' => UploadedFile::fake()->create('comprobante.pdf', 50, 'application/pdf'),
            ])
            ->assertSessionHasNoErrors();

        $solicitud->refresh();
        $this->assertFalse($solicitud->docs_credito_pendientes);
        $this->assertNotNull($solicitud->docs_credito_regularizado_at);

        $this->actingAs($usuario)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $this->assertSame(0, $page->toArray()['props']['totalCreditoPendientes']);
            });
    }
}

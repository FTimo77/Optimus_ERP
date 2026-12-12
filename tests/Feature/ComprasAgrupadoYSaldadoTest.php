<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Proveedor;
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

class ComprasAgrupadoYSaldadoTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculo(string $placa, float $costoInicial = 15000.00): Vehiculo
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'Toyota']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'Automóvil']);
        $pais = Pais::firstOrCreate(['nombre' => 'Japón']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'Rojo']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Automática']);
        $patio = Patio::firstOrCreate(['nombre' => 'Alistamiento']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'En Alistamiento']);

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
            'anio' => 2022,
            'motor' => 'MOT'.$placa,
            'chasis' => 'CHA'.$placa,
            'cilindraje' => 1800,
            'kilometraje' => 22000,
            'costo_adquisicion' => $costoInicial,
            'precio_venta' => 19000,
        ]);
    }

    public function test_compras_agrupa_por_vehiculo_y_salda_con_archivos_privados_costo_kardex_y_notificacion(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $this->seed(RolesAndPermissionsSeeder::class);

        $comprador = User::factory()->create();
        $comprador->assignRole('Compras');

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $proveedor = Proveedor::query()->create([
            'tipo' => 'Repuestos',
            'nombre' => 'Repuestos Automotrices Quito',
            'ruc_cedula' => '1799887766001',
        ]);

        $v1 = $this->crearVehiculo('PBA8100', 15000.00);
        $v2 = $this->crearVehiculo('PBA8200', 12000.00);

        $sol1 = SolicitudCompraAlistamiento::query()->create([
            'id_vehiculo' => $v1->id_vehiculo,
            'placa_referencia' => $v1->id_vehiculo,
            'solicitante_user_id' => $alistador->id,
            'origen' => 'Alistamiento - Etapa 1',
            'categoria_item' => 'Fluidos',
            'tipo_orden' => 'fluidos',
            'items_faltantes' => [
                ['categoria' => 'Fluidos', 'item' => 'Cambio de aceite', 'motivo' => 'Etapa 1', 'detalle' => '5W-30'],
            ],
            'estado' => 'pendiente',
        ]);

        $sol2 = SolicitudCompraAlistamiento::query()->create([
            'id_vehiculo' => $v1->id_vehiculo,
            'placa_referencia' => $v1->id_vehiculo,
            'solicitante_user_id' => $alistador->id,
            'origen' => 'Alistamiento - Etapa 1',
            'categoria_item' => 'Placa',
            'tipo_orden' => 'placa',
            'items_faltantes' => [
                ['categoria' => 'Placa', 'item' => 'Reposición de placa', 'motivo' => 'Mal estado', 'detalle' => ''],
            ],
            'estado' => 'pendiente',
        ]);

        SolicitudCompraAlistamiento::query()->create([
            'id_vehiculo' => $v2->id_vehiculo,
            'placa_referencia' => $v2->id_vehiculo,
            'solicitante_user_id' => $alistador->id,
            'origen' => 'Alistamiento - Etapa 1',
            'categoria_item' => 'Repuesto',
            'monto_final' => 80.00,
            'items_faltantes' => [
                ['categoria' => 'Repuesto', 'item' => 'Antena', 'motivo' => 'Etapa 1', 'detalle' => ''],
            ],
            'estado' => 'comprado',
        ]);

        // 1) Verifica agrupación y orden: v1 (2 pendientes) aparece primero, v2 (0 pendientes) después
        $this->actingAs($comprador)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Compras/Index')
                ->has('vehiculos', 2)
                ->where('vehiculos.0.placa', 'PBA8100')
                ->where('vehiculos.0.total_pendientes', 2)
                ->where('vehiculos.0.total_saldados', 0)
                ->where('vehiculos.1.placa', 'PBA8200')
                ->where('vehiculos.1.total_pendientes', 0)
                ->where('vehiculos.1.total_saldados', 1)
            );

        // 2) Saldar sin factura ni comprobante falla validación
        $this->actingAs($comprador)
            ->post(route('compras.saldar', $sol1->id), [
                'proveedor_id' => $proveedor->id_proveedor,
                'monto_final' => 45.50,
            ])
            ->assertSessionHasErrors(['archivo_factura', 'archivo_comprobante']);

        // 3) Saldar primera solicitud de v1 (aún queda 1 pendiente -> NO notifica cierre total a Alistamiento todavía)
        $this->actingAs($comprador)
            ->post(route('compras.saldar', $sol1->id), [
                'proveedor_id' => $proveedor->id_proveedor,
                'monto_final' => 45.50,
                'numero_factura' => '001-002-000010',
                'archivo_factura' => UploadedFile::fake()->create('factura1.pdf', 120, 'application/pdf'),
                'archivo_comprobante' => UploadedFile::fake()->image('comprobante1.jpg'),
            ])
            ->assertRedirect();

        $sol1->refresh();
        $this->assertSame('comprado', $sol1->estado);
        $this->assertEquals(45.50, (float) $sol1->monto_final);
        $this->assertNotNull($sol1->ruta_factura);
        $this->assertNotNull($sol1->ruta_comprobante);
        Storage::disk('local')->assertExists($sol1->ruta_factura);
        Storage::disk('local')->assertExists($sol1->ruta_comprobante);
        Storage::disk('public')->assertMissing($sol1->ruta_factura);

        // Rutas protegidas sirven ambos archivos con X-Content-Type-Options: nosniff
        $this->actingAs($comprador)
            ->get(route('compras.archivo.ver', [$sol1->id, 'factura']))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->actingAs($comprador)
            ->get(route('compras.archivo.ver', [$sol1->id, 'comprobante']))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertEquals(15000.00, (float) $v1->fresh()->costo_adquisicion);
        $this->assertEquals(45.50, (float) $v1->fresh()->gastos_acumulados);
        $this->assertSame(0, $alistador->unreadNotifications()->count());

        // 4) Saldar segunda solicitud de v1 -> total_pendientes llega a 0 -> notifica a Alistamiento
        $this->actingAs($comprador)
            ->post(route('compras.saldar', $sol2->id), [
                'proveedor_id' => $proveedor->id_proveedor,
                'monto_final' => 30.00,
                'numero_factura' => '001-002-000011',
                'archivo_factura' => UploadedFile::fake()->create('factura2.pdf', 120, 'application/pdf'),
                'archivo_comprobante' => UploadedFile::fake()->image('comprobante2.png'),
            ])
            ->assertRedirect();

        $this->assertEquals(15000.00, (float) $v1->fresh()->costo_adquisicion);
        $this->assertEquals(75.50, (float) $v1->fresh()->gastos_acumulados);
        $this->assertSame(
            2,
            Movimientos_vehiculo::query()->where('id_vehiculo', $v1->id_vehiculo)->count(),
        );
        $this->assertSame(1, $alistador->unreadNotifications()->count());
        $this->assertStringContainsString('PBA8100', $alistador->unreadNotifications()->first()->data['titulo']);
    }
}

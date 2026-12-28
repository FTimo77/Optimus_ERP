<?php

namespace Tests\Feature;

use App\Models\BodegaElemento;
use App\Models\BodegaKardex;
use App\Models\Estado_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StockPermanenteBodegaVentaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_venta_libera_repuesto_a_bodega_permanente_y_compras_detecta_y_reasigna_sin_comprar(): void
    {
        $usuarioAdmin = User::factory()->create(['name' => 'Admin Prueba']);
        $usuarioAdmin->assignRole('Administrador');

        $usuarioCompras = User::factory()->create(['name' => 'Operador Compras']);
        $usuarioCompras->assignRole('Compras');

        $usuarioBodega = User::factory()->create(['name' => 'Operador Bodega']);
        $usuarioBodega->assignRole('Bodega');

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Chevrolet', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Automóvil', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Ecuador', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Plata', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);
        $idEstado = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Disponible', 'created_at' => now(), 'updated_at' => now()]);

        $vehiculoOrigen = Vehiculo::create([
            'id_vehiculo' => 'PBA7100',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstado,
            'modelo' => 'Sail 1.4',
            'anio' => 2019,
            'motor' => 'MTR7100',
            'chasis' => 'CHS7100',
            'cilindraje' => '1400',
            'costo_adquisicion' => 9500,
        ]);

        Vehiculo::create([
            'id_vehiculo' => 'PBA7200',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstado,
            'modelo' => 'Sail',
            'anio' => 2020,
            'motor' => 'MTR7200',
            'chasis' => 'CHS7200',
            'cilindraje' => '1400',
            'costo_adquisicion' => 10200,
        ]);

        Vehiculo::create([
            'id_vehiculo' => 'PBA7300',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstado,
            'modelo' => 'D-Max',
            'anio' => 2021,
            'motor' => 'MTR7300',
            'chasis' => 'CHS7300',
            'cilindraje' => '2500',
            'costo_adquisicion' => 24000,
        ]);

        // Solicitud de repuesto en vehículo origen (aún no despachada)
        $solOrigen = SolicitudCompraAlistamiento::create([
            'id_vehiculo' => 'PBA7100',
            'placa_referencia' => 'PBA7100',
            'categoria_solicitud' => SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA,
            'categoria_item' => 'Repuesto',
            'items_faltantes' => [['item' => 'Gata hidráulica', 'detalle' => 'Faltante']],
            'estado' => 'comprado',
            'pendiente_recepcion_bodega' => true,
        ]);

        // Solicitud de servicio (NO debe liberarse a stock permanente)
        $solServicio = SolicitudCompraAlistamiento::create([
            'id_vehiculo' => 'PBA7100',
            'placa_referencia' => 'PBA7100',
            'categoria_solicitud' => SolicitudCompraAlistamiento::CATEGORIA_SERVICIO,
            'categoria_item' => 'Lavandería',
            'items_faltantes' => [['item' => 'Lavado completo']],
            'estado' => 'pendiente',
        ]);

        // 1. Mientras el vehículo está Disponible NO libera
        $liberadosAntes = DB::transaction(
            static fn (): int => SolicitudCompraAlistamiento::liberarRepuestosPorVenta($vehiculoOrigen, $usuarioAdmin),
        );
        $this->assertSame(0, $liberadosAntes);

        // Al pasar a estado Vendido sí libera automáticamente
        $estadoVendido = Estado_vehiculo::firstOrCreate(['nombre' => 'Vendido']);
        $vehiculoOrigen->update(['id_estado' => $estadoVendido->id_estado]);

        $liberados = DB::transaction(
            static fn (): int => SolicitudCompraAlistamiento::liberarRepuestosPorVenta($vehiculoOrigen, $usuarioAdmin),
        );

        $this->assertSame(1, $liberados);

        $solOrigen->refresh();
        $this->assertSame('PBA7100', $solOrigen->id_vehiculo);
        $this->assertSame('PBA7100', $solOrigen->placa_referencia);
        $this->assertTrue($solOrigen->desvinculado_logico);
        $this->assertSame('vehiculo_vendido', $solOrigen->motivo_desvinculacion);
        $this->assertNotNull($solOrigen->desvinculado_at);
        $this->assertTrue($solOrigen->disponible_bodega_permanente);
        $this->assertSame('Chevrolet Sail 1.4', $solOrigen->modelo_referencia);

        $solServicio->refresh();
        $this->assertFalse((bool) $solServicio->desvinculado_logico);
        $this->assertFalse((bool) $solServicio->disponible_bodega_permanente);

        $this->assertTrue(
            Movimientos_vehiculo::query()
                ->where('id_vehiculo', 'PBA7100')
                ->where('descripcion', 'like', '%Gata hidráulica%')
                ->exists(),
        );

        // 2. Bodega muestra el ítem en stockPermanente
        $this->actingAs($usuarioBodega)
            ->get(route('bodega.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($solOrigen): void {
                $props = $page->toArray()['props'];
                $this->assertSame(1, $props['resumen']['stock_permanente_count']);
                $this->assertCount(1, $props['stockPermanente']);
                $this->assertSame($solOrigen->id, $props['stockPermanente'][0]['id']);
                $this->assertSame('PBA7100', $props['stockPermanente'][0]['placa_origen']);
                $this->assertSame('Chevrolet Sail 1.4', $props['stockPermanente'][0]['modelo_referencia']);
            });

        // 3. Nuevas solicitudes: una compatible (Chevrolet Sail) y otra incompatible (Chevrolet D-Max)
        $solDestino = SolicitudCompraAlistamiento::create([
            'id_vehiculo' => 'PBA7200',
            'placa_referencia' => 'PBA7200',
            'categoria_solicitud' => SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA,
            'categoria_item' => 'Herramienta',
            'items_faltantes' => [['item' => 'Gata hidraulica', 'detalle' => 'Sin acento']],
            'estado' => 'pendiente',
        ]);

        SolicitudCompraAlistamiento::create([
            'id_vehiculo' => 'PBA7300',
            'placa_referencia' => 'PBA7300',
            'categoria_solicitud' => SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA,
            'categoria_item' => 'Herramienta',
            'items_faltantes' => [['item' => 'Gata hidráulica']],
            'estado' => 'pendiente',
        ]);

        $this->actingAs($usuarioCompras)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($solOrigen, $solDestino): void {
                $vehiculos = collect($page->toArray()['props']['vehiculos'])->keyBy('placa');

                // El vehículo origen no cuenta la desvinculada como pendiente
                $this->assertSame(0, $vehiculos['PBA7100']['total_pendientes']);

                // Sail sí detecta coincidencia
                $solSail = collect($vehiculos['PBA7200']['solicitudes'])->firstWhere('id', $solDestino->id);
                $this->assertCount(1, $solSail['coincidencias_bodega']);
                $this->assertSame($solOrigen->id, $solSail['coincidencias_bodega'][0]['id']);

                // D-Max NO debe detectar coincidencia falsa por compartir marca
                $solDmax = $vehiculos['PBA7300']['solicitudes'][0];
                $this->assertCount(0, $solDmax['coincidencias_bodega']);
            });

        // 4. Reasignación en 1 clic desde Compras sin generar nueva compra
        $this->actingAs($usuarioCompras)
            ->post(route('compras.asignar-desde-bodega', $solDestino->id), [
                'item_bodega_id' => $solOrigen->id,
            ])
            ->assertSessionHasNoErrors();

        $solOrigen->refresh();
        $solDestino->refresh();

        $this->assertFalse($solOrigen->disponible_bodega_permanente);
        $this->assertSame('PBA7200', $solOrigen->vehiculo_reasignado_id);
        $this->assertSame('PBA7100', $solOrigen->id_vehiculo);

        $this->assertSame('asignado_bodega', $solDestino->estado);
        $this->assertTrue($solDestino->pendiente_recepcion_bodega);
        $this->assertFalse($solDestino->recibido_bodega);
        $this->assertNull($solDestino->monto_final);

        $this->assertTrue(
            Movimientos_vehiculo::query()
                ->where('id_vehiculo', 'PBA7200')
                ->where('descripcion', 'like', '%stock permanente de Bodega%')
                ->exists(),
        );

        // Notificación enviada a Bodega
        $this->assertGreaterThanOrEqual(1, $usuarioBodega->notifications()->count());

        // Ya no debe aparecer en stock permanente ni como pendiente
        $this->actingAs($usuarioCompras)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $vehiculos = collect($page->toArray()['props']['vehiculos'])->keyBy('placa');
                $this->assertSame(0, $vehiculos['PBA7200']['total_pendientes']);
                $this->assertSame(1, $vehiculos['PBA7200']['total_saldados']);
            });
    }

    public function test_bodega_index_sincroniza_vehiculos_vendidos_y_no_libera_repuestos_despachados(): void
    {
        $usuarioBodega = User::factory()->create(['name' => 'Operador Bodega']);
        $usuarioBodega->assignRole('Bodega');

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Toyota', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Camioneta', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Ecuador', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Blanco', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Diésel', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);
        $idEstadoVendido = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Vendido', 'created_at' => now(), 'updated_at' => now()]);

        Vehiculo::create([
            'id_vehiculo' => 'PBA7400',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstadoVendido,
            'modelo' => 'Hilux',
            'anio' => 2022,
            'motor' => 'MTR7400',
            'chasis' => 'CHS7400',
            'cilindraje' => '2400',
            'costo_adquisicion' => 35000,
        ]);

        // 1. Repuesto comprado pero NO despachado -> debe liberarse en el barrido
        $solSinDespachar = SolicitudCompraAlistamiento::create([
            'id_vehiculo' => 'PBA7400',
            'placa_referencia' => 'PBA7400',
            'categoria_solicitud' => SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA,
            'categoria_item' => 'Repuesto',
            'items_faltantes' => [['item' => 'Espejo retrovisor']],
            'estado' => 'comprado',
            'pendiente_recepcion_bodega' => true,
        ]);

        // 2. Repuesto con estado explícito despachado -> NO debe liberarse
        $solDespachado = SolicitudCompraAlistamiento::create([
            'id_vehiculo' => 'PBA7400',
            'placa_referencia' => 'PBA7400',
            'categoria_solicitud' => SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA,
            'categoria_item' => 'Herramienta',
            'items_faltantes' => [['item' => 'Llave de ruedas']],
            'estado' => 'despachado',
        ]);

        // 3. Repuesto recibido en Bodega y ya despachado físicamente vía BodegaElemento (en_custodia = false) -> NO debe liberarse
        $solDespachadoFisico = SolicitudCompraAlistamiento::create([
            'id_vehiculo' => 'PBA7400',
            'placa_referencia' => 'PBA7400',
            'categoria_solicitud' => SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA,
            'categoria_item' => 'Repuesto',
            'items_faltantes' => [['item' => 'Faro delantero']],
            'estado' => 'comprado',
            'recibido_bodega' => true,
            'pendiente_recepcion_bodega' => false,
        ]);

        $elemento = BodegaElemento::create([
            'id_vehiculo' => 'PBA7400',
            'nombre' => 'Faro delantero',
            'categoria' => 'Repuesto',
            'cantidad' => 1,
            'estado_fisico' => 'Bueno',
            'en_custodia' => false,
            'ubicacion_actual' => 'En Vehículo / Patio',
        ]);

        BodegaKardex::create([
            'bodega_elemento_id' => $elemento->id,
            'id_vehiculo' => 'PBA7400',
            'user_id' => $usuarioBodega->id,
            'tipo_movimiento' => 'Ingreso por Compra',
            'cantidad' => 1,
            'stock_anterior' => 0,
            'stock_nuevo' => 1,
            'motivo' => "Recepción física de compra (Solicitud #{$solDespachadoFisico->id} · Placa PBA7400)",
        ]);

        // Visitar Bodega dispara el barrido de seguridad
        $this->actingAs($usuarioBodega)
            ->get(route('bodega.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($solSinDespachar): void {
                $props = $page->toArray()['props'];
                $this->assertSame(1, $props['resumen']['stock_permanente_count']);
                $this->assertCount(1, $props['stockPermanente']);
                $this->assertSame($solSinDespachar->id, $props['stockPermanente'][0]['id']);
                $this->assertSame('PBA7400', $props['stockPermanente'][0]['placa_origen']);
                $this->assertCount(0, collect($props['recepcionesPendientesCompra'])->where('id', $solSinDespachar->id));
            });

        $solSinDespachar->refresh();
        $this->assertTrue($solSinDespachar->desvinculado_logico);
        $this->assertTrue($solSinDespachar->disponible_bodega_permanente);
        $this->assertFalse($solSinDespachar->pendiente_recepcion_bodega);
        $this->assertSame('PBA7400', $solSinDespachar->id_vehiculo);

        $solDespachado->refresh();
        $this->assertFalse($solDespachado->desvinculado_logico);
        $this->assertFalse($solDespachado->disponible_bodega_permanente);

        $solDespachadoFisico->refresh();
        $this->assertFalse($solDespachadoFisico->desvinculado_logico);
        $this->assertFalse($solDespachadoFisico->disponible_bodega_permanente);
    }
}

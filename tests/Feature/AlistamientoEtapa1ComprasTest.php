<?php

namespace Tests\Feature;

use App\Models\AlistamientoServicioFijo;
use App\Models\AlistamientoTapiceriaPieza;
use App\Models\AlistamientoVehiculo;
use App\Models\CatalogoRepuestoAlistamiento;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Proveedor;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_combustible;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\CatalogoAlistamientoEtapa1Seeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AlistamientoEtapa1ComprasTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoEnAlistamiento(string $placa = 'PBA7100'): Vehiculo
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'Nissan']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'Sedán']);
        $pais = Pais::firstOrCreate(['nombre' => 'México']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'Azul']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Manual']);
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
            'metodo_ingreso' => 'particular',
            'modelo' => 'Versa',
            'anio' => 2022,
            'motor' => 'MOT'.$placa,
            'chasis' => 'CHA'.$placa,
            'cilindraje' => 1600,
            'kilometraje' => 32000,
            'costo_adquisicion' => 13500,
            'precio_venta' => 16200,
        ]);
    }

    public function test_seeder_y_creacion_dinamica_en_catalogo_y_validacion_estado_llanta(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(CatalogoAlistamientoEtapa1Seeder::class);

        $this->assertSame(
            28,
            CatalogoRepuestoAlistamiento::query()->where('categoria', 'repuesto')->count(),
        );
        $this->assertSame(
            8,
            CatalogoRepuestoAlistamiento::query()->where('categoria', 'accesorio')->count(),
        );

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        // Crear nuevo repuesto dinámico en BD desde el buscador
        $res = $this->actingAs($alistador)->postJson(route('alistamiento.catalogo-repuestos.store'), [
            'nombre' => 'Sensor de oxígeno',
            'categoria' => 'repuesto',
        ]);
        $res->assertOk()->assertJsonPath('item.nombre', 'Sensor de oxígeno');

        $vehiculo = $this->crearVehiculoEnAlistamiento('PBA7101');

        // Si selecciona Llantas exteriores sin estado_llanta, debe fallar validación
        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa1.guardar', $vehiculo->id_vehiculo), [
                'inspeccion' => [
                    'repuestos' => [
                        [
                            'nombre' => 'Llantas exteriores',
                            'cantidad' => 2,
                            'requiere_estado_llanta' => true,
                            'estado_llanta' => '',
                        ],
                    ],
                ],
            ])
            ->assertSessionHasErrors(['inspeccion.repuestos.0.estado_llanta']);
    }

    public function test_guardar_etapa1_genera_automaticamente_solicitudes_en_compras_y_notifica(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(CatalogoAlistamientoEtapa1Seeder::class);

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $comprador = User::factory()->create();
        $comprador->assignRole('Compras');

        $proveedorVolantes = Proveedor::query()->create([
            'tipo' => 'Taller_Externo',
            'nombre' => 'Tapicería Volantes Express',
            'ruc_cedula' => '1790011223001',
        ]);

        // Parametrizar proveedor y valor fijo en Volante + tarifa por pieza en Tapicería
        AlistamientoServicioFijo::query()
            ->where('clave', 'volante')
            ->update([
                'proveedor_id' => $proveedorVolantes->id_proveedor,
                'valor_fijo' => 35.00,
            ]);

        AlistamientoTapiceriaPieza::query()
            ->whereIn('clave', ['asiento_conductor', 'techo'])
            ->update([
                'proveedor_id' => $proveedorVolantes->id_proveedor,
                'tarifa_unitaria_proveedor' => 25.00,
            ]);

        $vehiculo = $this->crearVehiculoEnAlistamiento('PBA7200');
        AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'placa_referencia' => $vehiculo->id_vehiculo,
            'estado' => 'pendiente',
            'checklist_verificacion' => [],
        ]);

        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa1.guardar', $vehiculo->id_vehiculo), [
                'inspeccion' => [
                    'cambio_aceite' => true,
                    'refrigerante' => false,
                    'estado_placa' => 'mal_estado',
                    'placa_observacion' => 'Placa delantera doblada',
                    'requiere_tapiceria' => true,
                    'tapiceria_cantidad_piezas' => 2,
                    'tapiceria_piezas_claves' => ['asiento_conductor', 'techo'],
                    'requiere_volante' => true,
                    'requiere_plasticos' => true,
                    'plasticos_detalle' => 'Consola central',
                    'requiere_tapacubos' => true,
                    'tapacubos_cantidad' => 4,
                    'repuestos' => [
                        [
                            'nombre' => 'Llantas exteriores',
                            'cantidad' => 2,
                            'requiere_estado_llanta' => true,
                            'estado_llanta' => 'desgastada_lisa',
                            'observacion' => 'Delanteras',
                        ],
                    ],
                    'accesorios' => [
                        [
                            'nombre' => 'Neblineros',
                            'cantidad' => 1,
                            'observacion' => 'Juego frontal',
                        ],
                    ],
                ],
            ])
            ->assertRedirect();

        $solicitudes = SolicitudCompraAlistamiento::query()
            ->where('id_vehiculo', 'PBA7200')
            ->where('origen', 'Alistamiento - Etapa 1')
            ->get();

        // 7 órdenes: Fluidos (aceite), Placa, Tapicería, Volante, Plásticos, Tapacubos, Repuesto (llantas), Accesorio (neblineros) => 8 órdenes
        $this->assertCount(8, $solicitudes);

        $ordenPlaca = $solicitudes->firstWhere('tipo_orden', 'placa');
        $this->assertNotNull($ordenPlaca);
        $this->assertNull($ordenPlaca->proveedor_id);

        $ordenVolante = $solicitudes->firstWhere('tipo_orden', 'volante');
        $this->assertNotNull($ordenVolante);
        $this->assertSame($proveedorVolantes->id_proveedor, $ordenVolante->proveedor_id);
        $this->assertEquals(35.00, (float) $ordenVolante->monto_estimado);

        $ordenTapiceria = $solicitudes->firstWhere('tipo_orden', 'tapiceria');
        $this->assertNotNull($ordenTapiceria);
        $this->assertEquals(50.00, (float) $ordenTapiceria->monto_estimado);

        $ordenTapacubos = $solicitudes->firstWhere('tipo_orden', 'tapacubos');
        $this->assertNotNull($ordenTapacubos);
        $this->assertNull($ordenTapacubos->proveedor_id);

        $this->assertGreaterThanOrEqual(1, $comprador->unreadNotifications()->count());
    }
}

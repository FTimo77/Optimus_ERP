<?php

namespace Tests\Feature;

use App\Http\Controllers\InventarioVehiculoController;
use App\Models\Clase_Vehiculo;
use App\Models\Cliente;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Servicio;
use App\Models\Tipo_combustible;
use App\Models\TipoCliente;
use App\Models\TipoContrato;
use App\Models\TipoVehiculo;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use App\Models\Venta;
use App\Services\Inventario\CompletarFichaMatriculaNuevoService;
use App\Services\Inventario\CustodiaDocumentosService;
use App\Services\Inventario\InventarioConsultaService;
use App\Services\Inventario\MultasPagosVehiculoService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AlertaTraspasoPostventaTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoVendido(
        string $placa,
        TipoContrato $contrato,
        int $diasDesdeVenta,
        User $vendedor,
        Cliente $comprador,
    ): Vehiculo {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'HYUNDAI']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'AUTOMOVIL']);
        $pais = Pais::firstOrCreate(['nombre' => 'COREA']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'PLATA']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'GASOLINA']);
        $trans = Transmision::firstOrCreate(['nombre' => 'MANUAL']);
        $tipoVeh = TipoVehiculo::firstOrCreate(['nombre' => 'SEDAN']);
        $serv = Servicio::firstOrCreate(['nombre' => 'PARTICULAR']);
        $patio = Patio::firstOrCreate(['nombre' => 'Patio Matriz']);
        $estadoVendido = Estado_vehiculo::firstOrCreate(['nombre' => 'Vendido']);

        $vehiculo = Vehiculo::query()->create([
            'id_vehiculo' => $placa,
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_tipo_vehiculo' => $tipoVeh->id_tipo_vehiculo,
            'id_servicio' => $serv->id_servicio,
            'id_tipo_contrato' => $contrato->id_tipo_contrato,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estadoVendido->id_estado,
            'modelo' => 'ACCENT',
            'anio' => 2021,
            'chasis' => "CHS{$placa}",
            'motor' => "MTR{$placa}",
            'cilindraje' => '1600',
            'kilometraje' => 40000,
            'costo_adquisicion' => 12000,
            'precio_venta' => 14500,
        ]);

        Venta::query()->create([
            'id_cliente' => $comprador->id_cliente,
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'id_user' => $vendedor->id,
            'fecha_venta' => now()->subDays($diasDesdeVenta)->format('Y-m-d'),
            'precio_venta' => 14500,
            'estado' => 'aprobada',
        ]);

        return $vehiculo;
    }

    public function test_alerta_30_dias_aplica_solo_a_contrato_propio_y_desaparece_al_confirmar(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administracion');

        $tipoCliente = TipoCliente::firstOrCreate(['nombre' => 'Comprador']);
        $comprador = Cliente::query()->create([
            'id_tipo_cliente' => $tipoCliente->id_tipo_cliente,
            'nombre' => 'CARLOS',
            'apellido' => 'PEREZ',
            'cedula' => '1712345678',
            'telefono' => '0999999999',
        ]);

        $contratoPropio = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );
        $contratoPoder = TipoContrato::firstOrCreate(
            ['nombre' => 'Poder'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        // 1. Contrato Propio vendido hace 35 días -> DEBE disparar alerta
        $vehAlerta = $this->crearVehiculoVendido('PTV3501', $contratoPropio, 35, $admin, $comprador);
        // 2. Poder vendido hace 45 días -> NO debe disparar alerta
        $this->crearVehiculoVendido('PTV4502', $contratoPoder, 45, $admin, $comprador);
        // 3. Contrato Propio vendido hace 15 días -> NO debe disparar alerta
        $this->crearVehiculoVendido('PTV1503', $contratoPropio, 15, $admin, $comprador);

        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $page->component('Vehiculos/Inventario');
                $vehiculos = collect($page->toArray()['props']['vehiculos']);

                $v1 = $vehiculos->firstWhere('id_vehiculo', 'PTV3501');
                $v2 = $vehiculos->firstWhere('id_vehiculo', 'PTV4502');
                $v3 = $vehiculos->firstWhere('id_vehiculo', 'PTV1503');

                $this->assertTrue($v1['alerta_traspaso_30_dias']);
                $this->assertSame(35, $v1['dias_desde_venta']);
                $this->assertSame('CARLOS PEREZ', $v1['comprador_venta_nombre']);

                $this->assertFalse($v2['alerta_traspaso_30_dias']);
                $this->assertFalse($v3['alerta_traspaso_30_dias']);
            });

        // Simular ejecución CLI de propietario.cjs en el controlador
        $this->app->bind(InventarioVehiculoController::class, static function ($app) {
            return new class($app->make(InventarioConsultaService::class), $app->make(MultasPagosVehiculoService::class), $app->make(CustodiaDocumentosService::class), $app->make(CompletarFichaMatriculaNuevoService::class)) extends InventarioVehiculoController
            {
                protected function ejecutarConsultaPropietarioCli(string $placa): array
                {
                    return [
                        'ok' => true,
                        'nombre' => 'CARLOS ANDRES PEREZ LOPEZ',
                        'error' => null,
                    ];
                }
            };
        });

        $this->actingAs($admin)
            ->postJson(route('vehiculos.consultar-propietario-postventa', $vehAlerta))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('propietario_oficial', 'CARLOS ANDRES PEREZ LOPEZ')
            ->assertJsonPath('comprador_registrado', 'CARLOS PEREZ');

        // Confirmar traspaso de propietario
        $this->actingAs($admin)
            ->postJson(route('vehiculos.confirmar-traspaso-propietario', $vehAlerta), [
                'propietario_oficial' => 'CARLOS ANDRES PEREZ LOPEZ',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('traspaso_propietario_verificado', true);

        $vehActualizado = $vehAlerta->fresh();
        $this->assertTrue($vehActualizado->traspaso_propietario_verificado);
        $this->assertSame('CARLOS ANDRES PEREZ LOPEZ', $vehActualizado->ultimo_propietario_consultado);
        $this->assertNotNull($vehActualizado->traspaso_verificado_at);
        $this->assertSame($admin->id, $vehActualizado->traspaso_verificado_por_user_id);

        // Verificar registro en Kardex
        $this->assertTrue(
            Movimientos_vehiculo::query()
                ->where('id_vehiculo', 'PTV3501')
                ->where('descripcion', 'like', '%CARLOS ANDRES PEREZ LOPEZ%')
                ->exists(),
        );

        // Al volver a consultar Inventario, la alerta ya desapareció definitivamente
        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $vehiculos = collect($page->toArray()['props']['vehiculos']);
                $v1 = $vehiculos->firstWhere('id_vehiculo', 'PTV3501');
                $this->assertFalse($v1['alerta_traspaso_30_dias']);
            });
    }
}

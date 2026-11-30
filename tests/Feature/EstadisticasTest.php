<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Cliente;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\FuenteVenta;
use App\Models\Marca_vehiculo;
use App\Models\Metodo_pago;
use App\Models\MultaVehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Tipo_combustible;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EstadisticasTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoYVenta(
        User $vendedor,
        ?FuenteVenta $fuente,
        string $placa,
        float $costoAdquisicion,
        float $precioVenta,
        float $multaPagada = 0.0,
        string $estadoVenta = 'aprobada',
        string $fechaVenta = '2026-11-15',
    ): Venta {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'KIA']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']);
        $pais = Pais::firstOrCreate(['nombre' => 'COREA']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'BLANCO']);
        $combustible = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $transmision = Transmision::firstOrCreate(['nombre' => 'Automática']);
        $patio = Patio::firstOrCreate(['nombre' => 'Matriz']);
        $estadoVeh = Estado_vehiculo::firstOrCreate(['nombre' => 'Vendido']);
        $metodo = Metodo_pago::firstOrCreate(['nombre' => 'Transferencia']);

        $cliente = Cliente::create([
            'cedula' => '17'.str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT),
            'nombre' => 'Cliente',
            'apellido' => 'Prueba',
            'telefono' => '09'.str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT),
        ]);

        Vehiculo::create([
            'id_vehiculo' => $placa,
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $combustible->id_tipo_combustible,
            'id_transmision' => $transmision->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estadoVeh->id_estado,
            'modelo' => 'SPORTAGE',
            'anio' => 2023,
            'motor' => 'MOT'.$placa,
            'chasis' => 'CHS'.$placa,
            'cilindraje' => 2000,
            'kilometraje' => 15000,
            'costo_adquisicion' => $costoAdquisicion,
            'precio_venta' => $precioVenta,
        ]);

        if ($multaPagada > 0) {
            MultaVehiculo::create([
                'id_vehiculo' => $placa,
                'fuente' => 'AMT',
                'concepto' => 'Infracción de tránsito',
                'valor' => $multaPagada,
                'estado' => 'pagada',
            ]);
        }

        return Venta::create([
            'id_cliente' => $cliente->id_cliente,
            'id_vehiculo' => $placa,
            'id_user' => $vendedor->id,
            'id_metodo_pago' => $metodo->id_metodo_pago,
            'id_fuente_venta' => $fuente?->id_fuente_venta,
            'fecha_venta' => $fechaVenta,
            'precio_venta' => $precioVenta,
            'estado' => $estadoVenta,
        ]);
    }

    public function test_vendedor_cannot_access_estadisticas(): void
    {
        $rolVendedor = Role::firstOrCreate(['name' => 'Vendedor']);
        $vendedor = User::factory()->create();
        $vendedor->assignRole($rolVendedor);

        $this->actingAs($vendedor)
            ->get(route('estadisticas.index'))
            ->assertForbidden();
    }

    public function test_administrador_sees_accurate_financial_kpis_and_filters(): void
    {
        $permisoFinanzas = Permission::firstOrCreate(['name' => 'ver reportes financieros']);
        $rolAdmin = Role::firstOrCreate(['name' => 'Administrador']);
        $rolAdmin->givePermissionTo($permisoFinanzas);

        $admin = User::factory()->create(['name' => 'Admin Principal']);
        $admin->assignRole($rolAdmin);

        $vendedor1 = User::factory()->create(['name' => 'Carlos Asesor']);
        $vendedor2 = User::factory()->create(['name' => 'Ana Asesora']);

        $fuentePatio = FuenteVenta::firstOrCreate(['nombre' => 'Patio']);
        $fuenteInstagram = FuenteVenta::firstOrCreate(['nombre' => 'Pauta de Instagram']);

        // Vehículo 1: costo 15,000 + multa pagada 500 = 15,500; venta 20,000 => ganancia 4,500 (22.5%)
        $this->crearVehiculoYVenta($vendedor1, $fuentePatio, 'PBA1001', 15000, 20000, 500, 'aprobada', '2026-11-10');
        // Vehículo 2: costo 10,000 + multa 0 = 10,000; venta 12,000 => ganancia 2,000 (16.67%)
        $this->crearVehiculoYVenta($vendedor2, $fuenteInstagram, 'PBA1002', 10000, 12000, 0, 'pagada', '2026-11-20');

        $this->actingAs($admin)
            ->get(route('estadisticas.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Estadisticas/Index')
                ->where('puedeVerFinanzas', true)
                ->where('kpis.total_vendidos', 2)
                ->where('kpis.facturacion_total', 32000)
                ->where('kpis.inversion_total', 25500)
                ->where('kpis.ganancia_neta_total', 6500)
                ->has('porVendedor', 2)
                ->has('porFuente', 2)
                ->has('operaciones', 2),
            );

        // Filtro por fuente de venta específica
        $this->actingAs($admin)
            ->get(route('estadisticas.index', ['id_fuente_venta' => (string) $fuentePatio->id_fuente_venta]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.total_vendidos', 1)
                ->where('kpis.ganancia_neta_total', 4500)
                ->where('operaciones.0.placa', 'PBA1001')
                ->where('operaciones.0.margen_porcentaje', 22.5),
            );
    }

    public function test_jefe_de_patio_cannot_see_confidential_cost_and_profit_fields(): void
    {
        $rolJefePatio = Role::firstOrCreate(['name' => 'Jefe de Patio']);
        $jefe = User::factory()->create(['name' => 'Jefe Patio']);
        $jefe->assignRole($rolJefePatio);

        $fuente = FuenteVenta::firstOrCreate(['nombre' => 'Marketplace']);
        $this->crearVehiculoYVenta($jefe, $fuente, 'PBA2001', 12000, 16000, 200, 'aprobada', '2026-11-18');

        $this->actingAs($jefe)
            ->get(route('estadisticas.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Estadisticas/Index')
                ->where('puedeVerFinanzas', false)
                ->where('kpis.total_vendidos', 1)
                ->where('kpis.facturacion_total', 16000)
                ->where('kpis.inversion_total', null)
                ->where('kpis.ganancia_neta_total', null)
                ->where('operaciones.0.costo_total', null)
                ->where('operaciones.0.ganancia_neta', null),
            );
    }
}

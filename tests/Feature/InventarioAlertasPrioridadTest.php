<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\CustodiaDocumentoVehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\MultaVehiculo;
use App\Models\PagoVehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Tipo_combustible;
use App\Models\TipoContrato;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InventarioAlertasPrioridadTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoBase(
        string $placa,
        string $estadoNombre,
        TipoContrato $tipoContrato,
        string $metodoIngreso = 'particular',
        bool $llavesEnPosesion = true,
        bool $custodiaCompleta = true,
    ): Vehiculo {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'TOYOTA']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']);
        $pais = Pais::firstOrCreate(['nombre' => 'JAPON']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'BLANCO']);
        $combustible = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $transmision = Transmision::firstOrCreate(['nombre' => 'Automática']);
        $patio = Patio::firstOrCreate(['nombre' => 'Matriz']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => $estadoNombre]);

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => $placa,
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $combustible->id_tipo_combustible,
            'id_transmision' => $transmision->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'id_tipo_contrato' => $tipoContrato->id_tipo_contrato,
            'metodo_ingreso' => $metodoIngreso,
            'llaves_en_posesion' => $llavesEnPosesion,
            'modelo' => 'RAV4',
            'anio' => 2024,
            'motor' => 'MOT'.$placa,
            'chasis' => 'CHS'.$placa,
            'cilindraje' => 2000,
            'kilometraje' => 10000,
            'costo_adquisicion' => 20000,
            'precio_venta' => 25000,
        ]);

        if ($custodiaCompleta) {
            foreach (['matricula', 'rtv'] as $item) {
                CustodiaDocumentoVehiculo::create([
                    'id_vehiculo' => $placa,
                    'item' => $item,
                    'estado' => 'recibido',
                ]);
            }
        }

        return $vehiculo;
    }

    public function test_vehicles_are_classified_and_sorted_by_alert_priority_alto_medio_bajo_ninguno(): void
    {
        $rolAdmin = Role::firstOrCreate(['name' => 'Administrador']);
        $admin = User::factory()->create();
        $admin->assignRole($rolAdmin);

        $contratoConDoc = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );
        $firmaDirecta = TipoContrato::firstOrCreate(
            ['nombre' => 'Firma directa'],
            ['requiere_documento' => false, 'cantidad_documentos' => 0],
        );

        // 1. Ninguno (Vendido limpio con Firma directa, pago completo y sin multas)
        $this->crearVehiculoBase('PBA0001', 'Vendido', $firmaDirecta, 'particular', true, true);
        PagoVehiculo::create([
            'id_vehiculo' => 'PBA0001',
            'ruta_comprobante' => 'pagos/pba0001.pdf',
            'monto' => 20000,
            'tipo_pago' => 'contado',
            'fecha_pago' => now()->format('Y-m-d'),
            'registrado_por' => $admin->id,
        ]);

        // 2. Bajo (Empresa sin posesión física de llaves, disponible y pagado)
        $this->crearVehiculoBase('PBA0002', 'Disponible', $firmaDirecta, 'empresa', false, true);
        PagoVehiculo::create([
            'id_vehiculo' => 'PBA0002',
            'ruta_comprobante' => 'pagos/pba0002.pdf',
            'monto' => 20000,
            'tipo_pago' => 'contado',
            'fecha_pago' => now()->format('Y-m-d'),
            'registrado_por' => $admin->id,
        ]);

        // 3. Medio (Disponible con multa pendiente > 0)
        $this->crearVehiculoBase('PBA0003', 'Disponible', $firmaDirecta, 'particular', true, true);
        MultaVehiculo::create([
            'id_vehiculo' => 'PBA0003',
            'fuente' => 'AMT',
            'concepto' => 'Exceso de velocidad',
            'valor' => 120.50,
            'estado' => 'pendiente',
        ]);

        // 4. Alto (En proceso de venta SIN contrato subido)
        $this->crearVehiculoBase('PBA0004', 'En proceso de venta', $contratoConDoc, 'particular', true, true);

        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Vehiculos/Inventario')
                ->has('vehiculos', 4)
                ->where('vehiculos.0.id_vehiculo', 'PBA0004')
                ->where('vehiculos.0.nivel_alerta', 'alto')
                ->where('vehiculos.0.prioridad_alerta', 3)
                ->where('vehiculos.1.id_vehiculo', 'PBA0003')
                ->where('vehiculos.1.nivel_alerta', 'medio')
                ->where('vehiculos.1.prioridad_alerta', 2)
                ->where('vehiculos.2.id_vehiculo', 'PBA0002')
                ->where('vehiculos.2.nivel_alerta', 'bajo')
                ->where('vehiculos.2.prioridad_alerta', 1)
                ->where('vehiculos.3.id_vehiculo', 'PBA0001')
                ->where('vehiculos.3.nivel_alerta', 'ninguno')
                ->where('vehiculos.3.prioridad_alerta', 0)
                ->where('vehiculos.3.es_vendido', true),
            );
    }

    public function test_inventario_dashboard_executes_constant_low_query_count_without_n_plus_one(): void
    {
        $rolAdmin = Role::firstOrCreate(['name' => 'Administrador']);
        $admin = User::factory()->create();
        $admin->assignRole($rolAdmin);

        $firmaDirecta = TipoContrato::firstOrCreate(
            ['nombre' => 'Firma directa'],
            ['requiere_documento' => false, 'cantidad_documentos' => 0],
        );

        for ($i = 1; $i <= 25; $i++) {
            $placa = sprintf('PBA%04d', 5000 + $i);
            $this->crearVehiculoBase($placa, 'Disponible', $firmaDirecta, 'particular', true, true);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('vehiculos', 25));

        $totalQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // Con 25 vehículos, las consultas SQL deben permanecer constantes (sin N+1)
        $this->assertLessThanOrEqual(30, $totalQueries, "Se ejecutaron {$totalQueries} consultas SQL para 25 vehículos.");
    }
}

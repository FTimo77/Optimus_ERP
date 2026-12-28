<?php

namespace Tests\Feature;

use App\Models\Patio;
use App\Models\Vehiculo;
use App\Services\Vehiculos\RecomendadorPatioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RecomendadorPatioServiceTest extends TestCase
{
    use RefreshDatabase;

    private int $idMarca;

    private int $idClase;

    private int $idPais;

    private int $idColor;

    private int $idComb;

    private int $idTrans;

    private int $idDisponible;

    private int $idVendido;

    protected function setUp(): void
    {
        parent::setUp();

        $this->idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Chevrolet', 'created_at' => now(), 'updated_at' => now()]);
        $this->idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Camioneta', 'created_at' => now(), 'updated_at' => now()]);
        $this->idPais = DB::table('paises')->insertGetId(['nombre' => 'Ecuador', 'created_at' => now(), 'updated_at' => now()]);
        $this->idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Blanco', 'created_at' => now(), 'updated_at' => now()]);
        $this->idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Diésel', 'created_at' => now(), 'updated_at' => now()]);
        $this->idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);
        $this->idDisponible = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Disponible', 'created_at' => now(), 'updated_at' => now()]);
        $this->idVendido = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Vendido', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function crearVehiculo(string $placa, string $modelo, ?int $idPatio, ?int $idEstado = null): Vehiculo
    {
        return Vehiculo::create([
            'id_vehiculo' => $placa,
            'id_marca' => $this->idMarca,
            'id_clase' => $this->idClase,
            'id_pais' => $this->idPais,
            'id_color' => $this->idColor,
            'id_tipo_combustible' => $this->idComb,
            'id_transmision' => $this->idTrans,
            'id_estado' => $idEstado ?? $this->idDisponible,
            'id_patio' => $idPatio,
            'modelo' => $modelo,
            'anio' => 2021,
            'motor' => 'M'.$placa,
            'chasis' => 'C'.$placa,
            'cilindraje' => '2800',
            'costo_adquisicion' => 20000,
        ]);
    }

    public function test_extrae_modelo_base_de_cadenas_con_especificaciones(): void
    {
        $servicio = new RecomendadorPatioService;

        $this->assertSame('COLORADO', $servicio->extraerModeloBase('COLORADO HIGH COUNTRY AC 2.8 CD 4X4 TA DIESEL'));
        $this->assertSame('D-MAX', $servicio->extraerModeloBase('D-MAX HI RIDE 3.0 TM DIESEL'));
        $this->assertSame('D-MAX', $servicio->extraerModeloBase('D MAX CD 4X4'));
        $this->assertSame('GOL', $servicio->extraerModeloBase('GOL 1.6 TM GASOLINA'));
        $this->assertSame('GOL', $servicio->extraerModeloBase('Gol Trendline 1.6'));
        $this->assertSame('CR-V', $servicio->extraerModeloBase('CR V EXL 2.4 AT'));
        $this->assertSame('CX-5', $servicio->extraerModeloBase('CX-5 GT 2.5 AT'));
        $this->assertSame('LAND CRUISER', $servicio->extraerModeloBase('LAND CRUISER PRADO TX 4.0'));
        $this->assertSame('GRAND VITARA', $servicio->extraerModeloBase('GRAND VITARA SZ 2.0 4X4'));
        $this->assertSame('SAIL', $servicio->extraerModeloBase('Sáil 1.4 LS'));
        $this->assertSame('', $servicio->extraerModeloBase('   '));
    }

    public function test_recomienda_patio_con_menos_unidades_del_mismo_modelo_aunque_tenga_mas_stock_total(): void
    {
        $patioA = Patio::create(['nombre' => 'Patio A']);
        $patioB = Patio::create(['nombre' => 'Patio B']);

        // Patio A: 2 COLORADO + 18 otros = 20 totales
        $this->crearVehiculo('AAA0001', 'COLORADO LT 2.8 4X4', $patioA->id_patio);
        $this->crearVehiculo('AAA0002', 'COLORADO HIGH COUNTRY AC 2.8 CD 4X4 TA DIESEL', $patioA->id_patio);
        for ($i = 1; $i <= 18; $i++) {
            $this->crearVehiculo(sprintf('AAB%04d', $i), 'SAIL 1.4', $patioA->id_patio);
        }

        // Patio B: 3 COLORADO + 0 otros = 3 totales
        $this->crearVehiculo('BBB0001', 'COLORADO 2.8', $patioB->id_patio);
        $this->crearVehiculo('BBB0002', 'COLORADO 2.8 TM', $patioB->id_patio);
        $this->crearVehiculo('BBB0003', 'COLORADO LTZ', $patioB->id_patio);

        // Vendido en patio A (no debe contarse)
        $this->crearVehiculo('AAC0001', 'COLORADO 2.8', $patioA->id_patio, $this->idVendido);

        $nuevo = $this->crearVehiculo('ZZZ0001', 'COLORADO HIGH COUNTRY AC 2.8 CD 4X4 TA DIESEL', null);

        $resultado = (new RecomendadorPatioService)->recomendarParaVehiculo($nuevo);

        $this->assertSame('COLORADO', $resultado['modelo_base_detectado']);
        $this->assertSame($patioA->id_patio, $resultado['patio_recomendado_id']);
        $this->assertSame('menor_coincidencia_modelo', $resultado['criterio_aplicado']);
        $this->assertSame(2, $resultado['ranking_patios'][0]['coincidencias_modelo']);
        $this->assertSame(20, $resultado['ranking_patios'][0]['total_disponibles']);
        $this->assertSame(3, $resultado['ranking_patios'][1]['coincidencias_modelo']);
    }

    public function test_desempata_por_menor_inventario_total_y_excluye_el_propio_vehiculo(): void
    {
        $patioA = Patio::create(['nombre' => 'Patio A']);
        $patioB = Patio::create(['nombre' => 'Patio B']);

        // Ambos con 1 COLORADO; A tiene 4 totales, B tiene 2 totales
        $this->crearVehiculo('AAA0001', 'COLORADO 2.8', $patioA->id_patio);
        foreach (['AAB0001', 'AAB0002', 'AAB0003'] as $placa) {
            $this->crearVehiculo($placa, 'SAIL 1.4', $patioA->id_patio);
        }
        $this->crearVehiculo('BBB0001', 'COLORADO 2.8 TM', $patioB->id_patio);
        $this->crearVehiculo('BBB0002', 'GOL 1.6', $patioB->id_patio);

        // El propio vehículo ya figura en Patio A como disponible: debe excluirse del conteo
        $propio = $this->crearVehiculo('ZZZ0001', 'COLORADO HIGH COUNTRY AC 2.8 CD 4X4 TA DIESEL', $patioA->id_patio);

        $resultado = (new RecomendadorPatioService)->recomendarParaVehiculo($propio);

        $this->assertSame($patioB->id_patio, $resultado['patio_recomendado_id']);
        $this->assertSame('desempate_inventario_total', $resultado['criterio_aplicado']);
        $this->assertSame(1, $resultado['ranking_patios'][0]['coincidencias_modelo']);
        $this->assertSame(2, $resultado['ranking_patios'][0]['total_disponibles']);
        $this->assertSame(4, $resultado['ranking_patios'][1]['total_disponibles']);
        $this->assertNull($resultado['ranking_patios'][0]['indice_ventas_modelo']);
    }
}

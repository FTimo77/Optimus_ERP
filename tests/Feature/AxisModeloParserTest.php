<?php

namespace Tests\Feature;

use App\Models\Tipo_combustible;
use App\Models\Transmision;
use App\Services\VehiculoIngreso\AxisCloudService;
use App\Services\VehiculoIngreso\AxisModeloParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AxisModeloParserTest extends TestCase
{
    use RefreshDatabase;

    public function test_extrae_cilindraje_transmision_y_combustible_como_fallback_desde_modelo(): void
    {
        $dieselExistente = Tipo_combustible::create(['nombre' => 'DIESEL']);
        $autoExistente = Transmision::create(['nombre' => 'Automática']);

        // 1. COLORADO HIGH COUNTRY AC 2.8 CD 4X4 TA DIESEL (sin duplicar DIESEL vs Diésel)
        $res1 = AxisModeloParser::extraerEspecificaciones('COLORADO HIGH COUNTRY AC 2.8 CD 4X4 TA DIESEL');
        $this->assertSame('2800', $res1['cilindraje']);
        $this->assertSame('Automática', $res1['transmision']);
        $this->assertSame($autoExistente->id_transmision, $res1['id_transmision']);
        $this->assertSame('DIESEL', $res1['combustible']);
        $this->assertSame($dieselExistente->id_tipo_combustible, $res1['id_tipo_combustible']);
        $this->assertSame(1, Tipo_combustible::count());

        // 2. AVEO 1.6 TM GASOLINA
        $res2 = AxisModeloParser::extraerEspecificaciones('AVEO 1.6 TM GASOLINA');
        $this->assertSame('1600', $res2['cilindraje']);
        $this->assertSame('Manual', $res2['transmision']);
        $this->assertSame('Gasolina', $res2['combustible']);
        $this->assertNotSame('', $res2['id_tipo_combustible']);
        $this->assertNotSame('', $res2['id_transmision']);

        // 3. GOL 1.6 CL COUPE (solo cilindraje)
        $res3 = AxisModeloParser::extraerEspecificaciones('GOL 1.6 CL COUPE');
        $this->assertSame('1600', $res3['cilindraje']);
        $this->assertSame('', $res3['combustible']);
        $this->assertSame('', $res3['transmision']);

        // 4. Respeta valores oficiales explícitos sin sobrescribir
        $res4 = AxisModeloParser::extraerEspecificaciones(
            'COLORADO HIGH COUNTRY AC 2.8 CD 4X4 TA DIESEL',
            '2500',
            'Híbrido',
            'Manual',
        );
        $this->assertSame('2500', $res4['cilindraje']);
        $this->assertSame('Híbrido', $res4['combustible']);
        $this->assertSame('Manual', $res4['transmision']);
    }

    public function test_axis_cloud_service_devuelve_especificaciones_inferidas_y_catalogos(): void
    {
        $service = app(AxisCloudService::class);

        $response = $service->consultarPorPlaca('PBA9900', static function (string $placa, string $archivoTemp): int {
            file_put_contents($archivoTemp, json_encode([
                'lsDatosIdentificacion' => [
                    ['etiqueta' => 'Placa', 'valor' => $placa],
                    ['etiqueta' => 'VIN', 'valor' => '8LB1234567890'],
                    ['etiqueta' => 'Motor', 'valor' => 'MTR9900'],
                ],
                'lsDatosModelo' => [
                    ['etiqueta' => 'Marca', 'valor' => 'CHEVROLET'],
                    ['etiqueta' => 'Modelo', 'valor' => 'COLORADO HIGH COUNTRY AC 2.8 CD 4X4 TA DIESEL'],
                    ['etiqueta' => 'Año Fabricación', 'valor' => '2023'],
                ],
                'lsOtrasCaracteristicas' => [
                    ['etiqueta' => 'Color 1', 'valor' => 'BLANCO'],
                ],
            ], JSON_THROW_ON_ERROR));

            return 0;
        });

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);

        $this->assertTrue($data['success']);
        $this->assertSame('2800', $data['vehiculo']['cilindraje']);
        $this->assertSame('Diésel', $data['vehiculo']['combustible']);
        $this->assertSame('Automática', $data['vehiculo']['transmision']);
        $this->assertNotEmpty($data['vehiculo']['id_tipo_combustible']);
        $this->assertNotEmpty($data['vehiculo']['id_transmision']);
        $this->assertNotEmpty($data['catalogos']['combustibles']);
        $this->assertNotEmpty($data['catalogos']['transmisiones']);
    }
}

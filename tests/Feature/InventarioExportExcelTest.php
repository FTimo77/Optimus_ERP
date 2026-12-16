<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Proveedor;
use App\Models\Servicio;
use App\Models\Tipo_combustible;
use App\Models\TipoContrato;
use App\Models\TipoVehiculo;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class InventarioExportExcelTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoDePrueba(): Vehiculo
    {
        $marca = Marca_vehiculo::create(['nombre' => 'Toyota']);
        $clase = Clase_Vehiculo::create(['nombre' => 'Automóvil']);
        $pais = Pais::create(['nombre' => 'Japón']);
        $color = Color_vehiculo::create(['nombre' => 'Plata']);
        $comb = Tipo_combustible::create(['nombre' => 'Gasolina']);
        $trans = Transmision::create(['nombre' => 'Automática']);
        $tipoVeh = TipoVehiculo::create(['nombre' => 'Sedán']);
        $serv = Servicio::create(['nombre' => 'Particular']);
        $patio = Patio::create(['nombre' => 'Patio Norte']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'Disponible']);
        $contrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );
        $proveedor = Proveedor::create([
            'nombre' => 'Proveedor Secreto SA',
            'ruc_cedula' => '1799999999001',
        ]);

        return Vehiculo::create([
            'id_vehiculo' => 'PBA7788',
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_tipo_vehiculo' => $tipoVeh->id_tipo_vehiculo,
            'id_servicio' => $serv->id_servicio,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'id_tipo_contrato' => $contrato->id_tipo_contrato,
            'id_proveedor' => $proveedor->id_proveedor,
            'modelo' => 'Corolla',
            'anio' => 2022,
            'cilindraje' => '1800',
            'chasis' => 'JTDBR32E000123456',
            'motor' => '2ZR1234567',
            'kilometraje' => 42500,
            'metodo_ingreso' => 'particular',
            'costo_adquisicion' => 15000,
            'gastos_acumulados' => 1200,
            'precio_venta' => 19500,
        ]);
    }

    public function test_administrador_exporta_excel_completo_con_columnas_financieras(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->crearVehiculoDePrueba();

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $response = $this->actingAs($admin)
            ->get(route('vehiculos.inventario.exportar-excel'));

        $response->assertOk();
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $response->headers->get('content-type'),
        );
        $this->assertMatchesRegularExpression(
            '/Inventario_Vehiculos_\d{4}-\d{2}-\d{2}_\d{4}\.xlsx/',
            (string) $response->headers->get('content-disposition'),
        );

        $contenido = $response->streamedContent();
        $tmpFile = tempnam(sys_get_temp_dir(), 'inv_admin_').'.xlsx';
        file_put_contents($tmpFile, $contenido);

        try {
            $spreadsheet = IOFactory::load($tmpFile);
            $sheet = $spreadsheet->getActiveSheet();

            $this->assertSame('ID / Placa', $sheet->getCell('A1')->getValue());
            $this->assertSame('Proveedor', $sheet->getCell('K1')->getValue());
            $this->assertSame('Costo Adquisición ($)', $sheet->getCell('O1')->getValue());
            $this->assertSame('Gastos Acumulados ($)', $sheet->getCell('P1')->getValue());
            $this->assertSame('Costo Total ($)', $sheet->getCell('Q1')->getValue());
            $this->assertSame('Precio Venta ($)', $sheet->getCell('R1')->getValue());
            $this->assertSame('Margen Estimado ($)', $sheet->getCell('S1')->getValue());
            $this->assertSame('Fecha de Ingreso', $sheet->getCell('U1')->getValue());

            $this->assertSame('PBA7788', $sheet->getCell('A2')->getValue());
            $this->assertSame('Toyota', $sheet->getCell('B2')->getValue());
            $this->assertSame('Proveedor Secreto SA', $sheet->getCell('K2')->getValue());
            $this->assertEquals(15000.0, (float) $sheet->getCell('O2')->getValue());
            $this->assertEquals(1200.0, (float) $sheet->getCell('P2')->getValue());
            $this->assertEquals(16200.0, (float) $sheet->getCell('Q2')->getValue());
            $this->assertEquals(19500.0, (float) $sheet->getCell('R2')->getValue());
            $this->assertEquals(3300.0, (float) $sheet->getCell('S2')->getValue());
            $this->assertSame('A2', $sheet->getFreezePane());
        } finally {
            @unlink($tmpFile);
        }
    }

    public function test_vendedor_exporta_excel_solo_con_columnas_comerciales_permitidas(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->crearVehiculoDePrueba();

        $vendedor = User::factory()->create();
        $vendedor->assignRole('Vendedor');

        $response = $this->actingAs($vendedor)
            ->get(route('vehiculos.inventario.exportar-excel'));

        $response->assertOk();

        $contenido = $response->streamedContent();
        $tmpFile = tempnam(sys_get_temp_dir(), 'inv_vend_').'.xlsx';
        file_put_contents($tmpFile, $contenido);

        try {
            $spreadsheet = IOFactory::load($tmpFile);
            $sheet = $spreadsheet->getActiveSheet();

            $this->assertSame('Placa', $sheet->getCell('A1')->getValue());
            $this->assertSame('Kilometraje', $sheet->getCell('G1')->getValue());
            $this->assertSame('Patio / Ubicación', $sheet->getCell('H1')->getValue());
            $this->assertSame('Estado', $sheet->getCell('I1')->getValue());
            $this->assertSame('Precio Venta ($)', $sheet->getCell('J1')->getValue());
            $this->assertNull($sheet->getCell('K1')->getValue());

            $this->assertSame('PBA7788', $sheet->getCell('A2')->getValue());
            $this->assertEquals(42500, (int) $sheet->getCell('G2')->getValue());
            $this->assertEquals(19500.0, (float) $sheet->getCell('J2')->getValue());
        } finally {
            @unlink($tmpFile);
        }
    }
}

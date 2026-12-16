<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Vehiculo;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

class ActaEntregaNegociacionTest extends TestCase
{
    use RefreshDatabase;

    public function test_vendedor_puede_generar_acta_entrega_con_detalles_de_negociacion_en_docx(): void
    {
        Storage::fake('local');

        $rolVendedor = Role::firstOrCreate(['name' => 'Vendedor']);
        $vendedor = User::factory()->create(['name' => 'Carlos Asesor']);
        $vendedor->assignRole($rolVendedor);

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Toyota', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Automóvil', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Japón', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Blanco', 'created_at' => now(), 'updated_at' => now()]);
        $idCombustible = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTransmision = DB::table('transmisiones')->insertGetId(['nombre' => 'Automática', 'created_at' => now(), 'updated_at' => now()]);
        $idEstado = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Disponible', 'created_at' => now(), 'updated_at' => now()]);

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => 'PBA1234',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idCombustible,
            'id_transmision' => $idTransmision,
            'id_estado' => $idEstado,
            'modelo' => 'Corolla',
            'anio' => 2022,
            'motor' => 'MTR1234',
            'chasis' => 'CHS1234',
            'cilindraje' => '1800',
            'kilometraje' => 35000,
            'costo_adquisicion' => 15000,
            'precio_venta' => 18500,
            'cantidad_llaves_fisicas' => 2,
        ]);

        $venta = Venta::create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'id_user' => $vendedor->id,
            'tipo_operacion' => 'venta',
            'estado' => 'en_proceso',
            'forma_pago' => 'contado',
            'precio_base' => 18500,
            'precio_acordado' => 18500,
            'precio_venta' => 18500,
            'datos_cedula_comprador' => [
                'nombre_completo' => 'JUAN PEREZ LOPEZ',
                'cedula' => '1712345678',
                'telefono' => '0991234567',
                'direccion' => 'Av. Amazonas y Naciones Unidas',
                'correo' => 'juan@example.com',
            ],
        ]);

        $detalles = "Garantía de 30 días en caja y motor.\nSe entregan dos juegos de llaves originales y tapetes nuevos.";

        $response = $this->actingAs($vendedor)
            ->post(route('mis-ventas.generar.acta-entrega', $venta->id_venta), [
                'detalles_negociacion' => $detalles,
            ]);

        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');

        $venta->refresh();
        $this->assertSame($detalles, $venta->detalles_negociacion);
        $this->assertNotNull($venta->ruta_acta_entrega);
        Storage::disk('local')->assertExists($venta->ruta_acta_entrega);

        $rutaPrimera = $venta->ruta_acta_entrega;
        $xml = $this->extraerDocumentXml(Storage::disk('local')->path($rutaPrimera));

        $posSeccion = mb_strpos($xml, '5. DETALLES Y OBSERVACIONES DE LA NEGOCIACIÓN');
        $posLinea1 = mb_strpos($xml, 'Garantía de 30 días en caja y motor.');
        $posLinea2 = mb_strpos($xml, 'Se entregan dos juegos de llaves originales y tapetes nuevos.');
        $posConformidad = mb_strpos($xml, 'CLÁUSULA DE CONFORMIDAD');
        $posFirma = mb_strpos($xml, 'ENTREGA (VENDEDOR / CONCESIONARIO)');

        $this->assertNotFalse($posSeccion);
        $this->assertNotFalse($posLinea1);
        $this->assertNotFalse($posLinea2);
        $this->assertNotFalse($posConformidad);
        $this->assertNotFalse($posFirma);
        $this->assertLessThan($posLinea1, $posSeccion);
        $this->assertLessThan($posLinea2, $posLinea1);
        $this->assertLessThan($posConformidad, $posLinea2);
        $this->assertLessThan($posFirma, $posConformidad);

        // Regenerar sin detalles debe reemplazar el archivo anterior y escribir el texto estándar
        $responseVacio = $this->actingAs($vendedor)
            ->post(route('mis-ventas.generar.acta-entrega', $venta->id_venta), [
                'detalles_negociacion' => '',
            ]);

        $responseVacio->assertOk();
        $venta->refresh();
        $this->assertNull($venta->detalles_negociacion);
        $this->assertNotSame($rutaPrimera, $venta->ruta_acta_entrega);
        Storage::disk('local')->assertMissing($rutaPrimera);
        Storage::disk('local')->assertExists($venta->ruta_acta_entrega);

        $xmlVacio = $this->extraerDocumentXml(Storage::disk('local')->path($venta->ruta_acta_entrega));
        $this->assertStringContainsString(
            'Sin observaciones ni acuerdos adicionales fuera de lo detallado en la presente acta.',
            $xmlVacio,
        );
    }

    private function extraerDocumentXml(string $rutaDocx): string
    {
        $zip = new ZipArchive;
        $abierto = $zip->open($rutaDocx);
        $this->assertTrue($abierto === true, 'No se pudo abrir el archivo DOCX generado.');

        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        $this->assertIsString($xml);

        return $xml;
    }
}

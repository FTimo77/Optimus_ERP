<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\CostoVehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\PagoVehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Proveedor;
use App\Models\Servicio;
use App\Models\Tipo_combustible;
use App\Models\TipoContrato;
use App\Models\TipoVehiculo;
use App\Models\Transmision;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use App\Services\Costos\CostoVehiculoService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ValidacionDocumentosPagoOcrCostosTest extends TestCase
{
    use RefreshDatabase;

    public function test_pago_contado_con_metadatos_ocr_se_guarda_en_pagos_vehiculos_y_sincroniza_a_costos_sin_duplicar_gastos(): void
    {
        config()->set('filesystems.default', 'local');
        Storage::fake('local');
        Storage::fake('public');

        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administracion');

        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'TOYOTA']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']);
        $pais = Pais::firstOrCreate(['nombre' => 'JAPON']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'NEGRO']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'GASOLINA']);
        $trans = Transmision::firstOrCreate(['nombre' => 'AUTOMATICA']);
        $tipoVeh = TipoVehiculo::firstOrCreate(['nombre' => 'STATION WAGON']);
        $serv = Servicio::firstOrCreate(['nombre' => 'PARTICULAR']);
        $patio = Patio::firstOrCreate(['nombre' => 'Patio Matriz']);
        $prov = Proveedor::firstOrCreate(['nombre' => 'Proveedor Demo SA']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'En Alistamiento']);
        $contrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'POC1234',
            'categoria_ingreso' => 'empresa',
            'ruta_documento' => 'validacion-documentos/matricula-demo.jpg',
            'mime_type' => 'image/jpeg',
            'datos_documento' => ['placa' => 'POC1234'],
            'datos_oficiales' => ['placa' => 'POC1234'],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => [
                'id_vehiculo' => 'POC1234',
                'id_marca' => $marca->id_marca,
                'id_clase' => $clase->id_clase,
                'id_pais' => $pais->id_pais,
                'id_color' => $color->id_color,
                'id_tipo_combustible' => $comb->id_tipo_combustible,
                'id_transmision' => $trans->id_transmision,
                'id_tipo_vehiculo' => $tipoVeh->id_tipo_vehiculo,
                'id_servicio' => $serv->id_servicio,
                'id_patio' => $patio->id_patio,
                'id_proveedor' => $prov->id_proveedor,
                'id_estado' => $estado->id_estado,
                'modelo' => 'RAV4',
                'anio' => 2022,
                'chasis' => 'JTMW1RFV0ND000123',
                'motor' => 'M20A123456',
                'cilindraje' => '2000',
                'kilometraje' => 25000,
                'costo_adquisicion' => 24500.00,
                'precio_venta' => 28900.00,
            ],
            'id_tipo_contrato' => $contrato->id_tipo_contrato,
            'estado_revision' => 'pendiente_comprobante',
            'subido_por' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->post(route('validacion-documentos.pago.store', $validacion), [
                'forma_pago' => 'contado',
                'documento_comprobante' => UploadedFile::fake()->image('comprobante-contado.jpg'),
                'monto' => 24500.00,
                'fecha_pago' => '2026-12-12',
                'fecha_comprobante' => '2026-12-12',
                'nombre_pagador' => 'OPTIMUS AUTOMOTRIZ S.A.',
                'numero_comprobante' => 'TRF-99887766',
                'banco_comprobante' => 'Banco Pichincha',
                'lectura_manual_forzada' => false,
                'datos_ocr_comprobante' => json_encode(['confianza' => ['monto' => 'alta']], JSON_THROW_ON_ERROR),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $pago = PagoVehiculo::query()->where('id_vehiculo', 'POC1234')->firstOrFail();
        $this->assertSame('contado', $pago->tipo_pago);
        $this->assertEquals(24500.00, (float) $pago->monto);
        $this->assertSame('2026-12-12', $pago->fecha_comprobante?->format('Y-m-d'));
        $this->assertSame('OPTIMUS AUTOMOTRIZ S.A.', $pago->nombre_pagador);
        $this->assertSame('TRF-99887766', $pago->numero_comprobante);
        $this->assertSame('Banco Pichincha', $pago->banco_comprobante);
        $this->assertTrue(Storage::disk('local')->exists($pago->ruta_comprobante));

        // Verificar sincronización automática en costos_vehiculos (módulo Pagos y Costos)
        $costo = CostoVehiculo::query()
            ->where('id_vehiculo', 'POC1234')
            ->where('origen_modulo', 'Validación Documental')
            ->where('referencia_origen_id', CostoVehiculoService::referenciaPagoAdquisicion($pago->id_pago))
            ->firstOrFail();

        $this->assertSame(CostoVehiculoService::CATEGORIA_ADQUISICION, $costo->categoria);
        $this->assertSame('OPTIMUS AUTOMOTRIZ S.A.', $costo->nombre_pagador);
        $this->assertSame('TRF-99887766', $costo->numero_comprobante);
        $this->assertSame('Banco Pichincha', $costo->banco_comprobante);
        $this->assertEquals(24500.00, (float) $costo->monto);
        $this->assertSame($pago->ruta_comprobante, $costo->ruta_comprobante);

        // El pago de adquisición no debe duplicarse en gastos_acumulados
        $vehiculo = Vehiculo::query()->findOrFail('POC1234');
        $this->assertEquals(0.00, (float) $vehiculo->gastos_acumulados);

        // Re-sincronizar no debe crear duplicados
        CostoVehiculoService::sincronizarDesdeModulosExternos('POC1234');
        $this->assertSame(1, CostoVehiculo::query()->where('id_vehiculo', 'POC1234')->count());
    }
}

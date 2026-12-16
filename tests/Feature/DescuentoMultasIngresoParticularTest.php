<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\PagoVehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Servicio;
use App\Models\Tipo_combustible;
use App\Models\TipoContrato;
use App\Models\TipoVehiculo;
use App\Models\Transmision;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use App\Services\ComprobanteOcrService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

class DescuentoMultasIngresoParticularTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function basePayload(string $placa, string $categoria = 'particular'): array
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'CHEVROLET']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'AUTOMOVIL']);
        $pais = Pais::firstOrCreate(['nombre' => 'ECUADOR']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'PLATA']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'GASOLINA']);
        $trans = Transmision::firstOrCreate(['nombre' => 'MANUAL']);
        $tipoVeh = TipoVehiculo::firstOrCreate(['nombre' => 'SEDAN']);
        $serv = Servicio::firstOrCreate(['nombre' => 'PARTICULAR']);
        $patio = Patio::firstOrCreate(['nombre' => 'Patio Matriz']);
        $contrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );
        Estado_vehiculo::firstOrCreate(['nombre' => 'Creado']);

        return [
            'categoria_ingreso' => $categoria,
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
            'modelo' => 'SAIL',
            'anio' => 2021,
            'chasis' => "CHS{$placa}",
            'motor' => "MTR{$placa}",
            'cilindraje' => '1500',
            'kilometraje' => 40000,
            'costo_adquisicion' => 12000,
            'precio_venta' => 14500,
            'forma_pago' => 'contado',
            'ultima_fecha_revision' => '15-06-2026 10:00:00',
            'lugar_revision' => 'QUITO',
        ];
    }

    public function test_particular_requiere_monto_cuando_marca_descuento_por_multas_y_lo_guarda_en_vehiculo(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        // Marcado sin monto debe fallar validación
        $this->actingAs($admin)
            ->post(route('vehiculos.store'), array_merge(
                $this->basePayload('PBC4401', 'particular'),
                [
                    'tiene_descuento_multas' => true,
                    'descuento_multas' => null,
                ],
            ))
            ->assertSessionHasErrors('descuento_multas');

        // Monto mayor al costo de adquisición debe fallar validación con mensaje claro
        $this->actingAs($admin)
            ->post(route('vehiculos.store'), array_merge(
                $this->basePayload('PBC4401', 'particular'),
                [
                    'tiene_descuento_multas' => true,
                    'descuento_multas' => 12000.01,
                ],
            ))
            ->assertSessionHasErrors([
                'descuento_multas' => 'El valor de descuento por multas no puede ser mayor al costo de adquisición del vehículo.',
            ]);

        // Marcado con monto válido debe guardar en tabla vehiculos
        $this->actingAs($admin)
            ->post(route('vehiculos.store'), array_merge(
                $this->basePayload('PBC4401', 'particular'),
                [
                    'tiene_descuento_multas' => true,
                    'descuento_multas' => 325.75,
                ],
            ))
            ->assertSessionHasNoErrors();

        $vehiculo = Vehiculo::query()->findOrFail('PBC4401');
        $this->assertTrue($vehiculo->tiene_descuento_multas);
        $this->assertSame('325.75', (string) $vehiculo->descuento_multas);
    }

    public function test_descuento_multas_se_traslada_desde_validacion_al_crear_vehiculo(): void
    {
        $disk = config('filesystems.default', 'local');
        Storage::fake($disk);
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        Storage::disk($disk)->put('validacion-documentos/multas.jpg', 'contenido');

        $payload = array_merge($this->basePayload('PBC4402', 'particular'), [
            'tiene_descuento_multas' => true,
            'descuento_multas' => 180.50,
        ]);

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'PBC4402',
            'categoria_ingreso' => 'particular',
            'forma_pago' => 'contado',
            'ruta_documento' => 'validacion-documentos/multas.jpg',
            'estado_revision' => 'pendiente_comprobante',
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'PBC4402'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => $payload,
        ]);

        $comprobante = UploadedFile::fake()->image('comprobante.jpg');

        $this->actingAs($admin)
            ->post(route('validacion-documentos.pago.store', $validacion), [
                'forma_pago' => 'contado',
                'documento_comprobante' => $comprobante,
                'monto' => 12000,
                'fecha_pago' => '2026-12-14',
                'nombre_pagador' => 'Concesionario',
                'numero_comprobante' => 'COMP-4402',
            ])
            ->assertSessionHasNoErrors();

        $vehiculo = Vehiculo::query()->findOrFail('PBC4402');
        $this->assertTrue($vehiculo->tiene_descuento_multas);
        $this->assertSame('180.50', (string) $vehiculo->descuento_multas);
    }

    public function test_constancia_docx_incluye_clausula_de_multas_cuando_esta_activo_y_la_omite_cuando_no(): void
    {
        $disk = config('filesystems.default', 'local');
        Storage::fake($disk);
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        // 1. Expediente CON descuento por multas ($120.50)
        $payloadCon = array_merge($this->basePayload('PBC4403', 'particular'), [
            'tiene_descuento_multas' => true,
            'descuento_multas' => 120.50,
        ]);

        Vehiculo::query()->create([
            'id_vehiculo' => 'PBC4403',
            'id_marca' => $payloadCon['id_marca'],
            'id_clase' => $payloadCon['id_clase'],
            'id_pais' => $payloadCon['id_pais'],
            'id_color' => $payloadCon['id_color'],
            'id_tipo_combustible' => $payloadCon['id_tipo_combustible'],
            'id_transmision' => $payloadCon['id_transmision'],
            'id_tipo_vehiculo' => $payloadCon['id_tipo_vehiculo'],
            'id_servicio' => $payloadCon['id_servicio'],
            'id_tipo_contrato' => $payloadCon['id_tipo_contrato'],
            'id_patio' => $payloadCon['id_patio'],
            'id_estado' => Estado_vehiculo::firstOrCreate(['nombre' => 'En Alistamiento'])->id_estado,
            'modelo' => 'SAIL',
            'anio' => 2021,
            'chasis' => 'CHSPBC4403',
            'motor' => 'MTRPBC4403',
            'cilindraje' => '1500',
            'kilometraje' => 40000,
            'costo_adquisicion' => 12000,
            'tiene_descuento_multas' => true,
            'descuento_multas' => 120.50,
            'precio_venta' => 14500,
        ]);

        $validacionCon = ValidacionDocumento::query()->create([
            'placa' => 'PBC4403',
            'categoria_ingreso' => 'particular',
            'forma_pago' => 'contado',
            'ruta_documento' => 'validacion-documentos/con.jpg',
            'estado_revision' => 'aprobada',
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'PBC4403'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [
                'multas' => [
                    'ok' => true,
                    'tiene_multas' => true,
                    'listado' => [
                        ['entidad' => 'AMT', 'descripcion' => 'Exceso de velocidad', 'fecha' => '2026-05-10', 'valor' => 120.50],
                    ],
                ],
            ],
            'datos_ingreso' => $payloadCon,
        ]);

        PagoVehiculo::query()->create([
            'validacion_documento_id' => $validacionCon->id,
            'id_vehiculo' => 'PBC4403',
            'ruta_comprobante' => 'validacion-documentos/comp.jpg',
            'monto' => 11879.50,
            'tipo_pago' => 'contado',
            'fecha_pago' => '2026-12-14',
            'registrado_por' => $admin->id,
        ]);

        // Show expone los datos de descuento y detalle de multas
        $this->actingAs($admin)
            ->get(route('validacion-documentos.show', $validacionCon))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ValidacionDocumentos/Show')
                ->where('validacion.tiene_descuento_multas', true)
                ->where('validacion.descuento_multas', 120.5)
                ->has('validacion.detalle_multas_auditoria', 1)
                ->has('validacion.clausulas_pago_constancia', 2)
            );

        // Generar constancia debe insertar la cláusula de multas en el .docx
        $respCon = $this->actingAs($admin)
            ->postJson(route('validacion-documentos.generar.constancia', $validacionCon), [
                'nombre_completo' => 'CARLOS ANDRES LOPEZ',
                'cedula' => '1802233445',
                'es_casado' => false,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $validacionCon->refresh();
        $xmlCon = $this->extraerTextoDocx(Storage::disk($disk)->get($validacionCon->ruta_contrato_generado));
        $this->assertStringContainsString('Dos. - La suma de', $xmlCon);
        $this->assertStringContainsString('$ 120.50', $xmlCon);
        $this->assertStringContainsString('corresponde a retención por concepto de descuento de multas de tránsito pendientes', $xmlCon);

        // 2. Expediente SIN descuento por multas
        $payloadSin = array_merge($this->basePayload('PBC4404', 'particular'), [
            'tiene_descuento_multas' => false,
            'descuento_multas' => 0,
        ]);

        $validacionSin = ValidacionDocumento::query()->create([
            'placa' => 'PBC4404',
            'categoria_ingreso' => 'particular',
            'forma_pago' => 'contado',
            'ruta_documento' => 'validacion-documentos/sin.jpg',
            'estado_revision' => 'aprobada',
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'PBC4404'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => $payloadSin,
        ]);

        $this->actingAs($admin)
            ->postJson(route('validacion-documentos.generar.constancia', $validacionSin), [
                'nombre_completo' => 'MARIA ELENA RUIZ',
                'cedula' => '1803344556',
                'es_casado' => false,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $validacionSin->refresh();
        $xmlSin = $this->extraerTextoDocx(Storage::disk($disk)->get($validacionSin->ruta_contrato_generado));
        $this->assertStringContainsString('De Contado.', $xmlSin);
        $this->assertStringNotContainsString('retención por concepto de descuento de multas', $xmlSin);
    }

    public function test_ocr_extrae_beneficiario_y_constancia_detalla_pago_de_contado_en_docx(): void
    {
        // 1. OCR normaliza y extrae 'beneficiario'
        $ocr = new ComprobanteOcrService;
        $normalizado = $ocr->normalizarResultado([
            'fecha_comprobante' => '2026-12-15',
            'nombre_pagador' => 'OPTIMUS AUTOMOTRIZ',
            'beneficiario' => 'JUAN CARLOS PEREZ',
            'numero_comprobante' => 'TRX-998877',
            'monto' => '12000.00',
            'banco_entidad' => 'Banco Pichincha',
            'confianza' => [
                'fecha_comprobante' => 'alta',
                'nombre_pagador' => 'alta',
                'beneficiario' => 'alta',
                'numero_comprobante' => 'alta',
                'monto' => 'alta',
            ],
            'campos_dudosos' => [],
            'observacion_legibilidad' => '',
        ]);

        $this->assertSame('JUAN CARLOS PEREZ', $normalizado['datos']['beneficiario']);
        $this->assertFalse($normalizado['requiere_revision_manual']);

        // 2. Guardar pago de contado con beneficiario y generar constancia .docx sin multas
        $disk = config('filesystems.default', 'local');
        Storage::fake($disk);
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        Storage::disk($disk)->put('validacion-documentos/contado.jpg', 'contenido');

        $payload = $this->basePayload('PBC4405', 'particular');
        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'PBC4405',
            'categoria_ingreso' => 'particular',
            'forma_pago' => 'contado',
            'ruta_documento' => 'validacion-documentos/contado.jpg',
            'estado_revision' => 'pendiente_comprobante',
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'PBC4405'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => $payload,
        ]);

        $this->actingAs($admin)
            ->post(route('validacion-documentos.pago.store', $validacion), [
                'forma_pago' => 'contado',
                'documento_comprobante' => UploadedFile::fake()->image('comp.jpg'),
                'monto' => 12000,
                'fecha_pago' => '2026-12-15',
                'nombre_pagador' => 'OPTIMUS AUTOMOTRIZ',
                'beneficiario' => 'JUAN CARLOS PEREZ',
                'numero_comprobante' => 'TRX-998877',
            ])
            ->assertSessionHasNoErrors();

        $pago = PagoVehiculo::query()->where('validacion_documento_id', $validacion->id)->firstOrFail();
        $this->assertSame('JUAN CARLOS PEREZ', $pago->beneficiario);

        $this->actingAs($admin)
            ->postJson(route('validacion-documentos.generar.constancia', $validacion), [
                'nombre_completo' => 'JUAN CARLOS PEREZ',
                'cedula' => '1804455667',
                'es_casado' => false,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $validacion->refresh();
        $xml = $this->extraerTextoDocx(Storage::disk($disk)->get($validacion->ruta_contrato_generado));
        $this->assertStringContainsString('Uno. - La suma de', $xml);
        $this->assertStringContainsString('$ 12,000.00', $xml);
        $this->assertStringContainsString('cancelada a favor de JUAN CARLOS PEREZ mediante comprobante/transferencia Nro. TRX-998877', $xml);
        $this->assertStringNotContainsString('retención por concepto de descuento de multas', $xml);
    }

    private function extraerTextoDocx(string $contenidoBinario): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'docx_test_');
        file_put_contents($tmp, $contenidoBinario);
        try {
            $zip = new ZipArchive;
            $zip->open($tmp);
            $xml = (string) $zip->getFromName('word/document.xml');
            $zip->close();

            return strip_tags($xml);
        } finally {
            @unlink($tmp);
        }
    }
}

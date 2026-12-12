<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Proveedor;
use App\Models\RegistroPago;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_combustible;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\ComprobanteOcrService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ComprobanteOcrTest extends TestCase
{
    use RefreshDatabase;

    public function test_endpoint_ocr_devuelve_campos_completos_cuando_imagen_es_nitida(): void
    {
        config(['services.gemini.api_key' => 'test-key-ocr']);

        $this->app->bind(ComprobanteOcrService::class, static function (): ComprobanteOcrService {
            return new class extends ComprobanteOcrService
            {
                protected function ejecutarEscaneoGemini(string $apiKey, array $payload): array
                {
                    return [
                        'candidates' => [[
                            'content' => [
                                'parts' => [[
                                    'text' => json_encode([
                                        'fecha_comprobante' => '2026-12-09',
                                        'nombre_pagador' => 'OPTIMUS AUTOMOTRIZ S.A.',
                                        'numero_comprobante' => '987654321',
                                        'monto' => 145.75,
                                        'banco_entidad' => 'Banco Pichincha',
                                        'confianza' => [
                                            'fecha_comprobante' => 'alta',
                                            'nombre_pagador' => 'alta',
                                            'numero_comprobante' => 'alta',
                                            'monto' => 'alta',
                                        ],
                                        'campos_dudosos' => [],
                                        'observacion_legibilidad' => '',
                                    ]),
                                ]],
                            ],
                        ]],
                    ];
                }
            };
        });

        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('ocr.comprobante'), [
                'comprobante' => UploadedFile::fake()->image('comprobante.jpg', 800, 600),
                'modulo' => 'compras',
            ])
            ->assertOk()
            ->assertJsonPath('requiere_revision_manual', false)
            ->assertJsonPath('campos_dudosos', [])
            ->assertJsonPath('datos.fecha_comprobante', '2026-12-09')
            ->assertJsonPath('datos.nombre_pagador', 'OPTIMUS AUTOMOTRIZ S.A.')
            ->assertJsonPath('datos.numero_comprobante', '987654321')
            ->assertJsonPath('datos.monto', 145.75)
            ->assertJsonPath('datos.banco_entidad', 'Banco Pichincha');
    }

    public function test_endpoint_ocr_marca_revision_manual_cuando_hay_baja_legibilidad_o_campos_vacios(): void
    {
        config(['services.gemini.api_key' => 'test-key-ocr']);

        $this->app->bind(ComprobanteOcrService::class, static function (): ComprobanteOcrService {
            return new class extends ComprobanteOcrService
            {
                protected function ejecutarEscaneoGemini(string $apiKey, array $payload): array
                {
                    return [
                        'candidates' => [[
                            'content' => [
                                'parts' => [[
                                    'text' => json_encode([
                                        'fecha_comprobante' => null,
                                        'nombre_pagador' => 'JUAN PEREZ',
                                        'numero_comprobante' => '00412',
                                        'monto' => 60.00,
                                        'banco_entidad' => 'Produbanco',
                                        'confianza' => [
                                            'fecha_comprobante' => 'ilegible',
                                            'nombre_pagador' => 'alta',
                                            'numero_comprobante' => 'baja',
                                            'monto' => 'alta',
                                        ],
                                        'campos_dudosos' => ['numero_comprobante'],
                                        'observacion_legibilidad' => 'Esquina superior borrosa y con reflejo',
                                    ]),
                                ]],
                            ],
                        ]],
                    ];
                }
            };
        });

        $user = User::factory()->create();

        $res = $this->actingAs($user)
            ->postJson(route('ocr.comprobante'), [
                'comprobante' => UploadedFile::fake()->image('borroso.jpg', 400, 300),
                'modulo' => 'compras',
            ])
            ->assertOk()
            ->assertJsonPath('requiere_revision_manual', true);

        $dudosos = $res->json('campos_dudosos');
        $this->assertContains('fecha_comprobante', $dudosos);
        $this->assertContains('numero_comprobante', $dudosos);
        $this->assertNotContains('monto', $dudosos);
    }

    public function test_saldar_compra_persiste_datos_ocr_en_solicitud_y_en_registro_pagos(): void
    {
        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);

        $comprador = User::factory()->create();
        $comprador->assignRole('Compras');

        $proveedor = Proveedor::query()->create([
            'tipo' => 'Repuestos',
            'nombre' => 'Autopartes Andes',
            'ruc_cedula' => '1791122334001',
        ]);

        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'Chevrolet']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'Automóvil']);
        $pais = Pais::firstOrCreate(['nombre' => 'Ecuador']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'Blanco']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Manual']);
        $patio = Patio::firstOrCreate(['nombre' => 'Alistamiento']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'En Alistamiento']);

        $vehiculo = Vehiculo::query()->create([
            'id_vehiculo' => 'PBA9500',
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'Sail',
            'anio' => 2022,
            'motor' => 'MOT9500',
            'chasis' => 'CHA9500',
            'cilindraje' => 1500,
            'kilometraje' => 28000,
            'costo_adquisicion' => 10000,
            'precio_venta' => 12500,
        ]);

        $solicitud = SolicitudCompraAlistamiento::query()->create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'placa_referencia' => $vehiculo->id_vehiculo,
            'origen' => 'Alistamiento - Etapa 1',
            'categoria_item' => 'Repuesto',
            'items_faltantes' => [
                ['categoria' => 'Repuesto', 'item' => 'Faros delanteros', 'motivo' => 'Etapa 1', 'detalle' => ''],
            ],
            'estado' => 'pendiente',
        ]);

        $this->actingAs($comprador)
            ->post(route('compras.saldar', $solicitud->id), [
                'proveedor_id' => $proveedor->id_proveedor,
                'monto_final' => 120.50,
                'numero_factura' => '001-001-000555',
                'archivo_factura' => UploadedFile::fake()->create('fact.pdf', 100, 'application/pdf'),
                'archivo_comprobante' => UploadedFile::fake()->image('comp.jpg'),
                'fecha_comprobante' => '2026-12-09',
                'nombre_pagador' => 'OPTIMUS ERP S.A.',
                'numero_comprobante' => 'REF-889900',
                'banco_comprobante' => 'Banco Guayaquil',
                'lectura_manual_forzada' => true,
                'datos_ocr_comprobante' => json_encode(['campos_dudosos' => ['fecha_comprobante']]),
            ])
            ->assertRedirect();

        $solicitud->refresh();
        $this->assertSame('2026-12-09', $solicitud->fecha_comprobante->format('Y-m-d'));
        $this->assertSame('OPTIMUS ERP S.A.', $solicitud->nombre_pagador);
        $this->assertSame('REF-889900', $solicitud->numero_comprobante);
        $this->assertTrue($solicitud->lectura_manual_forzada);

        $registro = RegistroPago::query()
            ->where('modulo_origen', 'compras')
            ->where('referencia_id', $solicitud->id)
            ->first();

        $this->assertNotNull($registro);
        $this->assertSame('PBA9500', $registro->id_vehiculo);
        $this->assertEquals(120.50, (float) $registro->monto_comprobante);
        $this->assertSame('REF-889900', $registro->numero_comprobante);
    }
}

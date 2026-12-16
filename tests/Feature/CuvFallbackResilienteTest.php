<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Pais;
use App\Models\Tipo_combustible;
use App\Models\TipoContrato;
use App\Models\Transmision;
use App\Models\User;
use App\Models\ValidacionDocumento;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CuvFallbackResilienteTest extends TestCase
{
    use RefreshDatabase;

    public function test_cuv_se_guarda_y_desbloquea_decision_en_particular_aunque_falle_gemini(): void
    {
        $disk = config('filesystems.default', 'local');
        Storage::fake($disk);
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $contrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'TOYOTA']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'AUTOMOVIL']);
        $pais = Pais::firstOrCreate(['nombre' => 'JAPON']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'BLANCO']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'GASOLINA']);
        $trans = Transmision::firstOrCreate(['nombre' => 'MANUAL']);

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'PBC8801',
            'categoria_ingreso' => 'particular',
            'ruta_documento' => 'validacion-documentos/mat.jpg',
            'estado_revision' => 'pendiente',
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'PBC8801'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => [
                'id_vehiculo' => 'PBC8801',
                'id_marca' => $marca->id_marca,
                'id_clase' => $clase->id_clase,
                'id_pais' => $pais->id_pais,
                'id_color' => $color->id_color,
                'id_tipo_combustible' => $comb->id_tipo_combustible,
                'id_transmision' => $trans->id_transmision,
                'modelo' => 'YARIS',
                'anio' => 2022,
                'motor' => 'MTR8801',
                'chasis' => 'CHS8801',
                'cilindraje' => '1500',
                'costo_adquisicion' => 15000,
                'precio_venta' => 18000,
            ],
        ]);

        // 1. Sin CUV subido, Particular bloquea aprobar y rechazar
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.decidir', $validacion), [
                'decision' => 'aprobada',
                'id_tipo_contrato' => $contrato->id_tipo_contrato,
            ])
            ->assertSessionHasErrors('cuv');

        // 2. Simular fallo HTTP 503 de Gemini al subir CUV
        config(['services.gemini.api_key' => 'test-key']);
        Http::preventStrayRequests();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503),
        ]);

        $cuvArchivo = UploadedFile::fake()->create('cuv.pdf', 120, 'application/pdf');

        $this->actingAs($admin)
            ->postJson(route('validacion-documentos.escanear.cuv', $validacion), [
                'documento_cuv' => $cuvArchivo,
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'ok' => true,
                'ia_disponible' => false,
                'cuv_ia_disponible' => false,
            ])
            ->assertJsonStructure(['ruta_cuv', 'cuv_url', 'mensaje_ia']);

        $validacion->refresh();
        $this->assertNotNull($validacion->ruta_cuv);
        Storage::disk($disk)->assertExists($validacion->ruta_cuv);
        $this->assertFalse($validacion->resumen_auditoria['cuv']['ia_disponible'] ?? true);

        // 3. Con el CUV guardado (sin JSON IA), Aprobar funciona normalmente
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.decidir', $validacion), [
                'decision' => 'aprobada',
                'id_tipo_contrato' => $contrato->id_tipo_contrato,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $validacion->refresh();
        $this->assertSame('pendiente_comprobante', $validacion->estado_revision);
    }

    public function test_reintento_ia_lee_cuv_ya_guardado_sin_volver_a_subir_archivo(): void
    {
        $disk = config('filesystems.default', 'local');
        Storage::fake($disk);
        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $rutaExistente = 'validacion-documentos/1/cuv/guardado.pdf';
        Storage::disk($disk)->put($rutaExistente, '%PDF-1.4 contenido');

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'PBC8802',
            'categoria_ingreso' => 'particular',
            'ruta_documento' => 'validacion-documentos/mat2.jpg',
            'ruta_cuv' => $rutaExistente,
            'estado_revision' => 'pendiente',
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'PBC8802'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [
                'cuv' => ['ia_disponible' => false],
            ],
            'datos_ingreso' => ['id_vehiculo' => 'PBC8802', 'costo_adquisicion' => 15000],
        ]);

        config(['services.gemini.api_key' => 'test-key']);
        Http::preventStrayRequests();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'placa' => 'PBC8802',
                                'lugar_matricula' => 'AMBATO',
                                'lugar_emision_cuv' => 'AMBATO',
                                'chasis' => 'CHS8802',
                                'motor' => 'MTR8802',
                                'marca' => 'TOYOTA',
                                'modelo' => 'YARIS',
                                'anio' => '2022',
                                'tiene_bloqueos' => false,
                                'tiene_gravamenes' => false,
                                'cantidad_propietarios' => 1,
                                'tiene_mas_de_un_dueno' => false,
                                'historia_dominio' => [],
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $this->actingAs($admin)
            ->postJson(route('validacion-documentos.escanear.cuv', $validacion), [
                'reintentar_ia' => true,
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'ok' => true,
                'ia_disponible' => true,
                'lugar_matricula_cuv' => 'AMBATO',
            ]);

        $validacion->refresh();
        $this->assertTrue($validacion->resumen_auditoria['cuv']['ia_disponible'] ?? false);
        $this->assertSame('AMBATO', $validacion->lugar_matricula_cuv);
    }
}

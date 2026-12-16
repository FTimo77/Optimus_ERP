<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Services\VehiculoIngreso\GeminiMatriculaOcrService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LugarMatriculaYCuvTest extends TestCase
{
    use RefreshDatabase;

    public function test_normalizador_extrae_ciudad_limpia_desde_institucion_de_historia_de_cambios(): void
    {
        $ocr = app(GeminiMatriculaOcrService::class);

        $this->assertSame('AMBATO', $ocr->normalizarLugarMatricula('DTM-DIRECCIÓN DE TRÁNSITO TRANSPORTE Y MOVILIDAD DE AMBATO'));
        $this->assertSame('AMBATO', $ocr->normalizarLugarMatricula('MUNICIPALIDAD 13035098 DE AMBATO'));
        $this->assertSame('AMBATO', $ocr->normalizarLugarMatricula('MUNICIPALIDAD DE AMBATO'));
        $this->assertSame('CUENCA', $ocr->normalizarLugarMatricula('ALCALDÍA DE CUENCA'));
        $this->assertSame('QUITO', $ocr->normalizarLugarMatricula('AMT QUITO'));
        $this->assertSame('GUAYAQUIL', $ocr->normalizarLugarMatricula('ATM GUAYAQUIL'));
        $this->assertSame('QUITO', $ocr->normalizarLugarMatricula('AMT - AGENCIA METROPOLITANA DE TRÁNSITO DE QUITO'));
        $this->assertSame('QUITO', $ocr->normalizarLugarMatricula('AMT'));
        $this->assertSame('GUAYAQUIL', $ocr->normalizarLugarMatricula('ATM - AUTORIDAD DE TRÁNSITO MUNICIPAL DE GUAYAQUIL'));
        $this->assertSame('GUAYAQUIL', $ocr->normalizarLugarMatricula('ATM'));
        $this->assertSame('CUENCA', $ocr->normalizarLugarMatricula('EMOV'));
        $this->assertSame('LATACUNGA', $ocr->normalizarLugarMatricula('GAD MUNICIPAL DEL CANTÓN LATACUNGA'));
        $this->assertSame('QUITO', $ocr->normalizarLugarMatricula('CANTÓN QUITO - PICHINCHA'));
        $this->assertSame('AMBATO', $ocr->normalizarLugarMatricula('AMBATO - TUNGURAHUA'));
    }

    public function test_escanear_cuv_compara_lugar_matricula_normalizado_y_guarda_lugar_emision_cuv(): void
    {
        config()->set('filesystems.default', 'local');
        config()->set('services.gemini.api_key', 'fake-gemini-key');
        config()->set('services.gemini.model', 'gemini-test');
        Storage::fake('local');
        Http::preventStrayRequests();

        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administracion');

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'PBA5678',
            'lugar_matricula' => 'QUITO',
            'categoria_ingreso' => 'particular',
            'ruta_documento' => 'validacion-documentos/matricula.jpg',
            'mime_type' => 'image/jpeg',
            'datos_documento' => [
                'placa' => 'PBA5678',
                'lugar_matricula' => 'QUITO',
                'chasis' => '9BG116GW04C400010',
                'motor' => 'MTR5678',
            ],
            'datos_oficiales' => ['placa' => 'PBA5678'],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'estado_revision' => 'pendiente',
            'subido_por' => $admin->id,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'numero_cuv' => 'CUV-12345',
                                'placa' => 'PBA5678',
                                'lugar_matricula' => 'CANTÓN QUITO - PICHINCHA',
                                'lugar_emision_cuv' => 'QUITO - AGENCIA BICENTENARIO',
                                'chasis' => '9BG116GW04C400010',
                                'motor' => 'MTR5678',
                                'gravamenes_vigentes' => 'NO TIENE REGISTRADOS',
                                'tiene_gravamenes' => false,
                                'bloqueos_vigentes' => 'NO TIENE REGISTRADOS',
                                'tiene_bloqueos' => false,
                                'cantidad_propietarios' => 1,
                                'tiene_mas_de_un_dueno' => false,
                                'historia_dominio' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $response = $this->actingAs($admin)
            ->postJson(route('validacion-documentos.escanear.cuv', $validacion), [
                'documento_cuv' => UploadedFile::fake()->create('cuv.pdf', 120, 'application/pdf'),
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('lugar_matricula_cuv', 'QUITO')
            ->assertJsonPath('lugar_emision_cuv', 'QUITO - AGENCIA BICENTENARIO');

        $comparacion = collect($response->json('comparacion'));
        $filaLugar = $comparacion->firstWhere('clave', 'lugar_matricula');

        $this->assertNotNull($filaLugar);
        $this->assertSame('Lugar de Matriculación', $filaLugar['campo']);
        $this->assertSame('coincide', $filaLugar['estado']);
        $this->assertTrue($filaLugar['coincide']);

        $actualizada = $validacion->fresh();
        $this->assertSame('QUITO', $actualizada->lugar_matricula);
        $this->assertSame('QUITO', $actualizada->lugar_matricula_cuv);
        $this->assertSame('QUITO - AGENCIA BICENTENARIO', $actualizada->lugar_emision_cuv);
    }

    public function test_escanear_cuv_detecta_discrepancia_cuando_lugar_matricula_difiere(): void
    {
        config()->set('filesystems.default', 'local');
        config()->set('services.gemini.api_key', 'fake-gemini-key');
        config()->set('services.gemini.model', 'gemini-test');
        Storage::fake('local');
        Http::preventStrayRequests();

        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administracion');

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'PBA9999',
            'lugar_matricula' => 'AMBATO',
            'categoria_ingreso' => 'particular',
            'ruta_documento' => 'validacion-documentos/matricula.jpg',
            'mime_type' => 'image/jpeg',
            'datos_documento' => [
                'placa' => 'PBA9999',
                'lugar_matricula' => 'AMBATO',
            ],
            'datos_oficiales' => ['placa' => 'PBA9999'],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'estado_revision' => 'pendiente',
            'subido_por' => $admin->id,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'placa' => 'PBA9999',
                                'lugar_matricula' => 'GUAYAQUIL',
                                'lugar_emision_cuv' => 'GUAYAQUIL SUR',
                                'tiene_gravamenes' => false,
                                'tiene_bloqueos' => false,
                                'cantidad_propietarios' => 1,
                                'tiene_mas_de_un_dueno' => false,
                                'historia_dominio' => [],
                            ], JSON_THROW_ON_ERROR),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $response = $this->actingAs($admin)
            ->postJson(route('validacion-documentos.escanear.cuv', $validacion), [
                'documento_cuv' => UploadedFile::fake()->create('cuv.pdf', 120, 'application/pdf'),
            ])
            ->assertOk();

        $filaLugar = collect($response->json('comparacion'))->firstWhere('clave', 'lugar_matricula');
        $this->assertNotNull($filaLugar);
        $this->assertSame('diferente', $filaLugar['estado']);
        $this->assertFalse($filaLugar['coincide']);
    }
}

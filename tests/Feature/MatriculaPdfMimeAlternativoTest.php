<?php

namespace Tests\Feature;

use App\Http\Controllers\VehiculoIngresoController;
use App\Models\User;
use App\Services\VehiculoIngreso\AuditoriaVehicularService;
use App\Services\VehiculoIngreso\AxisCloudService;
use App\Services\VehiculoIngreso\VehiculoIngresoService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MatriculaPdfMimeAlternativoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_escanear_matricula_acepta_pdf_con_mime_octet_stream_y_normaliza_mime_para_gemini(): void
    {
        Storage::fake('local');
        config()->set('services.gemini.api_key', 'test-gemini-key');
        config()->set('services.gemini.model', 'gemini-test');

        $mimeEnviadoAGemini = null;

        Http::preventStrayRequests();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => function (HttpClientRequest $req) use (&$mimeEnviadoAGemini) {
                $payload = $req->data();
                $mimeEnviadoAGemini = $payload['contents'][0]['parts'][1]['inline_data']['mime_type'] ?? null;

                return Http::response([
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'text' => json_encode([
                                    'placa' => 'PDR7015',
                                    'marca' => 'CHEVROLET',
                                    'modelo' => 'SAIL',
                                    'anio' => '2021',
                                    'lugar_matricula' => 'LATACUNGA',
                                ]),
                            ]],
                        ],
                    ]],
                ], 200);
            },
        ]);

        // Sustituir únicamente ejecutarAuditoriaCompleta para evitar invocar Puppeteer real
        $this->app->bind(VehiculoIngresoController::class, function ($app) {
            return new class($app->make(VehiculoIngresoService::class), $app->make(AxisCloudService::class), $app->make(AuditoriaVehicularService::class)) extends VehiculoIngresoController
            {
                protected function ejecutarAuditoriaCompleta(string $placa, string $archivoTemp, string $cedula): int
                {
                    file_put_contents($archivoTemp, json_encode([
                        'axis' => [
                            'status' => 'success',
                            'placa' => $placa,
                            'marca' => 'CHEVROLET',
                            'modelo' => 'SAIL',
                            'anio' => '2021',
                            'chasis' => 'CHS7015',
                            'motor' => 'MTR7015',
                        ],
                        'sri' => ['status' => 'success'],
                        'multas' => ['status' => 'success', 'total' => 0],
                        'propietario' => ['status' => 'success', 'nombre' => 'PROPIETARIO PRUEBA'],
                    ]));

                    return 0;
                }
            };
        });

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        // Simular PDF detectado como application/octet-stream (ej. PDR7015.pdf)
        $pdfOctetStream = UploadedFile::fake()->createWithContent('PDR7015.pdf', "\x00\x01\x02\x03RAW_BINARY_PDF_STREAM");

        $response = $this->actingAs($admin)
            ->postJson(route('vehiculos.escanear.matricula'), [
                'documento' => $pdfOctetStream,
            ]);

        $this->assertSame('application/pdf', $mimeEnviadoAGemini, 'Respuesta: '.$response->getContent());
        $response->assertJsonMissingValidationErrors('documento');

        // Una extensión no permitida (.exe) sí debe ser rechazada
        $archivoInvalido = UploadedFile::fake()->createWithContent('malicioso.exe', "\x00\x01\x02");
        $this->actingAs($admin)
            ->postJson(route('vehiculos.escanear.matricula'), [
                'documento' => $archivoInvalido,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('documento');
    }
}

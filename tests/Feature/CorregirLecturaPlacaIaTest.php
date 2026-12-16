<?php

namespace Tests\Feature;

use App\Http\Controllers\ValidacionDocumentosController;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Services\VehiculoIngreso\GeminiMatriculaOcrService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CorregirLecturaPlacaIaTest extends TestCase
{
    use RefreshDatabase;

    public function test_normalizacion_posicional_convierte_cero_a_o_en_letras_y_o_a_cero_en_numeros(): void
    {
        $ocr = app(GeminiMatriculaOcrService::class);

        $this->assertSame('POA1234', $ocr->normalizarPlacaEcuatoriana('P0A1234'));
        $this->assertSame('OBA0123', $ocr->normalizarPlacaEcuatoriana('0BA0123'));
        $this->assertSame('POA0123', $ocr->normalizarPlacaEcuatoriana('P0A123'));
        $this->assertSame('ZIB0502', $ocr->normalizarPlacaEcuatoriana('218O5DZ'));
        $this->assertSame('PBQ1180', $ocr->normalizarPlacaEcuatoriana('PBQ1L8O'));
        $this->assertSame('SBO0015', $ocr->normalizarPlacaEcuatoriana('580DQIS'));
    }

    public function test_corregir_lectura_ia_actualiza_placa_re_audita_y_limpia_discrepancia(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administracion');

        // Reemplazamos el controlador con una subclase de prueba que simula la salida JSON del robot de auditoría
        $this->app->bind(ValidacionDocumentosController::class, static fn () => new class extends ValidacionDocumentosController
        {
            protected function ejecutarAuditoriaCompleta(string $placa, string $archivoTemp, string $cedula): int
            {
                file_put_contents($archivoTemp, json_encode([
                    'axis' => [
                        'lsDatosIdentificacion' => [
                            ['etiqueta' => 'Placa', 'valor' => $placa],
                            ['etiqueta' => 'VIN', 'valor' => '9BG116GW04C400001'],
                            ['etiqueta' => 'Motor', 'valor' => 'MTR998877'],
                        ],
                        'lsDatosModelo' => [
                            ['etiqueta' => 'Marca', 'valor' => 'CHEVROLET'],
                            ['etiqueta' => 'Modelo', 'valor' => 'TRACKER'],
                            ['etiqueta' => 'Año Fabricación', 'valor' => '2022'],
                        ],
                        'lsOtrasCaracteristicas' => [
                            ['etiqueta' => 'Color 1', 'valor' => 'BLANCO'],
                            ['etiqueta' => 'Clase', 'valor' => 'JEEP'],
                        ],
                        'lsRevision' => [],
                        'lsServicio' => 'PARTICULAR',
                    ],
                    'sri' => ['ok' => true, 'vehiculo' => ['ultimoAnioPagado' => '2026'], 'rubros' => []],
                    'multas' => ['status' => 'success', 'data' => []],
                    'fiscalia' => ['ok' => true, 'listado' => []],
                ], JSON_THROW_ON_ERROR));

                return 0;
            }
        });

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'PBG1234',
            'categoria_ingreso' => 'empresa',
            'ruta_documento' => 'validacion-documentos/test-matricula.jpg',
            'mime_type' => 'image/jpeg',
            'datos_documento' => [
                'placa' => 'PBC1234', // Error óptico simulado de Gemini (C en vez de G)
                'chasis' => '9BG116GW04C400001',
                'motor' => 'MTR998877',
            ],
            'datos_oficiales' => [
                'placa' => 'PBC1234',
            ],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'estado_revision' => 'pendiente',
            'subido_por' => $admin->id,
        ]);

        // Antes de corregir, Show reporta discrepancia de placa
        $this->actingAs($admin)
            ->get(route('validacion-documentos.show', $validacion))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('validacion.placa_discrepancia.hay_discrepancia', true)
                ->where('validacion.placa_discrepancia.placa_ingresada', 'PBG1234')
                ->where('validacion.placa_discrepancia.placa_matricula', 'PBC1234')
            );

        // Corregir lectura IA enviando 'P8G1234' (con 8 en posición de letra -> se normaliza a PBG1234)
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.corregir-lectura-ia', $validacion), [
                'placa' => 'P8G1234',
            ])
            ->assertRedirect();

        $actualizada = $validacion->fresh();
        $this->assertSame('PBG1234', $actualizada->datos_documento['placa'] ?? null);
        $this->assertSame('PBG1234', $actualizada->datos_oficiales['placa'] ?? null);
        $this->assertSame(0, $actualizada->alertas_criticas);

        // Después de corregir, la alerta de discrepancia desaparece
        $this->actingAs($admin)
            ->get(route('validacion-documentos.show', $validacion))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('validacion.placa_discrepancia.hay_discrepancia', false)
                ->where('validacion.placa_discrepancia.placa_matricula', 'PBG1234')
            );
    }
}

<?php

namespace Tests\Feature;

use App\Http\Controllers\ValidacionDocumentosController;
use App\Models\User;
use App\Models\ValidacionDocumento;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SriTransferenciasDominioFechasTest extends TestCase
{
    use RefreshDatabase;

    public function test_auditoria_sri_conserva_conteo_y_fechas_de_transferencias_de_dominio(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administracion');

        $this->app->bind(ValidacionDocumentosController::class, static fn () => new class extends ValidacionDocumentosController
        {
            protected function ejecutarAuditoriaCompleta(string $placa, string $archivoTemp, string $cedula): int
            {
                file_put_contents($archivoTemp, json_encode([
                    'axis' => [
                        'lsDatosIdentificacion' => [
                            ['etiqueta' => 'Placa', 'valor' => $placa],
                            ['etiqueta' => 'VIN', 'valor' => '9BG116GW04C400099'],
                            ['etiqueta' => 'Motor', 'valor' => 'MTR112233'],
                        ],
                        'lsDatosModelo' => [
                            ['etiqueta' => 'Marca', 'valor' => 'CHEVROLET'],
                            ['etiqueta' => 'Modelo', 'valor' => 'AVEO'],
                            ['etiqueta' => 'Año Fabricación', 'valor' => '2008'],
                        ],
                        'lsOtrasCaracteristicas' => [
                            ['etiqueta' => 'Color 1', 'valor' => 'PLATA'],
                            ['etiqueta' => 'Clase', 'valor' => 'AUTOMOVIL'],
                        ],
                        'lsRevision' => [],
                        'lsServicio' => 'PARTICULAR',
                    ],
                    'sri' => [
                        'ok' => true,
                        'vehiculo' => ['ultimoAnioPagado' => '2026'],
                        'rubros' => [],
                        'total_transferencias' => 2,
                        'fechas_transferencias' => ['2003-06-19 12:00', '2008-10-31 01:10', '', '2008-10-31 01:10'],
                    ],
                    'multas' => ['status' => 'success', 'data' => []],
                    'fiscalia' => ['ok' => true, 'listado' => []],
                ], JSON_THROW_ON_ERROR));

                return 0;
            }
        });

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'PBA1234',
            'categoria_ingreso' => 'empresa',
            'ruta_documento' => 'validacion-documentos/test-sri.jpg',
            'mime_type' => 'image/jpeg',
            'datos_documento' => ['placa' => 'PBA1234'],
            'datos_oficiales' => ['placa' => 'PBA1234'],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'estado_revision' => 'pendiente',
            'subido_por' => $admin->id,
        ]);

        $this->actingAs($admin)
            ->patch(route('validacion-documentos.corregir-lectura-ia', $validacion), [
                'placa' => 'PBA1234',
            ])
            ->assertRedirect();

        $propietarios = $validacion->fresh()->resumen_auditoria['propietarios'] ?? [];
        $this->assertSame(2, $propietarios['total_traspasos'] ?? null);
        $this->assertSame(
            ['2008-10-31 01:10', '2003-06-19 12:00'],
            $propietarios['fechas_transferencias'] ?? null,
        );
    }
}

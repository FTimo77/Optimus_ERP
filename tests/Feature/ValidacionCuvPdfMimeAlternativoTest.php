<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\ValidacionDocumento;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ValidacionCuvPdfMimeAlternativoTest extends TestCase
{
    use RefreshDatabase;

    public function test_acepta_pdf_cuv_con_mime_alternativo_octet_stream_y_x_pdf_y_rechaza_extension_invalida(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Config::set('filesystems.default', 'local');
        Storage::fake('local');
        Http::fake(['*' => Http::response(['error' => 'offline'], 503)]);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $validacion = ValidacionDocumento::create([
            'placa' => 'PDR7015',
            'categoria_ingreso' => 'particular',
            'estado_revision' => 'pendiente',
            'ruta_documento' => 'validacion-documentos/matricula.pdf',
            'mime_type' => 'application/pdf',
            'subido_por' => $admin->id,
            'datos_ingreso' => [],
            'datos_documento' => [],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
        ]);

        // 1. PDF detectado como application/octet-stream (ej. GAD Latacunga con encabezados binarios)
        $pdfOctet = UploadedFile::fake()->createWithContent(
            'PDR7015.pdf',
            "\x00\x01\x02%PDF-1.4\n%fake gad latacunga\n%%EOF",
        );

        $res1 = $this->actingAs($admin)
            ->postJson(route('validacion-documentos.escanear.cuv', $validacion->id), [
                'documento_cuv' => $pdfOctet,
            ]);

        $res1->assertOk();
        $validacion->refresh();
        $this->assertNotNull($validacion->ruta_cuv);
        $this->assertStringEndsWith('.pdf', $validacion->ruta_cuv);
        Storage::disk('local')->assertExists($validacion->ruta_cuv);

        // 2. Archivo con extensión no permitida (.txt) debe rechazarse con 422
        $txtInvalido = UploadedFile::fake()->create('malicioso.txt', 10, 'text/plain');
        $res2 = $this->actingAs($admin)
            ->postJson(route('validacion-documentos.escanear.cuv', $validacion->id), [
                'documento_cuv' => $txtInvalido,
            ]);

        $res2->assertStatus(422)->assertJsonValidationErrors('documento_cuv');
    }
}

<?php

namespace Tests\Feature;

use App\Models\TipoContrato;
use App\Models\User;
use App\Models\ValidacionDocumento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ValidacionEmpresaFlujoTest extends TestCase
{
    use RefreshDatabase;

    private function crearAdmin(): User
    {
        $rol = Role::firstOrCreate(['name' => 'Administrador']);
        $user = User::factory()->create();
        $user->assignRole($rol);

        return $user;
    }

    public function test_empresa_plate_mismatch_shows_alert_blocks_approval_and_can_be_corrected(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('validacion-documentos/empresa/matricula.pdf', 'matricula privada');
        $admin = $this->crearAdmin();
        TipoContrato::firstOrCreate(['nombre' => 'Contrato de compra y venta'], ['requiere_documento' => true, 'cantidad_documentos' => 1]);

        $validacion = ValidacionDocumento::create([
            'placa' => 'PBA1234',
            'categoria_ingreso' => 'empresa',
            'estado_revision' => 'pendiente',
            'ruta_documento' => 'validacion-documentos/empresa/matricula.pdf',
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'PBA1235'],
            'datos_oficiales' => ['placa' => 'PBA1235'],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => ['id_vehiculo' => 'PBA1234', 'costo_adquisicion' => 15000],
            'alertas_criticas' => 1,
        ]);

        // 1. Show detecta la discrepancia
        $this->actingAs($admin)
            ->get(route('validacion-documentos.show', $validacion))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ValidacionDocumentos/Show')
                ->where('validacion.placa_discrepancia.hay_discrepancia', true)
                ->where('validacion.placa_discrepancia.placa_ingresada', 'PBA1234')
                ->where('validacion.placa_discrepancia.placa_matricula', 'PBA1235'),
            );

        // 2. Aprobar está bloqueado por discrepancia de placa
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.decidir', $validacion), [
                'decision' => 'aprobada',
            ])
            ->assertSessionHasErrors('decision');

        // 3. Corregir placa limpia la discrepancia
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.placa.update', $validacion), [
                'placa' => 'pba-1235',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('PBA1235', $validacion->fresh()->placa);

        $this->actingAs($admin)
            ->get(route('validacion-documentos.show', $validacion))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('validacion.placa_discrepancia.hay_discrepancia', false),
            );
    }

    public function test_empresa_matricula_is_saved_and_manual_fallback_is_returned_when_gemini_fails(): void
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        config([
            'services.gemini.api_key' => 'test-gemini-api-key',
            'services.gemini.model' => 'gemini-3.5-flash-lite',
        ]);
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['status' => 'UNAVAILABLE'],
            ], 503),
        ]);

        $admin = $this->crearAdmin();
        $validacion = ValidacionDocumento::create([
            'placa' => 'PBA9988',
            'categoria_ingreso' => 'empresa',
            'estado_revision' => 'pendiente',
            'subido_por' => $admin->id,
            'datos_documento' => [],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => ['id_vehiculo' => 'PBA9988'],
            'alertas_criticas' => 0,
        ]);

        $response = $this->actingAs($admin)
            ->postJson(route('validacion-documentos.escanear.matricula', $validacion), [
                'documento' => UploadedFile::fake()->create('matricula.pdf', 100, 'application/pdf'),
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('archivo_guardado', true)
            ->assertJsonPath('auditoria_completada', false)
            ->assertJsonPath('message', 'AxisCloud no pudo completar la auditoría. Verifica los datos en el formulario manual.')
            ->assertJsonPath('documento_url', route('validacion-documentos.documento', $validacion));

        $rutaMatricula = $validacion->fresh()->ruta_documento;
        $this->assertIsString($rutaMatricula);
        Storage::disk('local')->assertExists($rutaMatricula);
    }

    public function test_empresa_decision_is_blocked_when_matricula_file_does_not_exist(): void
    {
        Storage::fake('local');
        $admin = $this->crearAdmin();
        $validacion = ValidacionDocumento::create([
            'placa' => 'PBA9988',
            'categoria_ingreso' => 'empresa',
            'estado_revision' => 'pendiente',
            'subido_por' => $admin->id,
            'ruta_documento' => 'validacion-documentos/empresa/matricula.pdf',
            'datos_documento' => [],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => ['id_vehiculo' => 'PBA9988'],
            'alertas_criticas' => 0,
        ]);

        $this->actingAs($admin)
            ->from(route('validacion-documentos.show', $validacion))
            ->patch(route('validacion-documentos.decidir', $validacion), [
                'decision' => 'rechazada',
            ])
            ->assertRedirect(route('validacion-documentos.show', $validacion))
            ->assertSessionHasErrors('matricula');
    }

    public function test_empresa_decision_can_proceed_with_stored_matricula_without_audit_results(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('validacion-documentos/empresa/matricula.pdf', 'matricula privada');
        $admin = $this->crearAdmin();
        $validacion = ValidacionDocumento::create([
            'placa' => 'PBA9988',
            'categoria_ingreso' => 'empresa',
            'estado_revision' => 'pendiente',
            'subido_por' => $admin->id,
            'ruta_documento' => 'validacion-documentos/empresa/matricula.pdf',
            'datos_documento' => [],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => ['id_vehiculo' => 'PBA9988'],
            'alertas_criticas' => 0,
        ]);

        $response = $this->actingAs($admin)
            ->patch(route('validacion-documentos.decidir', $validacion), [
                'decision' => 'rechazada',
            ]);

        $response->assertRedirect(route('validacion-documentos.show', $validacion));
        $this->assertDatabaseHas('validacion_documentos', [
            'id' => $validacion->id,
            'estado_revision' => 'rechazada',
        ]);
    }

    public function test_empresa_can_save_manual_rtv_date_upload_rtv_pdf_and_update_llaves(): void
    {
        config()->set('filesystems.default', 'local');
        Storage::fake('local');

        $admin = $this->crearAdmin();

        $validacion = ValidacionDocumento::create([
            'placa' => 'PBA9988',
            'categoria_ingreso' => 'empresa',
            'estado_revision' => 'pendiente',
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'PBA9988'],
            'datos_oficiales' => ['ultima_fecha_revision' => '15-10-2026 10:30:00'],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => ['id_vehiculo' => 'PBA9988', 'cantidad_llaves_confirmadas' => 1],
            'alertas_criticas' => 0,
        ]);

        // 1. Guardar fecha manual RTV sin archivo -> coincide con AxisCloud (2026-10-15)
        $this->actingAs($admin)
            ->post(route('validacion-documentos.revision.store', $validacion), [
                'fecha_ultima_revision_manual' => '2026-10-15',
            ])
            ->assertRedirect();

        $this->assertSame('2026-10-15', $validacion->fresh()->fecha_ultima_revision_manual?->format('Y-m-d'));

        $this->actingAs($admin)
            ->get(route('validacion-documentos.show', $validacion))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('validacion.fecha_ultima_revision_manual', '2026-10-15')
                ->where('validacion.comparacion.0.estado', 'coincide'),
            );

        // 2. Subir PDF RTV a disco privado y descargarlo
        $pdf = UploadedFile::fake()->create('rtv.pdf', 120, 'application/pdf');
        $this->actingAs($admin)
            ->post(route('validacion-documentos.revision.store', $validacion), [
                'documento_revision' => $pdf,
            ])
            ->assertRedirect();

        $ruta = $validacion->fresh()->ruta_revision;
        $this->assertNotNull($ruta);
        Storage::disk('local')->assertExists($ruta);

        $this->actingAs($admin)
            ->get(route('validacion-documentos.revision', $validacion))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // 3. Actualizar llaves confirmadas por el proveedor
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.llaves.update', $validacion), [
                'cantidad_llaves_confirmadas' => 2,
            ])
            ->assertRedirect();

        $this->assertSame(2, $validacion->fresh()->cantidad_llaves_confirmadas);
        $this->assertSame(2, $validacion->fresh()->datos_ingreso['cantidad_llaves_confirmadas']);
    }

    public function test_approved_empresa_goes_to_historial_while_particular_stays_in_active_queue(): void
    {
        $admin = $this->crearAdmin();

        $empresaAprobada = ValidacionDocumento::create([
            'placa' => 'EMP7777',
            'categoria_ingreso' => 'empresa',
            'estado_revision' => 'aprobada',
            'ruta_comprobante_pago' => 'validacion-documentos/1/comprobante.pdf',
            'ruta_contrato_generado' => null,
            'subido_por' => $admin->id,
            'revisado_por' => $admin->id,
            'revisado_en' => now(),
            'datos_documento' => ['placa' => 'EMP7777'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => ['id_vehiculo' => 'EMP7777'],
            'alertas_criticas' => 0,
        ]);

        $particularSinConstancia = ValidacionDocumento::create([
            'placa' => 'PAR8888',
            'categoria_ingreso' => 'particular',
            'estado_revision' => 'aprobada',
            'ruta_comprobante_pago' => 'validacion-documentos/2/comprobante.pdf',
            'ruta_contrato_generado' => null,
            'subido_por' => $admin->id,
            'revisado_por' => $admin->id,
            'revisado_en' => now(),
            'datos_documento' => ['placa' => 'PAR8888'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => ['id_vehiculo' => 'PAR8888'],
            'alertas_criticas' => 0,
        ]);

        // Bandeja activa: solo aparece Particular (esperando constancia), NO Empresa
        $this->actingAs($admin)
            ->get(route('validacion-documentos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('totalActivas', 1)
                ->where('totalHistorial', 1)
                ->has('validaciones.data', 1)
                ->where('validaciones.data.0.id', $particularSinConstancia->id),
            );

        // Historial de aprobaciones: aparece Empresa directamente sin requerir constancia
        $this->actingAs($admin)
            ->get(route('validacion-documentos.index', ['tab' => 'historial']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('tabActiva', 'historial')
                ->has('validaciones.data', 1)
                ->where('validaciones.data.0.id', $empresaAprobada->id),
            );
    }
}

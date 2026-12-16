<?php

namespace Tests\Feature;

use App\Models\TipoContrato;
use App\Models\User;
use App\Models\ValidacionDocumento;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CuvObligatorioParticularTest extends TestCase
{
    use RefreshDatabase;

    private function crearExpediente(User $usuario, string $placa, string $categoria, ?string $rutaCuv = null): ValidacionDocumento
    {
        return ValidacionDocumento::query()->create([
            'placa' => $placa,
            'categoria_ingreso' => $categoria,
            'ruta_documento' => 'validacion-documentos/matricula.jpg',
            'ruta_cuv' => $rutaCuv,
            'mime_type' => 'image/jpeg',
            'datos_documento' => ['placa' => $placa],
            'datos_oficiales' => ['placa' => $placa],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'estado_revision' => 'pendiente',
            'subido_por' => $usuario->id,
        ]);
    }

    public function test_particular_sin_cuv_bloquea_aprobar_y_rechazar_en_servidor(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administracion');

        $contrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        $exp = $this->crearExpediente($admin, 'PBC1001', 'particular', null);

        // Intentar aprobar sin CUV
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.decidir', $exp), [
                'decision' => 'aprobada',
                'id_tipo_contrato' => $contrato->id_tipo_contrato,
            ])
            ->assertSessionHasErrors('cuv');

        $this->assertSame('pendiente', $exp->fresh()->estado_revision);

        // Intentar rechazar sin CUV
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.decidir', $exp), [
                'decision' => 'rechazada',
                'id_tipo_contrato' => $contrato->id_tipo_contrato,
                'comentario_revision' => 'Prueba rechazo',
            ])
            ->assertSessionHasErrors('cuv');

        $this->assertSame('pendiente', $exp->fresh()->estado_revision);

        // Con CUV ya cargado, permite decidir normalmente
        $exp->update(['ruta_cuv' => 'validacion-documentos/1/cuv/cuv-demo.pdf']);

        $this->actingAs($admin)
            ->patch(route('validacion-documentos.decidir', $exp), [
                'decision' => 'rechazada',
                'id_tipo_contrato' => $contrato->id_tipo_contrato,
                'comentario_revision' => 'Rechazado tras revisar CUV',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('rechazada', $exp->fresh()->estado_revision);
    }

    public function test_empresa_y_nuevos_permiten_decidir_sin_cuv(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administracion');

        $contrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        $expEmpresa = $this->crearExpediente($admin, 'PBC2002', 'empresa', null);
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.decidir', $expEmpresa), [
                'decision' => 'rechazada',
                'id_tipo_contrato' => $contrato->id_tipo_contrato,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('rechazada', $expEmpresa->fresh()->estado_revision);

        $expNuevo = $this->crearExpediente($admin, 'NVO3003', 'nuevos', null);
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.decidir', $expNuevo), [
                'decision' => 'rechazada',
                'id_tipo_contrato' => $contrato->id_tipo_contrato,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame('rechazada', $expNuevo->fresh()->estado_revision);
    }
}

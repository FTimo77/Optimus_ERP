<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\ValidacionDocumento;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ValidacionDocumentosOcultarEmpresaVendedorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function crearExpediente(User $creador, string $placa, string $categoria, string $estado = 'pendiente'): ValidacionDocumento
    {
        return ValidacionDocumento::create([
            'placa' => $placa,
            'categoria_ingreso' => $categoria,
            'estado_revision' => $estado,
            'subido_por' => $creador->id,
            'datos_documento' => ['marca' => 'Toyota', 'modelo' => 'Corolla'],
            'datos_oficiales' => ['marca' => 'Toyota', 'modelo' => 'Corolla'],
            'comparacion' => [],
            'resumen_auditoria' => ['total_deudas' => 0],
            'datos_ingreso' => ['modelo' => 'Corolla'],
        ]);
    }

    public function test_vendedor_no_ve_expedientes_empresa_en_index_ni_contadores_y_recibe_403_en_show(): void
    {
        $vendedor = User::factory()->create();
        $vendedor->assignRole('Vendedor');

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $expEmpresa = $this->crearExpediente($admin, 'EMP1234', 'empresa');
        $expParticular = $this->crearExpediente($vendedor, 'PAR1234', 'particular');
        $expNuevos = $this->crearExpediente($admin, 'NUE1234', 'nuevos');

        // 1. Vendedor en index: solo ve particular y nuevos (2), nunca empresa
        $this->actingAs($vendedor)
            ->get(route('validacion-documentos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ValidacionDocumentos/Index')
                ->where('pendientes', 2)
                ->where('totalActivas', 2)
                ->has('validaciones.data', 2)
                ->where('validaciones.data', function ($items): bool {
                    $placas = collect($items)->pluck('placa')->all();

                    return ! in_array('EMP1234', $placas, true)
                        && in_array('PAR1234', $placas, true)
                        && in_array('NUE1234', $placas, true);
                })
            );

        // 2. Vendedor por URL directa a empresa -> 403
        $this->actingAs($vendedor)
            ->get(route('validacion-documentos.show', $expEmpresa))
            ->assertForbidden();

        // 3. Vendedor sí puede abrir particular y nuevos
        $this->actingAs($vendedor)
            ->get(route('validacion-documentos.show', $expParticular))
            ->assertOk();

        $this->actingAs($vendedor)
            ->get(route('validacion-documentos.show', $expNuevos))
            ->assertOk();

        // 4. Administrador sigue viendo los 3 y puede abrir empresa
        $this->actingAs($admin)
            ->get(route('validacion-documentos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ValidacionDocumentos/Index')
                ->where('pendientes', 3)
                ->where('totalActivas', 3)
            );

        $this->actingAs($admin)
            ->get(route('validacion-documentos.show', $expEmpresa))
            ->assertOk();
    }
}

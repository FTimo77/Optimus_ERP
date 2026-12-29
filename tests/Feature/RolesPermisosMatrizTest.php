<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RolesPermisosMatrizTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_administracion_y_administrativo_acceden_a_ingreso_y_bloquean_mis_ventas(): void
    {
        foreach (['Administracion', 'Administración', 'Administrativo'] as $rol) {
            $user = User::factory()->create();
            $user->assignRole($rol);

            $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('estadisticas.index'));
            $this->actingAs($user)->get(route('vehiculos.create'))->assertOk();
            $this->actingAs($user)->get(route('vehiculos.index'))->assertOk();
            $this->actingAs($user)->get(route('validacion-documentos.index'))->assertOk();
            $this->actingAs($user)->get(route('proveedores.index'))->assertOk();
            $this->actingAs($user)->get(route('admin.catalogos.index'))->assertOk();
            $this->actingAs($user)->get(route('estadisticas.index'))->assertOk();
            $this->actingAs($user)->get(route('mis-ventas.index'))->assertForbidden();
        }
    }

    public function test_vendedor_mantiene_acceso_comercial_documentos_estadisticas_propias_y_bloquea_operaciones(): void
    {
        $vendedor = User::factory()->create();
        $vendedor->assignRole('Vendedor');

        $this->actingAs($vendedor)->get(route('dashboard'))->assertRedirect(route('estadisticas.index'));
        $this->actingAs($vendedor)->get(route('vehiculos.create'))->assertOk();
        $this->actingAs($vendedor)->get(route('vehiculos.index'))->assertOk();
        $this->actingAs($vendedor)->get(route('validacion-documentos.index'))->assertOk();
        $this->actingAs($vendedor)->get(route('mis-ventas.index'))->assertOk();
        $this->actingAs($vendedor)->get(route('estadisticas.index'))->assertOk();

        $this->actingAs($vendedor)->get(route('compras.index'))->assertForbidden();
        $this->actingAs($vendedor)->get(route('bodega.index'))->assertForbidden();
        $this->actingAs($vendedor)->get(route('alistamiento.index'))->assertForbidden();
        $this->actingAs($vendedor)->get(route('conductor.index'))->assertForbidden();
        $this->actingAs($vendedor)->get(route('proveedores.index'))->assertForbidden();
        $this->actingAs($vendedor)->get(route('admin.catalogos.index'))->assertForbidden();
    }

    public function test_compras_bodega_alistamiento_y_conductor_tienen_bloqueado_ingreso_y_modulos_ajenos(): void
    {
        // Compras
        $compras = User::factory()->create();
        $compras->assignRole('Compras');

        $this->actingAs($compras)->get(route('dashboard'))->assertRedirect(route('compras.index'));
        $this->actingAs($compras)->get(route('compras.index'))->assertOk();
        $this->actingAs($compras)->get(route('vehiculos.index'))->assertOk();
        $this->actingAs($compras)->get(route('vehiculos.create'))->assertForbidden();
        $this->actingAs($compras)->post(route('vehiculos.store'), [])->assertForbidden();
        $this->actingAs($compras)->get(route('validacion-documentos.index'))->assertForbidden();
        $this->actingAs($compras)->get(route('bodega.index'))->assertForbidden();
        $this->actingAs($compras)->get(route('alistamiento.index'))->assertForbidden();
        $this->actingAs($compras)->get(route('conductor.index'))->assertForbidden();
        $this->actingAs($compras)->get(route('mis-ventas.index'))->assertForbidden();
        $this->actingAs($compras)->get(route('proveedores.index'))->assertForbidden();
        $this->actingAs($compras)->get(route('admin.catalogos.index'))->assertForbidden();

        // Bodega
        $bodega = User::factory()->create();
        $bodega->assignRole('Bodega');

        $this->actingAs($bodega)->get(route('dashboard'))->assertRedirect(route('bodega.index'));
        $this->actingAs($bodega)->get(route('bodega.index'))->assertOk();
        $this->actingAs($bodega)->get(route('vehiculos.index'))->assertOk();
        $this->actingAs($bodega)->get(route('vehiculos.create'))->assertForbidden();
        $this->actingAs($bodega)->post(route('vehiculos.store'), [])->assertForbidden();
        $this->actingAs($bodega)->get(route('validacion-documentos.index'))->assertForbidden();
        $this->actingAs($bodega)->get(route('compras.index'))->assertForbidden();
        $this->actingAs($bodega)->get(route('alistamiento.index'))->assertForbidden();
        $this->actingAs($bodega)->get(route('conductor.index'))->assertForbidden();
        $this->actingAs($bodega)->get(route('mis-ventas.index'))->assertForbidden();
        $this->actingAs($bodega)->get(route('proveedores.index'))->assertForbidden();
        $this->actingAs($bodega)->get(route('admin.catalogos.index'))->assertForbidden();

        // Alistamiento
        $alistamiento = User::factory()->create();
        $alistamiento->assignRole('Alistamiento');

        $this->actingAs($alistamiento)->get(route('dashboard'))->assertRedirect(route('alistamiento.index'));
        $this->actingAs($alistamiento)->get(route('alistamiento.index'))->assertOk();
        $this->actingAs($alistamiento)->get(route('vehiculos.index'))->assertOk();
        $this->actingAs($alistamiento)->get(route('vehiculos.create'))->assertForbidden();
        $this->actingAs($alistamiento)->post(route('vehiculos.store'), [])->assertForbidden();
        $this->actingAs($alistamiento)->get(route('validacion-documentos.index'))->assertForbidden();
        $this->actingAs($alistamiento)->get(route('compras.index'))->assertForbidden();
        $this->actingAs($alistamiento)->get(route('bodega.index'))->assertForbidden();
        $this->actingAs($alistamiento)->get(route('conductor.index'))->assertForbidden();
        $this->actingAs($alistamiento)->get(route('mis-ventas.index'))->assertForbidden();
        $this->actingAs($alistamiento)->get(route('proveedores.index'))->assertForbidden();
        $this->actingAs($alistamiento)->get(route('admin.catalogos.index'))->assertForbidden();

        // Conductor
        $conductor = User::factory()->create();
        $conductor->assignRole('Conductor');

        $this->actingAs($conductor)->get(route('dashboard'))->assertRedirect(route('conductor.index'));
        $this->actingAs($conductor)->get(route('vehiculos.create'))->assertForbidden();
        $this->actingAs($conductor)->post(route('vehiculos.store'), [])->assertForbidden();
    }

    public function test_administrador_puede_crear_usuarios_compras_y_vendedor_jefe_patio_y_pueden_iniciar_sesion(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $vendedorSinPermiso = User::factory()->create();
        $vendedorSinPermiso->assignRole('Vendedor');

        $patioNorte = \App\Models\Patio::firstOrCreate(['nombre' => 'Patio Norte']);
        $patioSur = \App\Models\Patio::firstOrCreate(['nombre' => 'Patio Sur']);

        // 1. No-administrador recibe 403
        $this->actingAs($vendedorSinPermiso)
            ->post(route('usuarios.store'), [
                'name' => 'Intruso',
                'email' => 'intruso@erp.test',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => 'Compras',
            ])
            ->assertForbidden();

        // 2. Admin crea usuario con rol Compras
        $this->actingAs($admin)
            ->post(route('usuarios.store'), [
                'name' => 'Ana Compras',
                'email' => 'ana.compras@erp.test',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => 'Compras',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $userCompras = User::where('email', 'ana.compras@erp.test')->firstOrFail();
        $this->assertTrue($userCompras->hasRole('Compras'));
        $this->assertFalse($userCompras->es_jefe_patio);

        // 3. Admin crea usuario Vendedor con Jefe de Patio y 2 patios asignados
        $this->actingAs($admin)
            ->post(route('usuarios.store'), [
                'name' => 'Carlos Jefe',
                'email' => 'carlos.jefe@erp.test',
                'password' => 'Password123!',
                'password_confirmation' => 'Password123!',
                'role' => 'Vendedor',
                'es_jefe_patio' => true,
                'patio_ids' => [$patioNorte->id_patio, $patioSur->id_patio],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $userJefe = User::where('email', 'carlos.jefe@erp.test')->firstOrFail();
        $this->assertTrue($userJefe->hasRole('Vendedor'));
        $this->assertTrue($userJefe->es_jefe_patio);
        $this->assertEqualsCanonicalizing(
            [$patioNorte->id_patio, $patioSur->id_patio],
            $userJefe->patiosACargo()->pluck('patios.id_patio')->map(static fn ($id): int => (int) $id)->all(),
        );

        // 4. Ambos aparecen en /usuarios y pueden iniciar sesión y acceder a sus módulos
        $this->actingAs($admin)
            ->get(route('usuarios.index'))
            ->assertOk();

        $this->actingAs($userCompras)->get(route('compras.index'))->assertOk();
        $this->actingAs($userJefe)->get(route('mis-ventas.index'))->assertOk();
    }
}

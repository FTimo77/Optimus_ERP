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
}

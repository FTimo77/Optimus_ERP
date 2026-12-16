<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdministracionMisVentasAccesoTest extends TestCase
{
    use RefreshDatabase;

    public function test_administracion_no_tiene_acceso_ni_permisos_para_mis_ventas(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $usuarioAdmin = User::factory()->create();
        $usuarioAdmin->assignRole('Administracion');

        $this->assertFalse($usuarioAdmin->can('vender vehiculo'));
        $this->assertFalse($usuarioAdmin->can('reservar vehiculo'));

        $this->actingAs($usuarioAdmin)
            ->get(route('mis-ventas.index'))
            ->assertForbidden();
    }

    public function test_vendedor_jefe_patio_y_administrador_pueden_acceder_a_mis_ventas(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        foreach (['Vendedor', 'Jefe de Patio', 'Administrador'] as $rol) {
            $usuario = User::factory()->create();
            $usuario->assignRole($rol);

            $this->actingAs($usuario)
                ->get(route('mis-ventas.index'))
                ->assertOk();
        }
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardRedirectTest extends TestCase
{
    use RefreshDatabase;

    public function test_administrador_redirige_a_estadisticas_desde_raiz_y_dashboard(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $this->actingAs($admin)
            ->get('/')
            ->assertRedirect(route('dashboard'));

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertRedirect(route('estadisticas.index'));
    }

    public function test_roles_operativos_sin_estadisticas_tienen_fallback_limpio(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $conductor = User::factory()->create();
        $conductor->assignRole('Conductor');

        $bodeguero = User::factory()->create();
        $bodeguero->assignRole('Bodega');

        $sinRol = User::factory()->create();

        $this->actingAs($conductor)
            ->get(route('dashboard'))
            ->assertRedirect(route('conductor.index'));

        $this->actingAs($bodeguero)
            ->get(route('dashboard'))
            ->assertRedirect(route('bodega.index'));

        $this->actingAs($sinRol)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Dashboard'));
    }
}

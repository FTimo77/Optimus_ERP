<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\User;
use App\Notifications\ErpAlertaNotification;
use App\Services\NotificacionService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NotificacionesErpTest extends TestCase
{
    use RefreshDatabase;

    public function test_servicio_envia_a_usuario_y_rol_sin_duplicar_destinatarios(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $multiRol = User::factory()->create();
        $multiRol->assignRole(['Administrador', 'Bodega']);

        $soloBodega = User::factory()->create();
        $soloBodega->assignRole('Bodega');

        NotificacionService::enviarAUsuarioYRol($multiRol, ['Administrador', 'Bodega'], [
            'categoria' => 'bodega_recepcion',
            'prioridad' => 'alta',
            'titulo' => 'Prueba deduplicación',
            'mensaje' => 'Debe llegar exactamente una vez a cada usuario.',
            'url_accion' => '/bodega',
            'referencia_placa' => 'PBA9001',
            'actor_nombre' => 'Sistema',
        ]);

        $this->assertSame(1, $multiRol->unreadNotifications()->count());
        $this->assertSame(1, $soloBodega->unreadNotifications()->count());
    }

    public function test_canal_mail_respeta_config_y_preferencia_del_usuario(): void
    {
        $usuarioConCorreo = User::factory()->create(['recibir_notificaciones_correo' => true]);
        $usuarioSinCorreo = User::factory()->create(['recibir_notificaciones_correo' => false]);

        $notificacion = new ErpAlertaNotification([
            'categoria' => 'conductor_asignado',
            'prioridad' => 'alta',
            'titulo' => 'Retiro urgente',
            'mensaje' => 'Retirar unidad asignada.',
            'url_accion' => '/conductor',
        ]);

        // Por defecto solo database
        config(['notificaciones_erp.canales_activos' => ['database']]);
        $this->assertSame(['database'], $notificacion->via($usuarioConCorreo));

        // Al habilitar mail globalmente, respeta recibir_notificaciones_correo
        config(['notificaciones_erp.canales_activos' => ['database', 'mail']]);
        $this->assertSame(['database', 'mail'], $notificacion->via($usuarioConCorreo));
        $this->assertSame(['database'], $notificacion->via($usuarioSinCorreo));
    }

    public function test_asignar_conductor_dispara_notificacion_y_permite_leer_y_redirigir(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $conductor = User::factory()->create();
        $conductor->assignRole('Conductor');

        $orden = AlistamientoVehiculo::query()->create([
            'placa_referencia' => 'PBA9123',
            'estado' => 'listo_para_retirar',
            'prioridad' => 'media',
            'checklist_verificacion' => [],
        ]);

        $this->actingAs($alistador)
            ->post(route('alistamiento.asignar-conductor', $orden->id_alistamiento), [
                'conductor_user_id' => $conductor->id,
                'prioridad' => 'alta',
            ])
            ->assertRedirect();

        $notif = $conductor->unreadNotifications()->first();
        $this->assertNotNull($notif);
        $this->assertSame('conductor_asignado', $notif->data['categoria']);
        $this->assertSame('alta', $notif->data['prioridad']);
        $this->assertSame('/conductor', $notif->data['url_accion']);
        $this->assertSame('PBA9123', $notif->data['referencia_placa']);

        // Inertia comparte el conteo en auth.notificaciones
        $this->actingAs($conductor)
            ->get(route('notificaciones.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Notificaciones/Index')
                ->where('auth.notificaciones.no_leidas_count', 1)
                ->where('noLeidasCount', 1)
            );

        // Al hacer clic en la notificación, marca como leída y redirige a /conductor
        $this->actingAs($conductor)
            ->post(route('notificaciones.leer', $notif->id), ['redirigir' => true])
            ->assertRedirect('/conductor');

        $this->assertSame(0, $conductor->unreadNotifications()->count());

        // Marcar todas como leídas
        NotificacionService::enviarAUsuario($conductor, [
            'categoria' => 'conductor_asignado',
            'titulo' => 'Segunda alerta',
            'mensaje' => 'Otra orden.',
            'url_accion' => '/conductor',
        ]);
        $this->assertSame(1, $conductor->unreadNotifications()->count());

        $this->actingAs($conductor)
            ->post(route('notificaciones.leer-todas'))
            ->assertRedirect();

        $this->assertSame(0, $conductor->unreadNotifications()->count());
    }
}

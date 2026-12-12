<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_combustible;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ConductorSistemaMecanicoTest extends TestCase
{
    use RefreshDatabase;

    public function test_normaliza_checklist_sencillo_con_sistema_electrico_y_mecanico(): void
    {
        $porDefecto = AlistamientoVehiculo::checklistSencilloPorDefecto();
        $this->assertTrue($porDefecto['todo_electrico_ok']);
        $this->assertSame([], $porDefecto['fallos_electricos']);
        $this->assertTrue($porDefecto['todo_mecanico_ok']);
        $this->assertSame([], $porDefecto['fallos_mecanicos']);
        $this->assertSame('', $porDefecto['fallos_mecanicos_detalle']);

        $conFallos = AlistamientoVehiculo::normalizarChecklistSencillo([
            'todo_electrico_ok' => false,
            'fallos_electricos' => ['Alertas tablero', 'Luces', 'Alertas tablero'],
            'fallos_electricos_detalle' => 'Check engine encendido',
            'todo_mecanico_ok' => false,
            'fallos_mecanicos' => ['Aceite', 'Pastillas de frenos', 'Caja', 'Aceite'],
            'fallos_mecanicos_detalle' => 'Fuga de aceite y ruido en frenos',
        ]);

        $this->assertFalse($conFallos['todo_electrico_ok']);
        $this->assertSame(['Alertas tablero', 'Luces'], $conFallos['fallos_electricos']);
        $this->assertSame('Check engine encendido', $conFallos['fallos_electricos_detalle']);

        $this->assertFalse($conFallos['todo_mecanico_ok']);
        $this->assertSame(['Aceite', 'Pastillas de frenos', 'Caja'], $conFallos['fallos_mecanicos']);
        $this->assertSame('Fuga de aceite y ruido en frenos', $conFallos['fallos_mecanicos_detalle']);

        // Al marcar "Todo está bien", limpia cualquier fallo residual
        $todoOk = AlistamientoVehiculo::normalizarChecklistSencillo([
            'todo_electrico_ok' => true,
            'fallos_electricos' => ['Alertas tablero'],
            'fallos_electricos_detalle' => 'Texto residual',
            'todo_mecanico_ok' => true,
            'fallos_mecanicos' => ['Embrague', 'Bandas'],
            'fallos_mecanicos_detalle' => 'Texto residual mecánico',
        ]);

        $this->assertTrue($todoOk['todo_electrico_ok']);
        $this->assertSame([], $todoOk['fallos_electricos']);
        $this->assertSame('', $todoOk['fallos_electricos_detalle']);
        $this->assertTrue($todoOk['todo_mecanico_ok']);
        $this->assertSame([], $todoOk['fallos_mecanicos']);
        $this->assertSame('', $todoOk['fallos_mecanicos_detalle']);
    }

    public function test_conductor_puede_guardar_fallos_electricos_y_mecanicos_y_generar_alerta_compras(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $conductor = User::factory()->create();
        $conductor->assignRole('Conductor');

        $orden = AlistamientoVehiculo::query()->create([
            'placa_referencia' => 'PBA1234',
            'estado' => 'en_traslado',
            'prioridad' => 'alta',
            'conductor_user_id' => $conductor->id,
            'checklist_verificacion' => [],
        ]);

        $response = $this->actingAs($conductor)->post(
            route('conductor.recibir-y-entregar', $orden->id_alistamiento),
            [
                'checklist_sencillo' => [
                    'gata' => 'presente',
                    'llave_ruedas' => 'presente',
                    'palancas' => 'no_aplica',
                    'tapacubos' => 'presente',
                    'estado_llanta_emergencia' => 'buen_estado',
                    'todo_electrico_ok' => false,
                    'fallos_electricos' => ['Alertas tablero'],
                    'fallos_electricos_detalle' => 'Luz de ABS encendida en tablero',
                    'todo_mecanico_ok' => false,
                    'fallos_mecanicos' => ['Aceite', 'Rulimanes', 'Pastillas de frenos'],
                    'fallos_mecanicos_detalle' => 'Requiere cambio de aceite y revisión de rulimán delantero',
                ],
                'checklist_documentacion' => [
                    'tiene_matricula' => true,
                    'tiene_rtv' => true,
                    'tiene_llaves' => true,
                    'cantidad_llaves_recibidas' => 2,
                ],
                'entregar_a_alistamiento' => false,
            ],
        );

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $orden->refresh();
        $sencillo = $orden->checklist_sencillo;

        $this->assertFalse($sencillo['todo_electrico_ok']);
        $this->assertSame(['Alertas tablero'], $sencillo['fallos_electricos']);
        $this->assertFalse($sencillo['todo_mecanico_ok']);
        $this->assertSame(['Aceite', 'Rulimanes', 'Pastillas de frenos'], $sencillo['fallos_mecanicos']);
        $this->assertSame(
            'Requiere cambio de aceite y revisión de rulimán delantero',
            $sencillo['fallos_mecanicos_detalle'],
        );

        $solicitudes = SolicitudCompraAlistamiento::query()
            ->where('id_alistamiento', $orden->id_alistamiento)
            ->get();

        // Dos solicitudes individuales separadas: una para Sistema Eléctrico y otra para Sistema Mecánico
        $this->assertCount(2, $solicitudes);
        $categorias = $solicitudes->pluck('categoria_item')->all();
        $this->assertContains('Sistema Eléctrico', $categorias);
        $this->assertContains('Sistema Mecánico', $categorias);

        $solMecanica = $solicitudes->firstWhere('categoria_item', 'Sistema Mecánico');
        $this->assertNotNull($solMecanica);
        $this->assertCount(1, $solMecanica->items_faltantes);
        $this->assertStringContainsString('Aceite, Rulimanes, Pastillas de frenos', $solMecanica->items_faltantes[0]['detalle']);
        $this->assertSame('simplificado', $orden->tipo_checklist);
    }

    public function test_conductor_genera_solicitudes_individuales_por_cada_herramienta_faltante_sin_duplicar(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $conductor = User::factory()->create(['name' => 'Pedro Conductor']);
        $conductor->assignRole('Conductor');

        $comprasUser = User::factory()->create(['name' => 'Sofía Compras']);
        $comprasUser->assignRole('Compras');

        $orden = AlistamientoVehiculo::query()->create([
            'placa_referencia' => 'PBA7788',
            'conductor_user_id' => $conductor->id,
            'estado' => 'en_traslado',
            'prioridad' => 'alta',
            'fecha_inicio' => now(),
        ]);

        $payload = [
            'tipo_checklist' => 'simplificado',
            'checklist_sencillo' => [
                'gata' => 'faltante',
                'llave_ruedas' => 'faltante',
                'tapacubos' => 'faltante',
                'estado_llanta_emergencia' => 'buen_estado',
                'todo_electrico_ok' => true,
                'todo_mecanico_ok' => true,
            ],
            'entregar_a_alistamiento' => false,
        ];

        // 1. Enviar recepción con 3 herramientas faltantes
        $this->actingAs($conductor)
            ->post(route('conductor.recibir-y-entregar', $orden), $payload)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // 2. Reenviar la misma orden NO debe duplicar solicitudes
        $this->actingAs($conductor)
            ->post(route('conductor.recibir-y-entregar', $orden), $payload)
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $solicitudes = SolicitudCompraAlistamiento::query()
            ->where('id_alistamiento', $orden->id_alistamiento)
            ->get();

        $this->assertCount(3, $solicitudes);
        $itemsCreados = $solicitudes->map(fn ($s) => $s->items_faltantes[0]['item'] ?? null)->sort()->values()->all();
        $this->assertSame(['Gata hidráulica / mecánica', 'Llave de ruedas', 'Tapacubos'], $itemsCreados);

        foreach ($solicitudes as $sol) {
            $this->assertSame('Conductor - Recepción', $sol->origen);
            $this->assertSame('Herramienta / Accesorio', $sol->categoria_item);
            $this->assertSame('pendiente', $sol->estado);
            $this->assertCount(1, $sol->items_faltantes);
        }

        // 3. Notificación al rol Compras refleja la placa y los 3 requerimientos
        $notif = $comprasUser->unreadNotifications()->first();
        $this->assertNotNull($notif);
        $this->assertStringContainsString('PBA7788', $notif->data['titulo']);
        $this->assertStringContainsString('3 requerimiento(s)', $notif->data['titulo']);

        // 4. Compras muestra 1 tarjeta agrupada para PBA7788 con 3 requerimientos individuales
        $this->actingAs($comprasUser)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Compras/Index')
                ->where('vehiculos.0.placa', 'PBA7788')
                ->where('vehiculos.0.total_pendientes', 3)
                ->has('vehiculos.0.solicitudes', 3));
    }

    public function test_alistamiento_muestra_tipo_checklist_simplificado_y_completo_y_documentacion(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $conductor = User::factory()->create();
        $conductor->assignRole('Conductor');

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'Toyota']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'Automóvil']);
        $pais = Pais::firstOrCreate(['nombre' => 'Japón']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'Blanco']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Automática']);
        $patio = Patio::firstOrCreate(['nombre' => 'Alistamiento']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'En Alistamiento']);

        $vehiculoSimplificado = Vehiculo::query()->create([
            'id_vehiculo' => 'PBA2001',
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'Corolla',
            'anio' => 2022,
            'motor' => 'MOT2001',
            'chasis' => 'CHA2001',
            'cilindraje' => 1800,
            'kilometraje' => 25000,
            'costo_adquisicion' => 15000,
            'precio_venta' => 18000,
        ]);

        $vehiculoCompleto = Vehiculo::query()->create([
            'id_vehiculo' => 'PBA2002',
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'Yaris',
            'anio' => 2023,
            'motor' => 'MOT2002',
            'chasis' => 'CHA2002',
            'cilindraje' => 1500,
            'kilometraje' => 12000,
            'costo_adquisicion' => 14000,
            'precio_venta' => 16500,
        ]);

        $ordenSimplificado = AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $vehiculoSimplificado->id_vehiculo,
            'placa_referencia' => $vehiculoSimplificado->id_vehiculo,
            'estado' => 'en_traslado',
            'prioridad' => 'alta',
            'conductor_user_id' => $conductor->id,
            'checklist_verificacion' => [],
        ]);

        $ordenCompleto = AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $vehiculoCompleto->id_vehiculo,
            'placa_referencia' => $vehiculoCompleto->id_vehiculo,
            'estado' => 'en_traslado',
            'prioridad' => 'media',
            'conductor_user_id' => $conductor->id,
            'checklist_verificacion' => [],
        ]);

        // 1) Entrega usando únicamente Checklist Simplificado
        $this->actingAs($conductor)->post(
            route('conductor.recibir-y-entregar', $ordenSimplificado->id_alistamiento),
            [
                'checklist_sencillo' => [
                    'gata' => 'faltante',
                    'llave_ruedas' => 'presente',
                    'todo_electrico_ok' => true,
                    'todo_mecanico_ok' => true,
                ],
                'checklist_documentacion' => [
                    'tiene_matricula' => true,
                    'tiene_rtv' => false,
                    'tiene_llaves' => true,
                    'cantidad_llaves_recibidas' => 2,
                ],
                'entregar_a_alistamiento' => true,
            ],
        )->assertRedirect();

        // 2) Entrega marcando ítems del Checklist Completo
        $this->actingAs($conductor)->post(
            route('conductor.recibir-y-entregar', $ordenCompleto->id_alistamiento),
            [
                'checklist_sencillo' => [
                    'gata' => 'presente',
                    'llave_ruedas' => 'presente',
                    'todo_electrico_ok' => true,
                    'todo_mecanico_ok' => true,
                ],
                'checklist_completo' => [
                    'items' => [
                        'revision_mecanica' => true,
                        'carroceria_pintura' => true,
                    ],
                ],
                'checklist_documentacion' => [
                    'tiene_matricula' => true,
                    'tiene_rtv' => true,
                    'tiene_llaves' => true,
                    'cantidad_llaves_recibidas' => 1,
                ],
                'entregar_a_alistamiento' => true,
            ],
        )->assertRedirect();

        $this->assertSame('simplificado', $ordenSimplificado->fresh()->tipo_checklist);
        $this->assertSame('completo', $ordenCompleto->fresh()->tipo_checklist);

        $this->actingAs($alistador)
            ->get(route('alistamiento.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Alistamiento/Index')
                ->has('vehiculos', 2)
                ->where('vehiculos', function ($vehiculos): bool {
                    $porPlaca = collect($vehiculos)->keyBy('placa');

                    return $porPlaca['PBA2001']['tipo_checklist'] === 'simplificado'
                        && $porPlaca['PBA2001']['checklist_documentacion']['tiene_matricula'] === true
                        && $porPlaca['PBA2001']['checklist_documentacion']['tiene_rtv'] === false
                        && $porPlaca['PBA2001']['checklist_documentacion']['cantidad_llaves_recibidas'] === 2
                        && $porPlaca['PBA2002']['tipo_checklist'] === 'completo';
                })
            );
    }
}

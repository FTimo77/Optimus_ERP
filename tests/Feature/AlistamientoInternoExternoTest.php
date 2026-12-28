<?php

namespace Tests\Feature;

use App\Models\AlistamientoInternoActividad;
use App\Models\AlistamientoInternoOrden;
use App\Models\AlistamientoPreparacionServicio;
use App\Models\AlistamientoVehiculo;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Tipo_combustible;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AlistamientoInternoExternoTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculo(string $placa, string $nombrePatio = 'Alistamiento', string $nombreEstado = 'En Alistamiento'): Vehiculo
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'Chevrolet']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']);
        $pais = Pais::firstOrCreate(['nombre' => 'Ecuador']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'Gris']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Automática']);
        $patio = Patio::firstOrCreate(['nombre' => $nombrePatio]);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => $nombreEstado]);

        return Vehiculo::query()->create([
            'id_vehiculo' => $placa,
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'metodo_ingreso' => 'particular',
            'modelo' => 'Tracker Turbo',
            'anio' => 2023,
            'motor' => 'MOT'.$placa,
            'chasis' => 'CHA'.$placa,
            'cilindraje' => 1200,
            'kilometraje' => 18500,
            'costo_adquisicion' => 15000,
            'precio_venta' => 17900,
        ]);
    }

    public function test_roles_patios_bodega_y_autorizacion_de_rutas(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertDatabaseHas('patios', ['nombre' => 'Bodega 1']);
        $this->assertDatabaseHas('patios', ['nombre' => 'Bodega 2']);
        $this->assertDatabaseHas('roles', ['name' => 'Alistamiento Interno']);
        $this->assertDatabaseHas('roles', ['name' => 'Alistamiento Externo']);

        $userInterno = User::factory()->create();
        $userInterno->assignRole('Alistamiento Interno');

        $userExterno = User::factory()->create();
        $userExterno->assignRole('Alistamiento Externo');

        $this->actingAs($userInterno)
            ->get(route('dashboard'))
            ->assertRedirect(route('alistamiento-interno.index'));

        $this->actingAs($userExterno)
            ->get(route('dashboard'))
            ->assertRedirect(route('alistamiento-externo.index'));

        $this->actingAs($userInterno)->get(route('alistamiento-interno.index'))->assertOk();
        $this->actingAs($userInterno)->get(route('alistamiento-externo.index'))->assertForbidden();

        $this->actingAs($userExterno)->get(route('alistamiento-externo.index'))->assertOk();
        $this->actingAs($userExterno)->get(route('alistamiento-interno.index'))->assertForbidden();
    }

    public function test_etapa1_calcula_minutos_orden_trabajo_y_hereda_a_interno_y_lijado_a_externo(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $userInterno = User::factory()->create();
        $userInterno->assignRole('Alistamiento Interno');

        $userExterno = User::factory()->create();
        $userExterno->assignRole('Alistamiento Externo');

        $vehiculo = $this->crearVehiculo('PBA9101', 'Alistamiento', 'En Alistamiento');

        // Guardar Etapa 1 con lijado externo = true y los 5 niveles de Orden de Trabajo Interna:
        // Techo N2 (60) + Asientos N3 (90) + Piso N1 (30) + Entradas N2 (60) + Chasis N2 (90) = 330 min
        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa1.guardar', $vehiculo->id_vehiculo), [
                'inspeccion' => [
                    'requiere_lijado_externo' => true,
                    'orden_trabajo_interno' => [
                        'niveles' => [
                            'Techo' => 2,
                            'Asientos' => 3,
                            'Piso' => 1,
                            'Entradas' => 2,
                            'Chasis' => 2,
                        ],
                    ],
                ],
            ])
            ->assertSessionHasNoErrors();

        $alistamiento = AlistamientoVehiculo::query()
            ->where('id_vehiculo', 'PBA9101')
            ->firstOrFail();

        $this->assertTrue((bool) $alistamiento->requiere_lijado_externo);
        $this->assertSame(330, $alistamiento->orden_trabajo_interno['total_minutos']);

        // Simular que el vehículo ya completó Etapa 4 con patio definitivo y fue retirado por conductor
        $patioPrincipal = Patio::firstOrCreate(['nombre' => 'Patio Principal']);
        $estadoDisponible = Estado_vehiculo::firstOrCreate(['nombre' => 'Disponible']);
        $alistamiento->update([
            'estado' => 'completado',
            'patio_destino_id' => $patioPrincipal->id_patio,
            'retiro_confirmado_en' => now(),
            'entregado_alistamiento_en' => now(),
            'fecha_finalizacion' => now(),
        ]);
        $vehiculo->update([
            'id_patio' => $patioPrincipal->id_patio,
            'id_estado' => $estadoDisponible->id_estado,
        ]);

        // Verificar herencia en Alistamiento Interno (330 min, P1: Etapa 4)
        $this->actingAs($userInterno)
            ->get(route('alistamiento-interno.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('AlistamientoInterno/Index')
                ->where('cola.0.id_vehiculo', 'PBA9101')
                ->where('cola.0.prioridad_badge', 'P1: Etapa 4')
                ->where('cola.0.minutos_estimados', 330)
                ->where('cola.0.heredada_etapa1', true)
            );

        // Verificar herencia de lijado opcional en Alistamiento Externo:
        // Lijado (45) + Pulido vehículo (180) + Lavado (30) + Encerado (30) = 285 min
        $this->actingAs($userExterno)
            ->get(route('alistamiento-externo.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('AlistamientoExterno/Index')
                ->where('cola.0.id_vehiculo', 'PBA9101')
                ->where('cola.0.prioridad_badge', 'P1: 4 etapas listas')
                ->where('cola.0.requiere_lijado_etapa1', true)
                ->where('cola.0.etiqueta_pulido_etapa4', 'Pulido (180 min)')
                ->where('cola.0.minutos_estimados', 285)
            );
    }

    public function test_exclusion_mutua_colas_en_cascada_capacidad_480_min_y_hallazgo_pintura(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $userInterno = User::factory()->create();
        $userInterno->assignRole('Alistamiento Interno');

        $userExterno = User::factory()->create();
        $userExterno->assignRole('Alistamiento Externo');

        $jefeAlistamiento = User::factory()->create();
        $jefeAlistamiento->assignRole('Jefe de Alistamiento');

        $patioComercial = Patio::firstOrCreate(['nombre' => 'Patio Sur']);

        // 1) Vehículo P1 (Etapa 4 / 4 etapas listas)
        $autoP1 = $this->crearVehiculo('PBA9201', 'Patio Sur', 'Disponible');
        AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $autoP1->id_vehiculo,
            'placa_referencia' => $autoP1->id_vehiculo,
            'estado' => 'completado',
            'patio_destino_id' => $patioComercial->id_patio,
            'retiro_confirmado_en' => now(),
            'entregado_alistamiento_en' => now(),
            'fecha_finalizacion' => now(),
            'orden_trabajo_interno' => AlistamientoInternoActividad::normalizarOrdenTrabajoInterno([
                'niveles' => ['Techo' => 1, 'Asientos' => 2, 'Piso' => 1], // 30 + 60 + 30 = 120 min
            ]),
        ]);

        // 2) Vehículo P2 en Interno (Bodega 1) y P2 en Externo (Retirado por conductor)
        $autoP2 = $this->crearVehiculo('PBA9202', 'Bodega 1', 'En Alistamiento');
        AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $autoP2->id_vehiculo,
            'placa_referencia' => $autoP2->id_vehiculo,
            'estado' => 'en_proceso',
            'retiro_confirmado_en' => now(),
            'entregado_alistamiento_en' => now(),
            'orden_trabajo_interno' => AlistamientoInternoActividad::normalizarOrdenTrabajoInterno([
                'niveles' => ['Techo' => 2, 'Piso' => 2], // 60 + 60 = 120 min
            ]),
        ]);

        // 3) Vehículo P3 en Interno (En Pintura desde Alistamiento)
        $autoP3 = $this->crearVehiculo('PBA9203', 'Alistamiento', 'En Alistamiento');
        $ordenAlistP3 = AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $autoP3->id_vehiculo,
            'placa_referencia' => $autoP3->id_vehiculo,
            'estado' => 'en_proceso',
            'orden_trabajo_interno' => AlistamientoInternoActividad::normalizarOrdenTrabajoInterno([
                'niveles' => ['Chasis' => 2], // 90 min
            ]),
        ]);
        AlistamientoPreparacionServicio::query()->create([
            'id_vehiculo' => $autoP3->id_vehiculo,
            'orden_alistamiento_id' => $ordenAlistP3->id_alistamiento,
            'tipo_servicio' => 'pintura',
            'es_opcional' => true,
            'estado' => 'pendiente',
            'descripcion_trabajo' => 'Pintar capó',
        ]);

        // Verificar orden en cascada P1 -> P2 -> P3 en Alistamiento Interno
        $this->actingAs($userInterno)
            ->get(route('alistamiento-interno.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('cola.0.id_vehiculo', 'PBA9201')
                ->where('cola.0.prioridad_badge', 'P1: Etapa 4')
                ->where('cola.1.id_vehiculo', 'PBA9202')
                ->where('cola.1.prioridad_badge', 'P2: Bodega 1/2')
                ->where('cola.2.id_vehiculo', 'PBA9203')
                ->where('cola.2.prioridad_badge', 'P3: En Pintura')
            );

        // Si intenta iniciar P2 mientras P1 está pendiente y libre, la cascada lo impide
        $this->actingAs($userInterno)
            ->post(route('alistamiento-interno.iniciar', $autoP2->id_vehiculo))
            ->assertSessionHasErrors(['prioridad']);

        // Iniciar P1 en Alistamiento Externo -> bloquea P1 en Interno (exclusión mutua) y destraba P2 en Interno!
        $hoy = now()->toDateString();
        $this->actingAs($userExterno)
            ->post(route('alistamiento-externo.iniciar', $autoP1->id_vehiculo), [
                'fecha_planificada' => $hoy,
            ])
            ->assertSessionHasNoErrors();

        // Exclusión mutua: Interno NO puede iniciar PBA9201 mientras está en_proceso en Externo
        $this->actingAs($userInterno)
            ->post(route('alistamiento-interno.iniciar', $autoP1->id_vehiculo))
            ->assertSessionHasErrors(['vehiculo']);

        // En la cola de Interno, PBA9201 aparece con badge "En Alistamiento Externo" y PBA9202 queda desbloqueado en cascada
        $this->actingAs($userInterno)
            ->get(route('alistamiento-interno.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('cola.0.badge_bloqueo', 'En Alistamiento Externo')
                ->where('resumenCola.nivel_activo_cascada', 2)
                ->where('cola.1.bloqueado_por_cascada', false)
            );

        // Ahora Interno SÍ puede iniciar PBA9202 (P2: Bodega 1, 120 min) y planificar PBA9203 (90 min) para hoy
        $this->actingAs($userInterno)
            ->post(route('alistamiento-interno.iniciar', $autoP2->id_vehiculo), [
                'fecha_planificada' => $hoy,
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($userInterno)
            ->post(route('alistamiento-interno.planificar', $autoP3->id_vehiculo), [
                'fecha_planificada' => $hoy,
            ])
            ->assertSessionHasNoErrors();

        // Capacidad diaria en Interno: 120 + 90 = 210 / 480 min (disponible 270 min)
        $this->actingAs($userInterno)
            ->get(route('alistamiento-interno.index', ['fecha' => $hoy]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('capacidadDiaria.maximo_minutos', 480)
                ->where('capacidadDiaria.minutos_planificados_hoy', 210)
                ->where('capacidadDiaria.minutos_disponibles_hoy', 270)
            );

        // Exclusión mutua inversa: Externo NO puede iniciar ni registrar pintura en PBA9202 mientras Interno lo tiene en_proceso
        $this->actingAs($userExterno)
            ->post(route('alistamiento-externo.iniciar', $autoP2->id_vehiculo))
            ->assertSessionHasErrors(['vehiculo']);

        // Interno completa PBA9202 -> lo libera para Externo
        $this->actingAs($userInterno)
            ->post(route('alistamiento-interno.completar', $autoP2->id_vehiculo))
            ->assertSessionHasNoErrors();

        // Externo registra hallazgo de pintura en PBA9202 -> guarda piezas y notifica a Jefe de Alistamiento sin tocar servicios externos
        $serviciosPreviosCount = AlistamientoPreparacionServicio::query()->count();

        $this->actingAs($userExterno)
            ->post(route('alistamiento-externo.pintura', $autoP2->id_vehiculo), [
                'requiere_pintura' => true,
                'piezas_pintura' => ['Parachoques delantero', 'Puerta del. der.'],
            ])
            ->assertSessionHasNoErrors();

        $ordenExternaP2 = AlistamientoInternoOrden::query()
            ->where('id_vehiculo', 'PBA9202')
            ->where('modulo', 'externo')
            ->firstOrFail();

        $this->assertTrue($ordenExternaP2->requiere_pintura);
        $this->assertSame(['Parachoques delantero', 'Puerta del. der.'], $ordenExternaP2->piezas_pintura);
        $this->assertSame($serviciosPreviosCount, AlistamientoPreparacionServicio::query()->count());
        $this->assertGreaterThan(0, $jefeAlistamiento->fresh()->unreadNotifications()->count());
    }

    public function test_alistamiento_interno_solo_permite_ejecutar_actividades_asignadas_en_etapa1(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $userInterno = User::factory()->create();
        $userInterno->assignRole('Alistamiento Interno');

        $patio = Patio::firstOrCreate(['nombre' => 'Patio Norte']);
        $vehiculo = $this->crearVehiculo('PBA9301', 'Patio Norte', 'Disponible');

        // Solo Techo N1 (30 min) y Asientos N2 (60 min) fueron asignados en Etapa 1
        AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'placa_referencia' => $vehiculo->id_vehiculo,
            'estado' => 'completado',
            'patio_destino_id' => $patio->id_patio,
            'fecha_finalizacion' => now(),
            'orden_trabajo_interno' => AlistamientoInternoActividad::normalizarOrdenTrabajoInterno([
                'niveles' => ['Techo' => 1, 'Asientos' => 2],
            ]),
        ]);

        $hoy = now()->toDateString();

        // Intentar planificar un área NO asignada en Etapa 1 ('Piso') debe ser rechazado
        $this->actingAs($userInterno)
            ->post(route('alistamiento-interno.planificar', $vehiculo->id_vehiculo), [
                'fecha_planificada' => $hoy,
                'areas_ejecutar' => ['Techo', 'Piso'],
            ])
            ->assertSessionHasErrors(['areas_ejecutar']);

        // Planificar únicamente 'Asientos' (60 min) debe reflejar 60 / 480 min en la capacidad diaria
        $this->actingAs($userInterno)
            ->post(route('alistamiento-interno.planificar', $vehiculo->id_vehiculo), [
                'fecha_planificada' => $hoy,
                'areas_ejecutar' => ['Asientos'],
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($userInterno)
            ->get(route('alistamiento-interno.index', ['fecha' => $hoy]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('capacidadDiaria.minutos_planificados_hoy', 60)
                ->where('capacidadDiaria.minutos_disponibles_hoy', 420)
                ->where('cola.0.minutos_asignados_etapa1', 90)
                ->where('cola.0.minutos_estimados', 60)
                ->where('cola.0.areas_ejecutar', ['Asientos'])
            );

        // Iniciar con ambas actividades asignadas en Etapa 1 ('Techo' + 'Asientos' = 90 min)
        $this->actingAs($userInterno)
            ->post(route('alistamiento-interno.iniciar', $vehiculo->id_vehiculo), [
                'fecha_planificada' => $hoy,
                'areas_ejecutar' => ['Techo', 'Asientos'],
            ])
            ->assertSessionHasNoErrors();

        $orden = AlistamientoInternoOrden::query()
            ->where('id_vehiculo', 'PBA9301')
            ->where('modulo', 'interno')
            ->firstOrFail();

        $this->assertSame(90, $orden->minutos_estimados);
        $this->assertSame(['Techo', 'Asientos'], $orden->detalle_orden_trabajo['areas_ejecutar']);
    }

    public function test_etapa4_pulir_vs_pasar_maquina_y_tiempos_camioneta_en_alistamiento_externo(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $userExterno = User::factory()->create();
        $userExterno->assignRole('Alistamiento Externo');

        $patio = Patio::firstOrCreate(['nombre' => 'Patio Principal']);

        // 1) Vehículo estándar finalizado en Etapa 4 con "Solo pasar máquina" (sin lijado):
        // Pasar máquina (30) + Lavado (30) + Encerado (30) = 90 min
        $autoMaquina = $this->crearVehiculo('PBA9401', 'Alistamiento', 'En Alistamiento');
        AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $autoMaquina->id_vehiculo,
            'placa_referencia' => $autoMaquina->id_vehiculo,
            'estado' => 'en_proceso',
            'requiere_lijado_externo' => false,
        ]);

        $this->actingAs($alistador)
            ->post(route('alistamiento.finalizar', $autoMaquina->id_vehiculo), [
                'id_patio' => $patio->id_patio,
                'kilometraje' => 18600,
                'tipo_pulido_externo' => 'pasar_maquina',
            ])
            ->assertSessionHasNoErrors();

        // 2) Camioneta finalizada en Etapa 4 con "Pulir" + Lijado en Etapa 1:
        // Lijado (45) + Pulido Camioneta (240) + Lavado (30) + Encerado (30) = 345 min
        $claseCamioneta = Clase_Vehiculo::firstOrCreate(['nombre' => 'Camioneta']);
        $camioneta = $this->crearVehiculo('PBA9402', 'Alistamiento', 'En Alistamiento');
        $camioneta->update(['id_clase' => $claseCamioneta->id_clase]);

        AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $camioneta->id_vehiculo,
            'placa_referencia' => $camioneta->id_vehiculo,
            'estado' => 'en_proceso',
            'requiere_lijado_externo' => true,
        ]);

        $this->actingAs($alistador)
            ->post(route('alistamiento.finalizar', $camioneta->id_vehiculo), [
                'id_patio' => $patio->id_patio,
                'kilometraje' => 19000,
                'tipo_pulido_externo' => 'pulir',
            ])
            ->assertSessionHasNoErrors();

        $hoy = now()->toDateString();

        // Verificar detección y cálculo exacto en Alistamiento Externo
        $this->actingAs($userExterno)
            ->get(route('alistamiento-externo.index', ['fecha' => $hoy]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('cola.0.id_vehiculo', 'PBA9401')
                ->where('cola.0.tipo_pulido_etapa4', 'pasar_maquina')
                ->where('cola.0.etiqueta_pulido_etapa4', 'Pasar máquina (30 min)')
                ->where('cola.0.minutos_estimados', 90)
                ->where('cola.1.id_vehiculo', 'PBA9402')
                ->where('cola.1.es_camioneta', true)
                ->where('cola.1.tipo_pulido_etapa4', 'pulir')
                ->where('cola.1.etiqueta_pulido_etapa4', 'Pulido — Camioneta (240 min)')
                ->where('cola.1.minutos_estimados', 345)
            );

        // Planificar ambas para hoy: 90 + 345 = 435 / 480 min (disponible 45 min)
        $this->actingAs($userExterno)
            ->post(route('alistamiento-externo.planificar', $autoMaquina->id_vehiculo), [
                'fecha_planificada' => $hoy,
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($userExterno)
            ->post(route('alistamiento-externo.planificar', $camioneta->id_vehiculo), [
                'fecha_planificada' => $hoy,
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($userExterno)
            ->get(route('alistamiento-externo.index', ['fecha' => $hoy]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('capacidadDiaria.minutos_planificados_hoy', 435)
                ->where('capacidadDiaria.minutos_disponibles_hoy', 45)
            );
    }
}

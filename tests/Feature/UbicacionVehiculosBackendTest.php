<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Proveedor;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_combustible;
use App\Models\Transmision;
use App\Models\UbicacionMovimiento;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UbicacionVehiculosBackendTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculo(string $placa, Patio $patio, string $nombreEstado = 'Disponible'): Vehiculo
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'Toyota']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'Sedán']);
        $pais = Pais::firstOrCreate(['nombre' => 'Japón']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'Blanco']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Manual']);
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
            'modelo' => 'Corolla',
            'anio' => 2022,
            'motor' => 'MOT'.$placa,
            'chasis' => 'CHA'.$placa,
            'cilindraje' => 1800,
            'kilometraje' => 25000,
            'costo_adquisicion' => 16000,
            'precio_venta' => 19500,
        ]);
    }

    public function test_catalogos_patios_bodegas_y_usuarios_jefe_patio(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        // Crear bodega en Catálogos -> Patios y Bodegas
        $this->actingAs($admin)
            ->post(route('admin.catalogos.store', 'patio'), [
                'nombre' => 'Bodega Norte',
                'tipo' => 'bodega',
            ])
            ->assertSessionHasNoErrors();

        $bodega = Patio::query()->where('nombre', 'Bodega Norte')->firstOrFail();
        $this->assertSame('bodega', $bodega->tipo);
        $this->assertTrue((bool) $bodega->activo);

        // Desactivar registro vía toggleActivo
        $this->actingAs($admin)
            ->patch(route('admin.catalogos.toggle-activo', ['patio', $bodega->id_patio]))
            ->assertSessionHasNoErrors();
        $this->assertFalse((bool) $bodega->fresh()->activo);

        // Asignar rol Vendedor + es_jefe_patio + patios en user_patios
        $patioA = Patio::firstOrCreate(['nombre' => 'Patio A'], ['tipo' => 'patio', 'activo' => true]);
        $vendedor = User::factory()->create();

        // Sin patios_ids debe fallar validación
        $this->actingAs($admin)
            ->patch(route('usuarios.rol.update', $vendedor->id), [
                'role' => 'Vendedor',
                'es_jefe_patio' => true,
                'patios_ids' => [],
            ])
            ->assertSessionHasErrors(['patios_ids']);

        // Con patio asignado debe persistir en users y user_patios
        $this->actingAs($admin)
            ->patch(route('usuarios.rol.update', $vendedor->id), [
                'role' => 'Vendedor',
                'es_jefe_patio' => true,
                'patios_ids' => [$patioA->id_patio],
            ])
            ->assertSessionHasNoErrors();

        $vendedor->refresh();
        $this->assertTrue($vendedor->es_jefe_patio);
        $this->assertTrue($vendedor->esJefeDePatio($patioA->id_patio));
    }

    public function test_flujo_completo_disponible_jefe_patio_origen_y_entrega_en_bodega(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $patioA = Patio::firstOrCreate(['nombre' => 'Patio A'], ['tipo' => 'patio', 'activo' => true]);
        $patioB = Patio::firstOrCreate(['nombre' => 'Patio B'], ['tipo' => 'patio', 'activo' => true]);
        $bodega1 = Patio::firstOrCreate(['nombre' => 'Bodega 1'], ['tipo' => 'bodega', 'activo' => true]);

        $jefePatioA = User::factory()->create(['es_jefe_patio' => true]);
        $jefePatioA->assignRole('Vendedor');
        $jefePatioA->patiosACargo()->sync([$patioA->id_patio]);

        $jefePatioB = User::factory()->create(['es_jefe_patio' => true]);
        $jefePatioB->assignRole('Vendedor');
        $jefePatioB->patiosACargo()->sync([$patioB->id_patio]);

        $conductor = User::factory()->create();
        $conductor->assignRole('Conductor');

        $vehiculo = $this->crearVehiculo('PBA8801', $patioA, 'Disponible');

        // Solicitar traslado Patio A -> Bodega 1 asignando Conductor
        $resStore = $this->actingAs($jefePatioA)
            ->postJson(route('ubicaciones.movimientos.store'), [
                'vehiculo_id' => $vehiculo->id_vehiculo,
                'ubicacion_destino_tipo' => 'bodega',
                'ubicacion_destino_id' => $bodega1->id_patio,
                'responsable_traslado_id' => $conductor->id,
                'motivo' => 'Reubicación a bodega de resguardo',
            ]);

        $resStore->assertCreated();
        $mov = UbicacionMovimiento::query()->where('vehiculo_id', 'PBA8801')->firstOrFail();

        $this->assertSame('patio', $mov->ubicacion_origen_tipo);
        $this->assertSame('Patio A', $mov->ubicacion_origen_nombre);
        $this->assertSame('bodega', $mov->ubicacion_destino_tipo);
        $this->assertSame('Bodega 1', $mov->ubicacion_destino_nombre);
        $this->assertSame('jefe_patio', $mov->rol_autorizador_requerido);
        $this->assertSame('pendiente_aprobacion', $mov->estado);

        // Jefe de Patio B (no es jefe del patio origen) NO puede autorizar -> 403
        $this->actingAs($jefePatioB)
            ->postJson(route('ubicaciones.movimientos.autorizar', $mov->id))
            ->assertForbidden();

        // Jefe de Patio A SÍ autoriza -> autorizado_en_traslado
        $this->actingAs($jefePatioA)
            ->postJson(route('ubicaciones.movimientos.autorizar', $mov->id))
            ->assertOk();
        $this->assertSame('autorizado_en_traslado', $mov->fresh()->estado);

        // Conductor asignado confirma entrega en destino -> completado + actualiza vehiculo + Kardex
        $this->actingAs($conductor)
            ->postJson(route('ubicaciones.movimientos.completar', $mov->id), [
                'observaciones' => 'Entregado sin novedades en Bodega 1',
            ])
            ->assertOk();

        $mov->refresh();
        $vehiculo->refresh();

        $this->assertSame('completado', $mov->estado);
        $this->assertNotNull($mov->fecha_entrega);
        $this->assertSame('bodega', $vehiculo->ubicacion_actual_tipo);
        $this->assertSame('Bodega 1', $vehiculo->ubicacion_actual_nombre);
        $this->assertSame($bodega1->id_patio, (int) $vehiculo->id_patio);
        $this->assertTrue(
            Movimientos_vehiculo::query()
                ->where('id_vehiculo', 'PBA8801')
                ->where('descripcion', 'like', '%Patio A → Bodega 1%')
                ->exists(),
        );
    }

    public function test_alistamiento_servicio_proveedor_genera_ubicacion_dinamica_y_requiere_jefe_alistamiento(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $patioAlistamiento = Patio::firstOrCreate(['nombre' => 'Alistamiento'], ['tipo' => 'alistamiento', 'activo' => true]);
        $vehiculo = $this->crearVehiculo('PBA8802', $patioAlistamiento, 'En Alistamiento');

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $jefeAlistamiento = User::factory()->create();
        $jefeAlistamiento->assignRole('Jefe de Alistamiento');

        $conductor = User::factory()->create();
        $conductor->assignRole('Conductor');

        // Enviar a servicio de Pintura con proveedor desde Alistamiento Etapa 2
        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa2.configurar', $vehiculo->id_vehiculo), [
                'tipo_servicio' => 'pintura',
                'estado' => 'pendiente',
                'proveedor_nombre' => 'Taller ColorPro',
                'descripcion_trabajo' => 'Pintura parachoques delantero',
                'responsable_traslado_id' => $conductor->id,
            ])
            ->assertSessionHasNoErrors();

        $mov = UbicacionMovimiento::query()->where('vehiculo_id', 'PBA8802')->firstOrFail();
        $this->assertSame('proveedor_servicio', $mov->ubicacion_destino_tipo);
        $this->assertSame('Taller ColorPro - Pintura', $mov->ubicacion_destino_nombre);
        $this->assertSame('jefe_alistamiento', $mov->rol_autorizador_requerido);
        $this->assertSame('pendiente_aprobacion', $mov->estado);

        // Jefe de Alistamiento autoriza y Conductor completa entrega
        $this->actingAs($jefeAlistamiento)
            ->postJson(route('ubicaciones.movimientos.autorizar', $mov->id))
            ->assertOk();

        $this->actingAs($conductor)
            ->postJson(route('ubicaciones.movimientos.completar', $mov->id))
            ->assertOk();

        $vehiculo->refresh();
        $this->assertSame('proveedor_servicio', $vehiculo->ubicacion_actual_tipo);
        $this->assertSame('Taller ColorPro - Pintura', $vehiculo->ubicacion_actual_nombre);
    }

    public function test_conductor_confirma_ubicacion_final_y_actualiza_vehiculo_movimiento_y_kardex(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $patioAlistamiento = Patio::firstOrCreate(['nombre' => 'Alistamiento'], ['tipo' => 'alistamiento', 'activo' => true]);
        $bodega2 = Patio::firstOrCreate(['nombre' => 'Bodega 2'], ['tipo' => 'bodega', 'activo' => true]);
        $vehiculo = $this->crearVehiculo('PBA8803', $patioAlistamiento, 'En Alistamiento');

        $conductor = User::factory()->create();
        $conductor->assignRole('Conductor');

        $orden = AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'placa_referencia' => $vehiculo->id_vehiculo,
            'conductor_user_id' => $conductor->id,
            'estado' => 'en_traslado',
            'lugar_retiro' => 'Proveedor Matriz',
        ]);

        $mov = UbicacionMovimiento::query()->create([
            'vehiculo_id' => $vehiculo->id_vehiculo,
            'ubicacion_origen_tipo' => 'patio',
            'ubicacion_origen_id' => $patioAlistamiento->id_patio,
            'ubicacion_origen_nombre' => 'Alistamiento',
            'ubicacion_destino_tipo' => 'patio',
            'ubicacion_destino_id' => $patioAlistamiento->id_patio,
            'ubicacion_destino_nombre' => 'Alistamiento',
            'solicitado_por' => $conductor->id,
            'rol_autorizador_requerido' => 'jefe_alistamiento',
            'responsable_traslado_id' => $conductor->id,
            'estado' => 'autorizado_en_traslado',
            'fecha_solicitud' => now(),
        ]);

        // Si envía ubicacion_confirmada_tipo vacío al entregar -> falla validación
        $this->actingAs($conductor)
            ->post(route('conductor.recibir-y-entregar', $orden->id_alistamiento), [
                'entregar_a_alistamiento' => true,
                'ubicacion_confirmada_tipo' => '',
            ])
            ->assertSessionHasErrors(['ubicacion_confirmada_tipo']);

        // Confirmar entrega dejando el vehículo finalmente en Bodega 2
        $this->actingAs($conductor)
            ->post(route('conductor.recibir-y-entregar', $orden->id_alistamiento), [
                'entregar_a_alistamiento' => true,
                'ubicacion_confirmada_tipo' => 'bodega',
                'ubicacion_confirmada_id' => $bodega2->id_patio,
                'ubicacion_confirmada_nombre' => 'Bodega 2',
            ])
            ->assertSessionHasNoErrors();

        $vehiculo->refresh();
        $mov->refresh();

        $this->assertSame('bodega', $vehiculo->ubicacion_actual_tipo);
        $this->assertSame('Bodega 2', $vehiculo->ubicacion_actual_nombre);
        $this->assertSame($bodega2->id_patio, (int) $vehiculo->id_patio);
        $this->assertSame('completado', $mov->estado);
        $this->assertSame('Bodega 2', $mov->ubicacion_destino_nombre);
        $this->assertTrue(
            Movimientos_vehiculo::query()
                ->where('id_vehiculo', 'PBA8803')
                ->where('descripcion', 'like', '%Bodega 2%')
                ->exists(),
        );
    }

    public function test_etapa3_servicios_exclusividad_simultanea_y_movimiento_fisico_ida_y_retorno(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $patioAlistamiento = Patio::firstOrCreate(['nombre' => 'Alistamiento'], ['tipo' => 'alistamiento', 'activo' => true]);
        $vehiculo = $this->crearVehiculo('PBA8804', $patioAlistamiento, 'En Alistamiento');

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $conductor = User::factory()->create();
        $conductor->assignRole('Conductor');

        $provPulido = Proveedor::query()->create(['nombre' => 'Taller PulidoPro']);
        $provLimpieza = Proveedor::query()->create(['nombre' => 'CleanCar VIP']);

        // 1) Enviar 2 solicitudes distintas en Etapa 3 para el mismo vehículo -> ambas quedan en 'solicitado'
        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa3.solicitar-servicio', $vehiculo->id_vehiculo), [
                'tipo_servicio' => 'pulido',
                'proveedor_id' => $provPulido->id_proveedor,
                'descripcion_trabajo' => 'Pulido completo',
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa3.solicitar-servicio', $vehiculo->id_vehiculo), [
                'tipo_servicio' => 'limpieza_interiores',
                'proveedor_id' => $provLimpieza->id_proveedor,
                'descripcion_trabajo' => 'Limpieza de tapicería',
            ])
            ->assertSessionHasNoErrors();

        $solicitudes = SolicitudCompraAlistamiento::query()
            ->where('id_vehiculo', 'PBA8804')
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $solicitudes);
        $this->assertSame('solicitado', $solicitudes[0]->estado_servicio);
        $this->assertSame('solicitado', $solicitudes[1]->estado_servicio);

        // 2) Marcar la primera como 'en_proceso' -> genera movimiento físico hacia "Taller PulidoPro - Pulido"
        $this->actingAs($alistador)
            ->post(route('alistamiento.servicios.iniciar-proceso', $solicitudes[0]->id), [
                'responsable_traslado_id' => $conductor->id,
            ])
            ->assertSessionHasNoErrors();

        $solicitudes[0]->refresh();
        $this->assertSame('en_proceso', $solicitudes[0]->estado_servicio);
        $this->assertNotNull($solicitudes[0]->ubicacion_movimiento_id);
        $this->assertNotNull($solicitudes[0]->fecha_inicio_proceso);

        $movIda = UbicacionMovimiento::query()->findOrFail($solicitudes[0]->ubicacion_movimiento_id);
        $this->assertSame('proveedor_servicio', $movIda->ubicacion_destino_tipo);
        $this->assertSame('Taller PulidoPro - Pulido', $movIda->ubicacion_destino_nombre);
        $this->assertSame('jefe_alistamiento', $movIda->rol_autorizador_requerido);

        // 3) Intentar iniciar la segunda mientras la primera está 'en_proceso' -> bloqueado por exclusividad
        $this->actingAs($alistador)
            ->post(route('alistamiento.servicios.iniciar-proceso', $solicitudes[1]->id), [
                'responsable_traslado_id' => $conductor->id,
            ])
            ->assertSessionHasErrors(['servicio']);

        // 4) Finalizar la primera con movimiento de retorno a Alistamiento
        $this->actingAs($alistador)
            ->post(route('alistamiento.servicios.finalizar-proceso', $solicitudes[0]->id), [
                'generar_movimiento_retorno' => true,
                'destino_retorno_id' => $patioAlistamiento->id_patio,
                'responsable_traslado_id' => $conductor->id,
            ])
            ->assertSessionHasNoErrors();

        $solicitudes[0]->refresh();
        $this->assertSame('completado', $solicitudes[0]->estado_servicio);
        $this->assertNotNull($solicitudes[0]->fecha_finalizacion);
        $this->assertNotNull($solicitudes[0]->ubicacion_movimiento_retorno_id);

        // 5) Ahora la segunda solicitud SÍ puede pasar a 'en_proceso'
        $this->actingAs($alistador)
            ->post(route('alistamiento.servicios.iniciar-proceso', $solicitudes[1]->id), [
                'responsable_traslado_id' => $conductor->id,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('en_proceso', $solicitudes[1]->fresh()->estado_servicio);
    }
}

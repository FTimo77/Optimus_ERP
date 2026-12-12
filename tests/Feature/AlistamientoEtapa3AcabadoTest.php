<?php

namespace Tests\Feature;

use App\Models\AlistamientoPreparacionServicio;
use App\Models\AlistamientoVehiculo;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\CostoVehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\ProveedorLimpiezaInteriores;
use App\Models\ProveedorPulido;
use App\Models\RegistroPago;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_combustible;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AlistamientoEtapa3AcabadoTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoEnAlistamiento(string $placa): array
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'Toyota']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'Automóvil']);
        $pais = Pais::firstOrCreate(['nombre' => 'Japón']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'Blanco']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Automática']);
        $patio = Patio::firstOrCreate(['nombre' => 'Alistamiento']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'En Alistamiento']);

        $vehiculo = Vehiculo::query()->create([
            'id_vehiculo' => $placa,
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'Corolla',
            'anio' => 2024,
            'motor' => "MOT{$placa}",
            'chasis' => "CHA{$placa}",
            'cilindraje' => 1800,
            'kilometraje' => 15000,
            'costo_adquisicion' => 18000,
            'gastos_acumulados' => 0,
            'precio_venta' => 22500,
        ]);

        $orden = AlistamientoVehiculo::query()->create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'placa_referencia' => $vehiculo->id_vehiculo,
            'estado' => 'en_proceso',
            'fecha_inicio' => now(),
        ]);

        return [$vehiculo, $orden];
    }

    public function test_catalogos_gestiona_proveedores_pulido_y_limpieza_interiores(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administracion');

        $this->actingAs($admin)
            ->post(route('admin.catalogos.store', 'proveedores_pulido'), [
                'nombre' => 'Brillo Pro Detail',
                'ruc_ci' => '1791234567001',
                'telefono' => '0991112233',
                'direccion' => 'Av. 6 de Diciembre',
                'tarifa_referencial' => 65.50,
                'activo' => true,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('proveedores_pulido', [
            'nombre' => 'Brillo Pro Detail',
            'tarifa_referencial' => 65.50,
            'activo' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.catalogos.store', 'proveedores_limpieza_interiores'), [
                'nombre' => 'Clean Interior Express',
                'ruc_ci' => '1799998887001',
                'telefono' => '0987654321',
                'direccion' => 'Av. Amazonas',
                'tarifa_referencial' => 45.00,
                'activo' => true,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('proveedores_limpieza_interiores', [
            'nombre' => 'Clean Interior Express',
            'tarifa_referencial' => 45.00,
            'activo' => true,
        ]);
    }

    public function test_etapa3_salda_pulido_y_limpieza_en_disco_privado_y_suma_a_costos(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('local');

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        [$vehiculo] = $this->crearVehiculoEnAlistamiento('PCE3001');

        $provPulido = ProveedorPulido::query()->create([
            'nombre' => 'Detailing Premium',
            'tarifa_referencial' => 80.00,
            'activo' => true,
        ]);

        $provLimpieza = ProveedorLimpiezaInteriores::query()->create([
            'nombre' => 'Interior Spa',
            'tarifa_referencial' => 50.00,
            'activo' => true,
        ]);

        // Verificar que index expone etapa3_servicios y catálogos
        $this->actingAs($alistador)
            ->get(route('alistamiento.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Alistamiento/Index')
                ->has('proveedoresPulido', 1)
                ->has('proveedoresLimpiezaInteriores', 1)
                ->where('vehiculos.0.etapa3_servicios.pulido.estado', 'no_aplica')
                ->where('vehiculos.0.etapa3_servicios.limpieza_interiores.estado', 'no_aplica')
            );

        // Activar Pulido
        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa3.configurar', $vehiculo->id_vehiculo), [
                'tipo_servicio' => 'pulido',
                'estado' => 'pendiente',
                'proveedor_pulido_id' => $provPulido->id,
                'descripcion_trabajo' => 'Pulido general y faros',
            ])
            ->assertRedirect();

        // Saldar Pulido con Factura + Comprobante privados
        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa3.saldar', $vehiculo->id_vehiculo), [
                'tipo_servicio' => 'pulido',
                'proveedor_pulido_id' => $provPulido->id,
                'descripcion_trabajo' => 'Pulido general y corrección de barniz',
                'monto_final' => 85.00,
                'numero_factura' => '001-002-000555',
                'archivo_factura' => UploadedFile::fake()->create('factura_pulido.pdf', 120, 'application/pdf'),
                'archivo_comprobante' => UploadedFile::fake()->image('comprobante_pulido.jpg'),
                'fecha_comprobante' => '2026-12-11',
                'nombre_pagador' => 'Optimus Motors',
                'numero_comprobante' => 'TRF-778899',
            ])
            ->assertRedirect();

        // Saldar Limpieza de Interiores
        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa3.saldar', $vehiculo->id_vehiculo), [
                'tipo_servicio' => 'limpieza_interiores',
                'proveedor_limpieza_interiores_id' => $provLimpieza->id,
                'descripcion_trabajo' => 'Lavado de techo y desinfección de ductos',
                'monto_final' => 55.00,
                'numero_factura' => '001-002-000556',
                'archivo_factura' => UploadedFile::fake()->create('factura_limpieza.pdf', 120, 'application/pdf'),
                'archivo_comprobante' => UploadedFile::fake()->image('comprobante_limpieza.jpg'),
                'fecha_comprobante' => '2026-12-11',
            ])
            ->assertRedirect();

        $srvPulido = AlistamientoPreparacionServicio::query()
            ->where('id_vehiculo', 'PCE3001')
            ->where('tipo_servicio', 'pulido')
            ->firstOrFail();

        $this->assertSame('saldado', $srvPulido->estado);
        $this->assertSame('Detailing Premium', $srvPulido->proveedor_nombre);
        $this->assertStringStartsWith('alistamiento/etapa3/PCE3001/', (string) $srvPulido->ruta_factura);
        Storage::disk('local')->assertExists($srvPulido->ruta_factura);
        Storage::disk('local')->assertExists($srvPulido->ruta_comprobante);

        // Descarga privada protegida con nosniff
        $this->actingAs($alistador)
            ->get(route('alistamiento.etapa3.archivo.ver', [$srvPulido->id, 'factura']))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Suma a gastos_acumulados (85 + 55 = 140) y costos_vehiculos + registro_pagos + Kardex
        $this->assertEquals(140.00, (float) $vehiculo->fresh()->gastos_acumulados);
        $this->assertSame(
            2,
            CostoVehiculo::query()
                ->where('id_vehiculo', 'PCE3001')
                ->where('origen_modulo', 'Alistamiento - Etapa 3')
                ->count(),
        );
        $this->assertSame(
            2,
            RegistroPago::query()
                ->where('id_vehiculo', 'PCE3001')
                ->where('modulo_origen', 'alistamiento_etapa3')
                ->count(),
        );
        $this->assertGreaterThanOrEqual(
            2,
            Movimientos_vehiculo::query()->where('id_vehiculo', 'PCE3001')->count(),
        );
    }

    public function test_combustible_bajo_crea_solicitud_y_notificacion_en_compras_sin_duplicar(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        $usuarioCompras = User::factory()->create();
        $usuarioCompras->assignRole('Compras');

        [$vehiculo, $orden] = $this->crearVehiculoEnAlistamiento('PCE3002');

        // 1. Nivel >= 1/2 no dispara alerta
        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa3.combustible', $vehiculo->id_vehiculo), [
                'nivel_combustible' => '3/4',
            ])
            ->assertRedirect();

        $orden->refresh();
        $this->assertSame('3/4', $orden->nivel_combustible);
        $this->assertFalse($orden->alerta_combustible_enviada);
        $this->assertSame(0, SolicitudCompraAlistamiento::query()->where('id_vehiculo', 'PCE3002')->count());
        $this->assertSame(0, $usuarioCompras->fresh()->unreadNotifications()->count());

        // 2. Nivel < 1/2 ('1/4') dispara solicitud en Compras + notificación alta + Kardex
        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa3.combustible', $vehiculo->id_vehiculo), [
                'nivel_combustible' => '1/4',
            ])
            ->assertRedirect();

        $orden->refresh();
        $this->assertSame('1/4', $orden->nivel_combustible);
        $this->assertTrue($orden->alerta_combustible_enviada);

        $solicitud = SolicitudCompraAlistamiento::query()
            ->where('id_vehiculo', 'PCE3002')
            ->firstOrFail();

        $this->assertSame('Alistamiento - Etapa 3', $solicitud->origen);
        $this->assertSame('Combustible', $solicitud->categoria_item);
        $this->assertSame('pendiente', $solicitud->estado);
        $this->assertStringContainsString('1/4 de tanque', (string) $solicitud->observaciones);

        $this->assertSame(1, $usuarioCompras->fresh()->unreadNotifications()->count());
        $notifData = $usuarioCompras->fresh()->unreadNotifications()->first()->data;
        $this->assertSame('alta', $notifData['prioridad']);
        $this->assertSame('PCE3002', $notifData['referencia_placa']);

        // 3. Re-guardar en 'reserva' NO duplica la solicitud ni la notificación
        $this->actingAs($alistador)
            ->post(route('alistamiento.etapa3.combustible', $vehiculo->id_vehiculo), [
                'nivel_combustible' => 'reserva',
            ])
            ->assertRedirect();

        $this->assertSame('reserva', $orden->fresh()->nivel_combustible);
        $this->assertSame(1, SolicitudCompraAlistamiento::query()->where('id_vehiculo', 'PCE3002')->count());
        $this->assertSame(1, $usuarioCompras->fresh()->unreadNotifications()->count());
    }

    public function test_dashboard_expone_progreso_etapas_y_kpis_visuales(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $alistador = User::factory()->create();
        $alistador->assignRole('Alistamiento');

        [$vehiculo, $orden] = $this->crearVehiculoEnAlistamiento('PCE3003');
        $orden->update([
            'etapa1_guardada_en' => now(),
            'inspeccion_etapa1' => [
                'cambio_aceite' => false,
                'refrigerante' => false,
                'estado_placa' => 'buen_estado',
            ],
            'nivel_combustible' => '3/4',
        ]);

        AlistamientoPreparacionServicio::query()->create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'orden_alistamiento_id' => $orden->id_alistamiento,
            'tipo_servicio' => 'lavanderia',
            'estado' => 'saldado',
            'monto_final' => 30,
        ]);

        $this->actingAs($alistador)
            ->get(route('alistamiento.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Alistamiento/Index')
                ->where('resumen.listos_para_patio', 1)
                ->where('vehiculos.0.progreso_etapas.porcentaje_global', 90)
                ->where('vehiculos.0.progreso_etapas.listo_para_etapa4', true)
                ->has('vehiculos.0.progreso_etapas.etapas', 4)
                ->where('vehiculos.0.progreso_etapas.etapas.0.estado', 'completado')
                ->where('vehiculos.0.progreso_etapas.etapas.1.estado', 'completado')
                ->where('vehiculos.0.progreso_etapas.etapas.2.estado', 'completado')
                ->where('vehiculos.0.progreso_etapas.etapas.3.estado', 'pendiente')
            );
    }
}

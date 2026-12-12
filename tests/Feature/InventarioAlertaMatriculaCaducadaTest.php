<?php

namespace Tests\Feature;

use App\Models\Movimientos_vehiculo;
use App\Models\User;
use App\Models\Vehiculo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InventarioAlertaMatriculaCaducadaTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_alerta_matricula_caducada_respeta_fecha_de_ingreso_comando_mensual_y_pago(): void
    {
        $rolAdmin = Role::firstOrCreate(['name' => 'Administrador']);
        $admin = User::factory()->create(['name' => 'Admin']);
        $admin->assignRole($rolAdmin);

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Toyota', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Automóvil', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Japón', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Blanco', 'created_at' => now(), 'updated_at' => now()]);
        $idCombustible = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTransmision = DB::table('transmisiones')->insertGetId(['nombre' => 'Automática', 'created_at' => now(), 'updated_at' => now()]);
        $idDisponible = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Disponible', 'created_at' => now(), 'updated_at' => now()]);
        $idVendido = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Vendido', 'created_at' => now(), 'updated_at' => now()]);

        $crearVehiculo = static function (string $placa, int $idEstado, string $motor, string $chasis, Carbon $fechaIngreso) use (
            $idMarca,
            $idClase,
            $idPais,
            $idColor,
            $idCombustible,
            $idTransmision,
        ): Vehiculo {
            $vehiculo = Vehiculo::create([
                'id_vehiculo' => $placa,
                'id_marca' => $idMarca,
                'id_clase' => $idClase,
                'id_pais' => $idPais,
                'id_color' => $idColor,
                'id_tipo_combustible' => $idCombustible,
                'id_transmision' => $idTransmision,
                'id_estado' => $idEstado,
                'modelo' => 'Corolla',
                'anio' => 2022,
                'motor' => $motor,
                'chasis' => $chasis,
                'cilindraje' => '1800',
                'costo_adquisicion' => 15000,
            ]);
            $vehiculo->forceFill(['created_at' => $fechaIngreso])->saveQuietly();

            return $vehiculo;
        };

        // Caso A: Ingresado en Febrero 2026 con dígito 3 (Abril) -> en Mayo 2026 SÍ debe alertar
        $autoFebrero = $crearVehiculo('PBA1003', $idDisponible, 'MTR1003', 'CHS1003', Carbon::create(2026, 2, 10));
        // Caso B: Ingresado en 2025 con dígito 3 (Abril) -> en Mayo 2026 SÍ debe alertar
        $crearVehiculo('PBA1103', $idDisponible, 'MTR1103', 'CHS1103', Carbon::create(2025, 11, 15));
        // Caso C: Ingresado en Febrero 2026 con dígito 4 (Mayo) -> en Mayo 2026 aún NO vence
        $crearVehiculo('PBA1004', $idDisponible, 'MTR1004', 'CHS1004', Carbon::create(2026, 2, 10));
        // Caso D: Vendido -> nunca alerta
        $crearVehiculo('PBA2003', $idVendido, 'MTR2003', 'CHS2003', Carbon::create(2025, 1, 10));

        // 1. Verificar en Mayo 1, 2026
        Carbon::setTestNow(Carbon::create(2026, 5, 1, 8, 0, 0));

        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $vehiculos = collect($page->toArray()['props']['vehiculos']);

                $vFeb = $vehiculos->firstWhere('id_vehiculo', 'PBA1003');
                $v2025 = $vehiculos->firstWhere('id_vehiculo', 'PBA1103');
                $v4 = $vehiculos->firstWhere('id_vehiculo', 'PBA1004');
                $vVendido = $vehiculos->firstWhere('id_vehiculo', 'PBA2003');

                $this->assertTrue($vFeb['matricula_caducada']);
                $this->assertSame('alto', $vFeb['nivel_alerta']);
                $this->assertSame('🚨 Matrícula caducada — Hay que pagar (Dígito 3 venció en Abril)', $vFeb['matricula_alerta_info']['mensaje']);

                $this->assertTrue($v2025['matricula_caducada']);
                $this->assertFalse($v4['matricula_caducada']);
                $this->assertFalse($vVendido['matricula_caducada']);
            });

        // 2. Comando mensual: registra Kardex sin duplicar en segunda corrida
        $this->artisan('inventario:verificar-matriculas-caducadas')->assertSuccessful();
        $autoFebrero->refresh();
        $this->assertSame(2026, $autoFebrero->matricula_caducada_notificada_anio);
        $this->assertSame(1, Movimientos_vehiculo::query()->where('id_vehiculo', 'PBA1003')->count());

        $this->artisan('inventario:verificar-matriculas-caducadas')->assertSuccessful();
        $this->assertSame(1, Movimientos_vehiculo::query()->where('id_vehiculo', 'PBA1003')->count());

        // 3. Marcar matrícula pagada limpia alerta y suma costo
        $this->actingAs($admin)
            ->post(route('vehiculos.matricula.pagada', 'PBA1003'), ['costo_matricula' => 250])
            ->assertRedirect()
            ->assertSessionHas('success');

        $autoFebrero->refresh();
        $this->assertSame(2026, $autoFebrero->ultimo_anio_matricula_pagada);
        $this->assertSame(15000.0, (float) $autoFebrero->costo_adquisicion);
        $this->assertSame(250.0, (float) $autoFebrero->gastos_acumulados);

        // 4. Caso clave: Auto ingresado en Noviembre 2026 con dígito 6 (Julio) -> en Diciembre 2026 NO alerta
        $crearVehiculo('PBA9006', $idDisponible, 'MTR9006', 'CHS9006', Carbon::create(2026, 11, 20));
        Carbon::setTestNow(Carbon::create(2026, 12, 5, 8, 0, 0));

        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $vehiculos = collect($page->toArray()['props']['vehiculos']);
                $vNov6 = $vehiculos->firstWhere('id_vehiculo', 'PBA9006');
                $this->assertFalse($vNov6['matricula_caducada']);
            });

        // 5. Ese mismo auto (PBA9006) en Agosto 2027 (año siguiente, mes 8 > Julio) -> SÍ alerta
        Carbon::setTestNow(Carbon::create(2027, 8, 1, 8, 0, 0));

        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $vehiculos = collect($page->toArray()['props']['vehiculos']);
                $vNov6 = $vehiculos->firstWhere('id_vehiculo', 'PBA9006');
                $this->assertTrue($vNov6['matricula_caducada']);
                $this->assertSame('alto', $vNov6['nivel_alerta']);
                $this->assertSame('🚨 Matrícula caducada — Hay que pagar (Dígito 6 venció en Julio)', $vNov6['matricula_alerta_info']['mensaje']);
            });
    }
}

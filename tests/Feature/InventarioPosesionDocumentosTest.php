<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\CustodiaDocumentoVehiculo;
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

class InventarioPosesionDocumentosTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculo(string $placa): Vehiculo
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'Kia']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'Automóvil']);
        $pais = Pais::firstOrCreate(['nombre' => 'Corea']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'Rojo']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Manual']);
        $patio = Patio::firstOrCreate(['nombre' => 'Patio Central']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'Disponible']);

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
            'modelo' => 'Rio',
            'anio' => 2023,
            'motor' => "MOT{$placa}",
            'chasis' => "CHA{$placa}",
            'cilindraje' => 1400,
            'kilometraje' => 15000,
            'costo_adquisicion' => 12000,
            'precio_venta' => 15000,
        ]);
    }

    public function test_administracion_y_admin_ven_posesion_documentos_y_vendedor_no_la_recibe(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create(['name' => 'Admin General']);
        $admin->assignRole('Administrador');

        $administracion = User::factory()->create(['name' => 'Elena Admin']);
        $administracion->assignRole('Administracion');

        $conductor = User::factory()->create(['name' => 'Carlos Conductor']);
        $conductor->assignRole('Conductor');

        $jefePatio = User::factory()->create(['name' => 'Juan Pérez']);
        $jefePatio->assignRole('Jefe de Patio');

        $vendedor = User::factory()->create(['name' => 'Luis Vendedor']);
        $vendedor->assignRole('Vendedor');

        $vPosesion = $this->crearVehiculo('PBA7001');
        $vTransito = $this->crearVehiculo('PBA7002');
        $vSinRegistro = $this->crearVehiculo('PBA7003');

        // 1. En posesión confirmada: Matrícula y RTV recibidos por Juan Pérez (Jefe de Patio)
        CustodiaDocumentoVehiculo::query()->create([
            'id_vehiculo' => $vPosesion->id_vehiculo,
            'item' => 'matricula',
            'estado' => 'recibido',
            'usuario_entrega_id' => $administracion->id,
            'usuario_recepcion_id' => $jefePatio->id,
            'solicitado_en' => now()->subHour(),
            'recibido_en' => now(),
        ]);
        CustodiaDocumentoVehiculo::query()->create([
            'id_vehiculo' => $vPosesion->id_vehiculo,
            'item' => 'rtv',
            'estado' => 'recibido',
            'usuario_entrega_id' => $administracion->id,
            'usuario_recepcion_id' => $jefePatio->id,
            'solicitado_en' => now()->subHour(),
            'recibido_en' => now(),
        ]);

        // 2. En tránsito: Conductor entregó Matrícula pendiente de recepción por Administración
        CustodiaDocumentoVehiculo::query()->create([
            'id_vehiculo' => $vTransito->id_vehiculo,
            'item' => 'matricula',
            'estado' => 'pendiente_recepcion',
            'usuario_entrega_id' => $conductor->id,
            'usuario_recepcion_id' => $administracion->id,
            'solicitado_en' => now(),
        ]);

        // Verificar para Administración y Administrador
        foreach ([$administracion, $admin] as $actor) {
            $this->actingAs($actor)
                ->get(route('vehiculos.index'))
                ->assertOk()
                ->assertInertia(function (Assert $page): void {
                    $vehiculos = collect($page->toArray()['props']['vehiculos'])->keyBy('id_vehiculo');

                    $pos1 = $vehiculos['PBA7001']['posesion_documentos'] ?? null;
                    $this->assertNotNull($pos1);
                    $this->assertSame('en_posesion', $pos1['estado_posesion']);
                    $this->assertSame('Juan Pérez', $pos1['poseedor_nombre']);
                    $this->assertSame('Jefe de Patio', $pos1['poseedor_rol']);
                    $this->assertSame(['Matrícula', 'RTV'], $pos1['documentos_en_posesion']);

                    $pos2 = $vehiculos['PBA7002']['posesion_documentos'] ?? null;
                    $this->assertNotNull($pos2);
                    $this->assertSame('en_transito', $pos2['estado_posesion']);
                    $this->assertSame('Carlos Conductor', $pos2['poseedor_nombre']);
                    $this->assertSame('Conductor', $pos2['poseedor_rol']);
                    $this->assertSame('Elena Admin', $pos2['destinatario_nombre']);
                    $this->assertSame(['Matrícula'], $pos2['documentos_en_posesion']);

                    $pos3 = $vehiculos['PBA7003']['posesion_documentos'] ?? null;
                    $this->assertNotNull($pos3);
                    $this->assertSame('sin_registro', $pos3['estado_posesion']);
                    $this->assertNull($pos3['poseedor_nombre']);
                    $this->assertSame([], $pos3['documentos_en_posesion']);
                });
        }

        // Verificar privacidad estricta para Vendedor: NO recibe posesion_documentos
        $this->actingAs($vendedor)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $vehiculos = collect($page->toArray()['props']['vehiculos']);
                $this->assertNotEmpty($vehiculos);
                foreach ($vehiculos as $v) {
                    $this->assertArrayNotHasKey('posesion_documentos', $v);
                }
            });
    }
}

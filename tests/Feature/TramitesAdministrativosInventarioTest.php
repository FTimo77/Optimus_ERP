<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\CostoVehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Servicio;
use App\Models\Tipo_combustible;
use App\Models\TipoContrato;
use App\Models\TipoVehiculo;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TramitesAdministrativosInventarioTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoDemo(string $placa): Vehiculo
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'KIA']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']);
        $pais = Pais::firstOrCreate(['nombre' => 'COREA']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'BLANCO']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'GASOLINA']);
        $trans = Transmision::firstOrCreate(['nombre' => 'AUTOMATICA']);
        $tipoVeh = TipoVehiculo::firstOrCreate(['nombre' => 'JEEP']);
        $serv = Servicio::firstOrCreate(['nombre' => 'PARTICULAR']);
        $patio = Patio::firstOrCreate(['nombre' => 'Patio Matriz']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'Disponible']);
        $contrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        return Vehiculo::query()->create([
            'id_vehiculo' => $placa,
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_tipo_vehiculo' => $tipoVeh->id_tipo_vehiculo,
            'id_servicio' => $serv->id_servicio,
            'id_tipo_contrato' => $contrato->id_tipo_contrato,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'SPORTAGE',
            'anio' => 2023,
            'chasis' => "CHS{$placa}",
            'motor' => "MTR{$placa}",
            'cilindraje' => '2000',
            'kilometraje' => 15000,
            'costo_adquisicion' => 22000,
            'precio_venta' => 26500,
        ]);
    }

    public function test_administracion_gestiona_matricula_transferencia_archivo_y_confirmacion_empresa_en_inventario(): void
    {
        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administracion');

        $vendedor = User::factory()->create();
        $vendedor->assignRole('Vendedor');

        $vehiculo = $this->crearVehiculoDemo('TRM7788');

        // 1. Vendedor NO tiene permiso para configurar trámites administrativos
        $this->actingAs($vendedor)
            ->patch(route('vehiculos.tramites-admin.configurar', $vehiculo), [
                'solicitar_matricula' => true,
                'solicitar_transferencia' => true,
            ])
            ->assertForbidden();

        // 2. Administración solicita ambos trámites
        $this->actingAs($admin)
            ->patch(route('vehiculos.tramites-admin.configurar', $vehiculo), [
                'solicitar_matricula' => true,
                'solicitar_transferencia' => true,
            ])
            ->assertRedirect();

        // Verificar que la alerta de verificación de propietario empresa está activa
        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $v = collect($page->toArray()['props']['vehiculos'])->firstWhere('id_vehiculo', 'TRM7788');
                $this->assertTrue($v['tramites_administrativos']['solicitar_matricula']);
                $this->assertTrue($v['tramites_administrativos']['solicitar_transferencia']);
                $this->assertTrue($v['tramites_administrativos']['alerta_verificar_propietario_empresa']);
            });

        // 3. Saldar Generación de Matrícula con comprobante privado -> suma a Costos y cambia contrato a Propio
        $this->actingAs($admin)
            ->post(route('vehiculos.tramites-admin.saldar', $vehiculo), [
                'tipo' => 'matricula',
                'monto' => 185.50,
                'comprobante' => UploadedFile::fake()->image('comp-mat.jpg'),
                'fecha_comprobante' => '2026-12-14',
                'nombre_pagador' => 'OPTIMUS S.A.',
                'numero_comprobante' => 'MAT-101',
            ])
            ->assertRedirect();

        // 4. Saldar Transferencia de Dominio -> suma a Costos
        $this->actingAs($admin)
            ->post(route('vehiculos.tramites-admin.saldar', $vehiculo), [
                'tipo' => 'transferencia',
                'monto' => 240.00,
                'comprobante' => UploadedFile::fake()->create('comp-transf.pdf', 100, 'application/pdf'),
                'fecha_comprobante' => '2026-12-14',
                'nombre_pagador' => 'OPTIMUS S.A.',
                'numero_comprobante' => 'TRF-202',
            ])
            ->assertRedirect();

        $vehActualizado = $vehiculo->fresh('tipoContrato');
        $this->assertTrue($vehActualizado->matricula_tramite_saldada);
        $this->assertTrue($vehActualizado->transferencia_tramite_saldada);
        $this->assertSame('Propio', $vehActualizado->tipoContrato?->nombre);
        $this->assertTrue(Storage::disk('local')->exists($vehActualizado->ruta_comprobante_tramite_matricula));
        $this->assertTrue(Storage::disk('local')->exists($vehActualizado->ruta_comprobante_tramite_transferencia));
        $this->assertEquals(425.50, (float) $vehActualizado->gastos_acumulados);
        $this->assertSame(2, CostoVehiculo::query()->where('id_vehiculo', 'TRM7788')->count());

        // 5. Subir archivo de Matrícula Actualizada en disco privado
        $this->actingAs($admin)
            ->post(route('vehiculos.matricula-actualizada.store', $vehiculo), [
                'archivo' => UploadedFile::fake()->create('matricula-nueva.pdf', 120, 'application/pdf'),
            ])
            ->assertRedirect();

        $vehActualizado = $vehiculo->fresh();
        $this->assertNotNull($vehActualizado->ruta_matricula_actualizada);
        $this->assertNotNull($vehActualizado->matricula_actualizada_at);
        $this->assertTrue(Storage::disk('local')->exists($vehActualizado->ruta_matricula_actualizada));

        // 6. Confirmar que el propietario ya somos nosotros -> limpia alerta y registra en Kardex
        $this->actingAs($admin)
            ->postJson(route('vehiculos.confirmar-propietario-empresa', $vehiculo), [
                'propietario_oficial' => 'OPTIMUS AUTOMOTRIZ S.A.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('transferencia_empresa_verificada', true);

        $this->assertTrue(
            Movimientos_vehiculo::query()
                ->where('id_vehiculo', 'TRM7788')
                ->where('descripcion', 'like', '%OPTIMUS AUTOMOTRIZ S.A.%')
                ->exists(),
        );

        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $v = collect($page->toArray()['props']['vehiculos'])->firstWhere('id_vehiculo', 'TRM7788');
                $this->assertFalse($v['tramites_administrativos']['alerta_verificar_propietario_empresa']);
                $this->assertTrue($v['tramites_administrativos']['transferencia_empresa_verificada']);
                $this->assertSame('OPTIMUS AUTOMOTRIZ S.A.', $v['tramites_administrativos']['propietario_empresa_confirmado']);
            });
    }
}

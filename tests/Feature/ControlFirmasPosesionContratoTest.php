<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Documentos_vehiculo;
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
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ControlFirmasPosesionContratoTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoYValidacion(User $usuario, string $placa): array
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'HYUNDAI']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'AUTOMOVIL']);
        $pais = Pais::firstOrCreate(['nombre' => 'COREA']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'GRIS']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'GASOLINA']);
        $trans = Transmision::firstOrCreate(['nombre' => 'MANUAL']);
        $tipoVeh = TipoVehiculo::firstOrCreate(['nombre' => 'SEDAN']);
        $serv = Servicio::firstOrCreate(['nombre' => 'PARTICULAR']);
        $patio = Patio::firstOrCreate(['nombre' => 'Patio Matriz']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'Disponible']);
        $contrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        $vehiculo = Vehiculo::query()->create([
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
            'modelo' => 'ACCENT',
            'anio' => 2022,
            'chasis' => "CHS{$placa}",
            'motor' => "MTR{$placa}",
            'cilindraje' => '1600',
            'kilometraje' => 22000,
            'costo_adquisicion' => 14500,
            'precio_venta' => 16900,
        ]);

        $validacion = ValidacionDocumento::query()->create([
            'placa' => $placa,
            'categoria_ingreso' => 'particular',
            'id_tipo_contrato' => $contrato->id_tipo_contrato,
            'ruta_documento' => 'validacion-documentos/test.jpg',
            'estado_revision' => 'aprobada',
            'subido_por' => $usuario->id,
            'datos_documento' => ['placa' => $placa],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => ['id_vehiculo' => $placa, 'costo_adquisicion' => 14500],
        ]);

        return [$vehiculo, $validacion];
    }

    public function test_marcar_posesion_contrato_registra_fecha_usuario_kardex_y_apaga_alerta_en_inventario(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create(['name' => 'Andrea Documentacion']);
        $admin->assignRole('Administrador');

        [$vehiculo, $validacion] = $this->crearVehiculoYValidacion($admin, 'PBC7701');

        // Antes de confirmar posesión, Inventario marca falta_contrato_fisico = true
        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Vehiculos/Inventario')
                ->where('vehiculos.0.id_vehiculo', 'PBC7701')
                ->where('vehiculos.0.contrato_en_posesion', false)
                ->where('vehiculos.0.falta_contrato_fisico', true)
            );

        // Guardar control de firmas completo con Contrato en posesión de nosotros
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.control-firmas.update', $validacion), [
                'generacion_actas' => true,
                'firma_proveedor' => true,
                'firma_nosotros' => true,
                'contrato_en_oficina' => true,
                'observacion_firmas' => 'Original en carpeta física',
            ])
            ->assertSessionHasNoErrors();

        $validacion->refresh();
        $vehiculo->refresh();
        $doc = Documentos_vehiculo::query()->where('id_vehiculo', 'PBC7701')->firstOrFail();

        $this->assertTrue($validacion->generacion_actas);
        $this->assertTrue($validacion->contrato_en_oficina);
        $this->assertNotNull($validacion->contrato_posesion_at);
        $this->assertSame($admin->id, $validacion->contrato_posesion_user_id);

        $this->assertTrue($vehiculo->contrato_en_posesion);
        $this->assertNotNull($vehiculo->contrato_posesion_at);
        $this->assertSame($admin->id, $vehiculo->contrato_posesion_user_id);

        $this->assertTrue($doc->generacion_actas);
        $this->assertNotNull($doc->contrato_posesion_at);
        $this->assertSame($admin->id, $doc->contrato_posesion_user_id);

        $movimiento = Movimientos_vehiculo::query()->where('id_vehiculo', 'PBC7701')->latest('id_movimiento')->first();
        $this->assertNotNull($movimiento);
        $this->assertStringContainsString('Contrato físico confirmado en posesión del concesionario por Andrea Documentacion el', $movimiento->descripcion);

        // Show expone fecha, usuario y generacion_actas
        $this->actingAs($admin)
            ->get(route('validacion-documentos.show', $validacion))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ValidacionDocumentos/Show')
                ->where('validacion.control_firmas.generacion_actas', true)
                ->where('validacion.control_firmas.contrato_en_posesion', true)
                ->where('validacion.control_firmas.contrato_posesion_usuario', 'Andrea Documentacion')
            );

        // Inventario apaga falta_contrato_fisico y expone usuario y fecha
        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Vehiculos/Inventario')
                ->where('vehiculos.0.id_vehiculo', 'PBC7701')
                ->where('vehiculos.0.contrato_en_posesion', true)
                ->where('vehiculos.0.falta_contrato_fisico', false)
                ->where('vehiculos.0.contrato_posesion_usuario', 'Andrea Documentacion')
            );

        // Al desmarcar contrato_en_oficina, se limpian fecha/usuario y vuelve la alerta
        $this->actingAs($admin)
            ->patch(route('validacion-documentos.control-firmas.update', $validacion), [
                'generacion_actas' => true,
                'firma_proveedor' => true,
                'firma_nosotros' => true,
                'contrato_en_oficina' => false,
                'observacion_firmas' => 'Devuelto a notaría',
            ])
            ->assertSessionHasNoErrors();

        $validacion->refresh();
        $vehiculo->refresh();

        $this->assertNull($validacion->contrato_posesion_at);
        $this->assertNull($validacion->contrato_posesion_user_id);
        $this->assertFalse($vehiculo->contrato_en_posesion);
        $this->assertNull($vehiculo->contrato_posesion_at);
        $this->assertNull($vehiculo->contrato_posesion_user_id);

        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Vehiculos/Inventario')
                ->where('vehiculos.0.contrato_en_posesion', false)
                ->where('vehiculos.0.falta_contrato_fisico', true)
            );
    }
}

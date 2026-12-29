<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\CustodiaDocumentoVehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Tipo_combustible;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustodiaDocumentosAutosolicitudTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoYPatios(): array
    {
        $patioOrigen = Patio::firstOrCreate(['nombre' => 'Patio Norte']);
        $patioDestino = Patio::firstOrCreate(['nombre' => 'Patio Matriz']);
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'KIA']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']);
        $pais = Pais::firstOrCreate(['nombre' => 'COREA']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'GRIS']);
        $combustible = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $transmision = Transmision::firstOrCreate(['nombre' => 'Automática']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'Disponible']);

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => 'PBA5544',
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $combustible->id_tipo_combustible,
            'id_transmision' => $transmision->id_transmision,
            'id_patio' => $patioOrigen->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'SELTOS',
            'anio' => 2024,
            'motor' => 'MOT5544',
            'chasis' => 'CHS5544',
            'cilindraje' => 1600,
            'kilometraje' => 5000,
            'costo_adquisicion' => 18000,
            'precio_venta' => 22000,
        ]);

        return [$vehiculo, $patioOrigen, $patioDestino];
    }

    public function test_user_can_register_autosolicitud_and_receive_custody_immediately_with_kardex(): void
    {
        [$vehiculo, , $patioDestino] = $this->crearVehiculoYPatios();
        $rolAdmin = Role::firstOrCreate(['name' => 'Administracion']);
        $usuario = User::factory()->create(['name' => 'Carlos Custodio']);
        $usuario->assignRole($rolAdmin);

        $usuarioSinRol = User::factory()->create(['name' => 'Sin Rol']);
        $this->actingAs($usuarioSinRol)
            ->post(route('vehiculos.custodia.solicitar', $vehiculo), [
                'items' => ['matricula', 'llaves'],
                'patio_destino_id' => $patioDestino->id_patio,
                'es_autosolicitud' => true,
            ])
            ->assertForbidden();

        $this->actingAs($usuario)
            ->post(route('vehiculos.custodia.solicitar', $vehiculo), [
                'items' => ['matricula', 'llaves'],
                'patio_destino_id' => $patioDestino->id_patio,
                'es_autosolicitud' => true,
                'observacion' => 'Retiro directo en oficina',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $registros = CustodiaDocumentoVehiculo::query()
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->get();

        $this->assertCount(2, $registros);
        foreach ($registros as $reg) {
            $this->assertSame('recibido', $reg->estado);
            $this->assertSame($usuario->id, $reg->usuario_entrega_id);
            $this->assertSame($usuario->id, $reg->usuario_recepcion_id);
            $this->assertSame($patioDestino->id_patio, $reg->patio_actual_id);
            $this->assertNotNull($reg->recibido_en);
        }

        $this->assertSame($patioDestino->id_patio, $vehiculo->fresh()->id_patio);
        $this->assertTrue(
            Movimientos_vehiculo::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->where('descripcion', 'like', '%Autosolicitud de custodia recibida por el mismo usuario%')
                ->exists(),
        );
    }

    public function test_normal_request_approval_by_administracion_and_double_click_is_idempotent(): void
    {
        [$vehiculo, , $patioDestino] = $this->crearVehiculoYPatios();
        $rolVendedor = Role::firstOrCreate(['name' => 'Vendedor']);
        $emisor = User::factory()->create(['name' => 'Emisor']);
        $emisor->assignRole($rolVendedor);
        $receptor = User::factory()->create(['name' => 'Receptor']);
        $receptor->assignRole($rolVendedor);
        $rolAdmin = Role::firstOrCreate(['name' => 'Administracion']);
        $administrativo = User::factory()->create(['name' => 'Ana Admin']);
        $administrativo->assignRole($rolAdmin);

        // 1. Crear solicitud normal dirigida a $receptor
        $this->actingAs($emisor)
            ->post(route('vehiculos.custodia.solicitar', $vehiculo), [
                'items' => ['matricula'],
                'patio_destino_id' => $patioDestino->id_patio,
                'usuario_recepcion_id' => $receptor->id,
                'es_autosolicitud' => false,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $custodia = CustodiaDocumentoVehiculo::query()->firstOrFail();
        $this->assertSame('pendiente_recepcion', $custodia->estado);

        // 2. Confirmar recepción por rol Administracion (sin 403)
        $this->actingAs($administrativo)
            ->patch(route('vehiculos.custodia.recibir', [$vehiculo, $custodia]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('recibido', $custodia->fresh()->estado);

        // 3. Simular doble clic accidental -> idempotente, NO lanza error 409
        $this->actingAs($administrativo)
            ->patch(route('vehiculos.custodia.recibir', [$vehiculo, $custodia]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }
}

<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\ValidacionDocumento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VehiculoNuevoPlacaTemporalTest extends TestCase
{
    use RefreshDatabase;

    public function test_ingreso_categoria_nuevos_genera_placa_nvo_de_7_caracteres_y_valida_max_10(): void
    {
        $user = User::factory()->create();
        $proveedor = Proveedor::query()->create([
            'tipo' => 'Concesionario',
            'nombre' => 'Importadora Motors S.A.',
            'ruc_cedula' => '1791122334001',
        ]);

        // 0. Exige proveedor y lugar de retiro para categoría Nuevos
        $this->actingAs($user)
            ->post(route('vehiculos.store'), [
                'categoria_ingreso' => 'nuevos',
                'marca_nombre' => 'CHEVROLET',
                'modelo' => 'GROOVE',
                'anio' => 2026,
                'color_nombre' => 'BLANCO',
            ])
            ->assertSessionHasErrors(['id_proveedor', 'lugar_retiro']);

        // 1. Sin placa manual -> genera placa temporal NVOXXXX (exactamente 7 caracteres) y guarda proveedor + lugar de retiro
        $this->actingAs($user)
            ->post(route('vehiculos.store'), [
                'categoria_ingreso' => 'nuevos',
                'id_vehiculo' => '',
                'id_proveedor' => $proveedor->id_proveedor,
                'marca_nombre' => 'CHEVROLET',
                'modelo' => 'GROOVE',
                'anio' => 2026,
                'color_nombre' => 'BLANCO',
                'lugar_retiro' => 'Bodega Importadora Quito',
            ])
            ->assertRedirect(route('vehiculos.create'))
            ->assertSessionHasNoErrors();

        $validacion = ValidacionDocumento::query()->latest('id')->firstOrFail();
        $this->assertSame(7, strlen($validacion->placa));
        $this->assertMatchesRegularExpression('/^NVO\d{4}$/', $validacion->placa);
        $this->assertSame('Bodega Importadora Quito', $validacion->lugar_retiro);
        $this->assertSame($proveedor->id_proveedor, (int) ($validacion->datos_ingreso['id_proveedor'] ?? 0));

        $orden = AlistamientoVehiculo::query()->where('validacion_documento_id', $validacion->id)->firstOrFail();
        $this->assertSame($validacion->placa, $orden->placa_referencia);
        $this->assertSame('Bodega Importadora Quito', $orden->lugar_retiro);

        // 2. Placa manual superior a 10 caracteres es rechazada antes de tocar MySQL
        $this->actingAs($user)
            ->post(route('vehiculos.store'), [
                'categoria_ingreso' => 'nuevos',
                'id_vehiculo' => 'NUEVO-12345678',
                'id_proveedor' => $proveedor->id_proveedor,
                'marca_nombre' => 'KIA',
                'modelo' => 'SOLUTO',
                'anio' => 2026,
                'color_nombre' => 'GRIS',
                'lugar_retiro' => 'Agencia Norte',
            ])
            ->assertSessionHasErrors('id_vehiculo');
    }
}

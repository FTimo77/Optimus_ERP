<?php

namespace Tests\Feature;

use App\Models\Documentos_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ValidacionControlFirmasTest extends TestCase
{
    use RefreshDatabase;

    public function test_usuario_puede_guardar_control_de_firmas_y_posesion_en_validacion(): void
    {
        $usuario = User::factory()->create();

        $validacion = ValidacionDocumento::create([
            'placa' => 'PBA1234',
            'categoria_ingreso' => 'empresa',
            'estado_revision' => 'pendiente',
            'subido_por' => $usuario->id,
            'datos_documento' => [],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
        ]);

        $response = $this->actingAs($usuario)
            ->patch(route('validacion-documentos.control-firmas.update', $validacion), [
                'firma_nosotros' => true,
                'firma_proveedor' => true,
                'contrato_en_oficina' => false,
                'observacion_firmas' => 'Falta archivar el contrato físico en carpeta.',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $validacion->refresh();

        $this->assertTrue($validacion->firma_nosotros);
        $this->assertTrue($validacion->firma_proveedor);
        $this->assertFalse($validacion->contrato_en_oficina);
        $this->assertSame('Falta archivar el contrato físico en carpeta.', $validacion->observacion_firmas);
        $this->assertSame($usuario->id, $validacion->firmas_actualizado_por);
        $this->assertNotNull($validacion->firmas_actualizado_en);

        $this->actingAs($usuario)
            ->get(route('validacion-documentos.show', $validacion))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ValidacionDocumentos/Show')
                ->where('validacion.control_firmas.firma_nosotros', true)
                ->where('validacion.control_firmas.firma_proveedor', true)
                ->where('validacion.control_firmas.contrato_en_oficina', false)
                ->where('validacion.control_firmas.observacion_firmas', 'Falta archivar el contrato físico en carpeta.')
                ->where('validacion.control_firmas.actualizado_por', $usuario->name)
            );
    }

    public function test_control_de_firmas_sincroniza_documentos_vehiculo_y_registra_kardex_si_vehiculo_existe(): void
    {
        $usuario = User::factory()->create();

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Toyota', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Automóvil', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Japón', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Blanco', 'created_at' => now(), 'updated_at' => now()]);
        $idCombustible = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTransmision = DB::table('transmisiones')->insertGetId(['nombre' => 'Automática', 'created_at' => now(), 'updated_at' => now()]);
        $idEstado = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Disponible', 'created_at' => now(), 'updated_at' => now()]);

        Vehiculo::create([
            'id_vehiculo' => 'PBA9876',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idCombustible,
            'id_transmision' => $idTransmision,
            'id_estado' => $idEstado,
            'modelo' => 'Corolla',
            'anio' => 2022,
            'motor' => 'MTR987654',
            'chasis' => 'CHS987654',
            'cilindraje' => '1800',
            'costo_adquisicion' => 18000,
        ]);

        $validacion = ValidacionDocumento::create([
            'placa' => 'PBA9876',
            'categoria_ingreso' => 'particular',
            'estado_revision' => 'aprobada',
            'subido_por' => $usuario->id,
            'datos_documento' => [],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
        ]);

        $this->actingAs($usuario)
            ->patch(route('validacion-documentos.control-firmas.update', $validacion), [
                'firma_nosotros' => true,
                'firma_proveedor' => true,
                'contrato_en_oficina' => true,
                'observacion_firmas' => 'Todo firmado y archivado en oficina.',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $docVehiculo = Documentos_vehiculo::query()
            ->where('id_vehiculo', 'PBA9876')
            ->first();

        $this->assertNotNull($docVehiculo);
        $this->assertTrue($docVehiculo->firma_nosotros);
        $this->assertTrue($docVehiculo->firma_proveedor);
        $this->assertTrue($docVehiculo->contrato_en_oficina);
        $this->assertSame('Todo firmado y archivado en oficina.', $docVehiculo->observacion_firmas);
        $this->assertSame($usuario->id, $docVehiculo->firmas_actualizado_por);

        $movimiento = Movimientos_vehiculo::query()
            ->where('id_vehiculo', 'PBA9876')
            ->latest('id_movimiento')
            ->first();

        $this->assertNotNull($movimiento);
        $this->assertStringContainsString('Firma Concesionario: Completado', (string) $movimiento->descripcion);
        $this->assertStringContainsString('Contrato físico en oficina: Completado', (string) $movimiento->descripcion);
    }
}

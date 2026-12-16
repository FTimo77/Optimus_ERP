<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Documentos_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SeparacionConstanciaContratoInventarioTest extends TestCase
{
    use RefreshDatabase;

    public function test_constancia_generada_no_duplica_ni_ocupa_contrato_legal_en_inventario(): void
    {
        $disk = config('filesystems.default', 'local');
        Storage::fake($disk);
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'NISSAN']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'AUTOMOVIL']);
        $pais = Pais::firstOrCreate(['nombre' => 'JAPON']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'AZUL']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'GASOLINA']);
        $trans = Transmision::firstOrCreate(['nombre' => 'MANUAL']);
        $tipoVeh = TipoVehiculo::firstOrCreate(['nombre' => 'SEDAN']);
        $serv = Servicio::firstOrCreate(['nombre' => 'PARTICULAR']);
        $patio = Patio::firstOrCreate(['nombre' => 'Patio Matriz']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'Disponible']);
        $contratoTipo = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        $vehiculo = Vehiculo::query()->create([
            'id_vehiculo' => 'PBC9101',
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_tipo_vehiculo' => $tipoVeh->id_tipo_vehiculo,
            'id_servicio' => $serv->id_servicio,
            'id_tipo_contrato' => $contratoTipo->id_tipo_contrato,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'VERSA',
            'anio' => 2022,
            'chasis' => 'CHSPBC9101',
            'motor' => 'MTRPBC9101',
            'cilindraje' => '1600',
            'kilometraje' => 18000,
            'costo_adquisicion' => 15000,
            'precio_venta' => 17800,
        ]);

        Documentos_vehiculo::query()->create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'id_tipo_contrato' => $contratoTipo->id_tipo_contrato,
        ]);

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'PBC9101',
            'categoria_ingreso' => 'particular',
            'id_tipo_contrato' => $contratoTipo->id_tipo_contrato,
            'ruta_documento' => 'validacion-documentos/mat.jpg',
            'estado_revision' => 'aprobada',
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'PBC9101'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => ['id_vehiculo' => 'PBC9101', 'costo_adquisicion' => 15000],
        ]);

        // 1. Generar Constancia de compra desde Validación de Documentos
        $this->actingAs($admin)
            ->postJson(route('validacion-documentos.generar.constancia', $validacion), [
                'nombre_completo' => 'PEDRO MARTINEZ',
                'cedula' => '1805566778',
                'es_casado' => false,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $doc = Documentos_vehiculo::query()->where('id_vehiculo', 'PBC9101')->firstOrFail();
        $this->assertNotNull($doc->ruta_constancia);
        $this->assertNull($doc->ruta_contrato);

        // 2. En Inventario: Constancia habilitada por separado, pero Contrato sigue pendiente de subir
        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Vehiculos/Inventario')
                ->where('vehiculos.0.id_vehiculo', 'PBC9101')
                ->where('vehiculos.0.tiene_constancia_compra', true)
                ->where('vehiculos.0.tiene_contrato_cargado', false)
                ->where('vehiculos.0.contrato_pendiente', true)
                ->where('vehiculos.0.contrato_archivo_url', null)
            );

        // Descargar constancia devuelve Constancia_de_compra_PBC9101.docx, mientras contrato devuelve 404
        $this->actingAs($admin)
            ->get(route('vehiculos.documentos.descargar', ['PBC9101', 'constancia']))
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename=Constancia_de_compra_PBC9101.docx');

        $this->actingAs($admin)
            ->get(route('vehiculos.documentos.descargar', ['PBC9101', 'contrato']))
            ->assertNotFound();

        // 3. Subir Contrato legal en Inventario: ambos archivos coexisten por separado
        $this->actingAs($admin)
            ->post(route('vehiculos.contrato.store', $vehiculo), [
                'contrato' => UploadedFile::fake()->create('contrato_legal.pdf', 100, 'application/pdf'),
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehiculos.0.tiene_constancia_compra', true)
                ->where('vehiculos.0.tiene_contrato_cargado', true)
                ->where('vehiculos.0.contrato_pendiente', false)
            );

        $this->actingAs($admin)
            ->get(route('vehiculos.contrato.descargar', $vehiculo))
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename=Contrato_PBC9101.pdf');
    }
}

<?php

namespace Tests\Feature;

use App\Models\CustodiaDocumentoVehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Patio;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class Paso4DocsFisicosAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_paso_4_envia_4_docs_fisicos_a_inventario_y_admin_confirma_recepcion(): void
    {
        $vendedor = User::factory()->create(['name' => 'Vendedor Paso 4']);
        $vendedor->assignRole('Vendedor');

        $admin = User::factory()->create(['name' => 'Receptor Admin']);
        $admin->assignRole('Administracion');

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Hyundai', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'SUV', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Corea', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Plata', 'created_at' => now(), 'updated_at' => now()]);
        $idComb = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTrans = DB::table('transmisiones')->insertGetId(['nombre' => 'Automática', 'created_at' => now(), 'updated_at' => now()]);
        $idEstado = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Disponible', 'created_at' => now(), 'updated_at' => now()]);
        $patio = Patio::create(['nombre' => 'Patio Matriz']);

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => 'PBA8899',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idComb,
            'id_transmision' => $idTrans,
            'id_estado' => $idEstado,
            'id_patio' => $patio->id_patio,
            'metodo_ingreso' => 'particular',
            'modelo' => 'Tucson',
            'anio' => 2022,
            'motor' => 'MTR8899',
            'chasis' => 'CHS8899',
            'cilindraje' => '2000',
            'costo_adquisicion' => 21000,
        ]);

        $validacion = ValidacionDocumento::create([
            'placa' => 'PBA8899',
            'categoria_ingreso' => 'particular',
            'estado_revision' => 'aprobada',
            'ruta_documento' => 'validacion-documentos/test.pdf',
            'mime_type' => 'application/pdf',
            'subido_por' => $vendedor->id,
            'datos_ingreso' => [],
            'datos_documento' => [],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
        ]);

        // 1. Vendedor envía los 4 documentos físicos
        $this->actingAs($vendedor)
            ->post(route('validacion-documentos.enviar-docs-fisicos-admin', $validacion->id), [
                'acta_entrega' => true,
                'uafe' => true,
                'constancia_firmada' => true,
                'contrato_firmado' => true,
                'observacion' => 'Carpeta completa con firmas',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $validacion->refresh();
        $this->assertTrue($validacion->checklist_docs_fisicos_enviado);

        $custodias = CustodiaDocumentoVehiculo::query()
            ->where('id_vehiculo', 'PBA8899')
            ->whereIn('item', array_keys(CustodiaDocumentoVehiculo::ITEMS_DOCS_FISICOS_ADMIN))
            ->get();

        $this->assertCount(4, $custodias);
        foreach ($custodias as $c) {
            $this->assertSame('pendiente_recepcion', $c->estado);
        }

        // Kardex registrado
        $mov = Movimientos_vehiculo::query()
            ->where('id_vehiculo', 'PBA8899')
            ->latest('id_movimiento')
            ->first();
        $this->assertNotNull($mov);
        $this->assertStringContainsString('Documentos físicos (Acta de entrega, UAFE, Constancia firmada, Contrato firmado) enviados a Administración', (string) $mov->descripcion);

        // 2. Verificar que aparecen en custodia_actual en Inventario
        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $v = collect($page->toArray()['props']['vehiculos'])->firstWhere('id_vehiculo', 'PBA8899');
                $items = collect($v['custodia_actual'])->pluck('item')->all();
                $this->assertContains('acta_entrega', $items);
                $this->assertContains('uafe', $items);
                $this->assertContains('constancia_firmada', $items);
                $this->assertContains('contrato_firmado', $items);
            });

        // 3. Administración confirma la recepción de los 4 documentos
        foreach ($custodias as $c) {
            $this->actingAs($admin)
                ->patch(route('vehiculos.custodia.recibir', [$vehiculo->id_vehiculo, $c->id_custodia]))
                ->assertSessionHasNoErrors();
        }

        // 4. Verificar que Paso 4 en Show.vue refleja todos_recibidos = true
        $this->actingAs($vendedor)
            ->get(route('validacion-documentos.show', $validacion->id))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $docs = $page->toArray()['props']['validacion']['docs_fisicos_admin'];
                $this->assertTrue($docs['enviado']);
                $this->assertTrue($docs['todos_recibidos']);
                $this->assertSame('Receptor Admin', $docs['items'][0]['recibido_por']);
            });

        // 5. Expediente Empresa es rechazado con 409
        $validacionEmpresa = ValidacionDocumento::create([
            'placa' => 'PBA9911',
            'categoria_ingreso' => 'empresa',
            'estado_revision' => 'aprobada',
            'ruta_documento' => 'validacion-documentos/test2.pdf',
            'mime_type' => 'application/pdf',
            'subido_por' => $vendedor->id,
            'datos_ingreso' => [],
            'datos_documento' => [],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
        ]);

        $this->actingAs($vendedor)
            ->post(route('validacion-documentos.enviar-docs-fisicos-admin', $validacionEmpresa->id), [
                'acta_entrega' => true,
                'uafe' => false,
                'constancia_firmada' => false,
                'contrato_firmado' => false,
            ])
            ->assertStatus(409);
    }
}

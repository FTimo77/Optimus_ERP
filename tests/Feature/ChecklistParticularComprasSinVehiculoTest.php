<?php

namespace Tests\Feature;

use App\Models\SolicitudCompraAlistamiento;
use App\Models\User;
use App\Models\ValidacionDocumento;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ChecklistParticularComprasSinVehiculoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_checklist_particular_sin_vehiculo_envia_faltantes_a_compras_con_placa_y_descripcion(): void
    {
        $vendedor = User::factory()->create(['name' => 'Asesor Particular']);
        $vendedor->assignRole('Vendedor');

        $compras = User::factory()->create(['name' => 'Operador Compras']);
        $compras->assignRole('Compras');

        $idMarca = DB::table('marca_vehiculos')->insertGetId([
            'nombre' => 'Kia',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Expediente Particular aprobado (pendiente_comprobante), aún SIN registro en tabla vehiculos
        $validacion = ValidacionDocumento::create([
            'placa' => 'PBA7788',
            'categoria_ingreso' => 'particular',
            'estado_revision' => 'pendiente_comprobante',
            'ruta_documento' => 'validacion-documentos/test-matricula.pdf',
            'mime_type' => 'application/pdf',
            'subido_por' => $vendedor->id,
            'datos_ingreso' => [
                'id_marca' => $idMarca,
                'modelo' => 'Sportage',
                'anio' => 2021,
            ],
            'datos_documento' => [
                'placa' => 'PBA7788',
                'marca' => 'Kia',
                'modelo' => 'Sportage',
                'anio' => 2021,
                'clase' => 'AUTOMOVIL',
            ],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
        ]);

        $this->actingAs($vendedor)
            ->post(route('validacion-documentos.checklist-recepcion.store', $validacion->id), [
                'checklist_sencillo' => [
                    'gata' => 'faltante',
                    'gata_observacion' => 'No entregó el propietario',
                    'llave_ruedas' => 'faltante',
                    'palancas' => 'no_aplica',
                    'tapacubos' => 'presente',
                    'estado_llanta_emergencia' => 'buen_estado',
                    'todo_electrico_ok' => true,
                    'todo_mecanico_ok' => true,
                ],
                'checklist_documentacion' => [
                    'tiene_matricula' => true,
                    'tiene_rtv' => false,
                    'tiene_llaves' => true,
                    'cantidad_llaves_recibidas' => 2,
                ],
                'observaciones' => 'Falta gata y llave de ruedas',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $solicitudes = SolicitudCompraAlistamiento::query()
            ->where('validacion_documento_id', $validacion->id)
            ->get();

        $this->assertCount(2, $solicitudes);
        foreach ($solicitudes as $sol) {
            $this->assertNull($sol->id_vehiculo);
            $this->assertSame('PBA7788', $sol->placa_referencia);
            $this->assertSame('Kia Sportage 2021', $sol->vehiculo_descripcion);
            $this->assertSame(SolicitudCompraAlistamiento::CATEGORIA_REPUESTO_HERRAMIENTA, $sol->categoria_solicitud);
            $this->assertSame('Checklist Documentos (Particular)', $sol->origen);
            $this->assertSame('pendiente', $sol->estado);
        }

        // Verificar que inmediatamente aparece en el módulo de Compras con placa, vehículo y badge Particular
        $this->actingAs($compras)
            ->get(route('compras.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $vehiculos = collect($page->toArray()['props']['vehiculos']);
                $grupo = $vehiculos->firstWhere('placa_mostrar', 'PBA7788');

                $this->assertNotNull($grupo);
                $this->assertSame('Kia Sportage (2021)', $grupo['vehiculo_mostrar']);
                $this->assertTrue($grupo['en_documentos_particular']);
                $this->assertSame(2, $grupo['total_pendientes']);
                $this->assertCount(2, $grupo['solicitudes']);
            });
    }
}

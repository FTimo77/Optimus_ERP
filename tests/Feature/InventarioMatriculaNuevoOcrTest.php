<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\BodegaElemento;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\CostoVehiculo;
use App\Models\Documentos_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Tipo_combustible;
use App\Models\Transmision;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InventarioMatriculaNuevoOcrTest extends TestCase
{
    use RefreshDatabase;

    public function test_solo_nuevos_muestra_indicador_y_escaneo_completa_ficha_y_reemplaza_placa_en_cascada(): void
    {
        Storage::fake('local');
        config(['services.gemini.api_key' => 'test-gemini-key']);
        Http::preventStrayRequests();
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'placa' => 'P8A9876',
                                'chasis' => '9BG116G00RC123456',
                                'motor' => 'L2B240987654',
                                'cilindraje' => '1500 CC',
                                'marca' => 'OTRA MARCA IGNORADA',
                                'modelo' => 'OTRO MODELO IGNORADO',
                                'anio' => '2025',
                                'color' => 'OTRO COLOR IGNORADO',
                                'clase' => 'AUTOMOVIL',
                                'pais' => 'BRASIL',
                                'tipo_vehiculo' => 'SEDAN',
                                'servicio' => 'PARTICULAR',
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = User::factory()->create(['name' => 'Admin Inventario']);
        $admin->assignRole('Administrador');

        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'CHEVROLET']);
        $clasePend = Clase_Vehiculo::firstOrCreate(['nombre' => 'POR DEFINIR']);
        $paisPend = Pais::firstOrCreate(['nombre' => 'POR DEFINIR']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'BLANCO']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Manual']);
        $patio = Patio::firstOrCreate(['nombre' => 'Patio Norte']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'Disponible']);

        // 1. Vehículo categoría Particular (NO debe permitir escaneo de Nuevo ni mostrar indicador)
        $particular = Vehiculo::query()->create([
            'id_vehiculo' => 'PBA1111',
            'metodo_ingreso' => 'particular',
            'id_marca' => $marca->id_marca,
            'id_clase' => $clasePend->id_clase,
            'id_pais' => $paisPend->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'ONIX',
            'anio' => 2024,
            'motor' => 'MOT1111',
            'chasis' => 'CHS1111',
            'cilindraje' => '1200',
            'kilometraje' => 10000,
            'costo_adquisicion' => 12000,
            'precio_venta' => 15000,
        ]);

        $this->actingAs($admin)
            ->postJson(route('vehiculos.matricula-nuevo.store', $particular->id_vehiculo), [
                'archivo' => UploadedFile::fake()->image('mat.jpg'),
            ])
            ->assertForbidden();

        // 2. Vehículo categoría Nuevos con placa temporal NVO4821 y registros hijos en múltiples tablas
        $nuevo = Vehiculo::query()->create([
            'id_vehiculo' => 'NVO4821',
            'metodo_ingreso' => 'nuevos',
            'id_marca' => $marca->id_marca,
            'id_clase' => $clasePend->id_clase,
            'id_pais' => $paisPend->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'GROOVE',
            'anio' => 2026,
            'motor' => 'PENDIENTE',
            'chasis' => 'PENDIENTE',
            'cilindraje' => 'POR DEFINIR',
            'kilometraje' => 0,
            'costo_adquisicion' => 18000,
            'precio_venta' => 21000,
        ]);

        AlistamientoVehiculo::query()->create([
            'id_vehiculo' => 'NVO4821',
            'placa_referencia' => 'NVO4821',
            'estado' => 'finalizado',
            'fecha_inicio' => now(),
        ]);
        CostoVehiculo::query()->create([
            'id_vehiculo' => 'NVO4821',
            'user_id' => $admin->id,
            'categoria' => 'Estética / Tapicería / Lavado',
            'origen_modulo' => 'Manual',
            'concepto' => 'Lavado pre-entrega',
            'monto' => 25.00,
            'fecha_pago' => '2026-12-11',
        ]);
        BodegaElemento::query()->create([
            'id_vehiculo' => 'NVO4821',
            'nombre' => 'Gata',
            'categoria' => 'Herramienta Vehicular',
            'cantidad' => 1,
            'estado_fisico' => 'Bueno',
            'en_custodia' => true,
        ]);
        ValidacionDocumento::query()->create([
            'placa' => 'NVO4821',
            'categoria_ingreso' => 'nuevos',
            'ruta_documento' => 'validacion-documentos/doc.pdf',
            'nombre_archivo_original' => 'doc.pdf',
            'mime_type' => 'application/pdf',
            'estado_revision' => 'aprobada',
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'NVO4821'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => ['id_vehiculo' => 'NVO4821'],
        ]);

        // Antes de subir matrícula: Inventario muestra indicador discreto solo para Nuevos
        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $porPlaca = collect($page->toArray()['props']['vehiculos'])->keyBy('id_vehiculo');
                $this->assertFalse($porPlaca['PBA1111']['ficha_nuevo_pendiente']);
                $this->assertTrue($porPlaca['NVO4821']['ficha_nuevo_pendiente']);
                $this->assertTrue($porPlaca['NVO4821']['es_placa_temporal']);
            });

        // 3. Subir y escanear matrícula del vehículo Nuevo
        $this->actingAs($admin)
            ->postJson(route('vehiculos.matricula-nuevo.store', 'NVO4821'), [
                'archivo' => UploadedFile::fake()->image('matricula_definitiva.jpg', 900, 600),
                'autocompletar_ia' => true,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('placa_anterior', 'NVO4821')
            ->assertJsonPath('placa_final', 'PBA9876')
            ->assertJsonPath('placa_actualizada', true)
            ->assertJsonPath('ocr_aplicado', true);

        // Placa temporal eliminada, placa definitiva creada con datos completados y datos previos intactos
        $this->assertNull(Vehiculo::query()->find('NVO4821'));
        $actualizado = Vehiculo::query()->with(['marca', 'clase', 'pais', 'color', 'tipoVehiculo', 'servicio'])->findOrFail('PBA9876');

        // Datos que ya tenía NO se sobrescribieron
        $this->assertSame('CHEVROLET', $actualizado->marca->nombre);
        $this->assertSame('GROOVE', $actualizado->modelo);
        $this->assertSame(2026, (int) $actualizado->anio);
        $this->assertSame('BLANCO', $actualizado->color->nombre);

        // Datos faltantes SÍ se completaron
        $this->assertSame('9BG116G00RC123456', $actualizado->chasis);
        $this->assertSame('L2B240987654', $actualizado->motor);
        $this->assertSame('1500 CC', $actualizado->cilindraje);
        $this->assertSame('AUTOMOVIL', $actualizado->clase->nombre);
        $this->assertSame('BRASIL', $actualizado->pais->nombre);
        $this->assertSame('SEDAN', $actualizado->tipoVehiculo->nombre);
        $this->assertSame('PARTICULAR', $actualizado->servicio->nombre);

        // Tablas hijas actualizadas en cascada
        $this->assertDatabaseHas('alistamientos_vehiculos', ['id_vehiculo' => 'PBA9876', 'placa_referencia' => 'PBA9876']);
        $this->assertDatabaseHas('costos_vehiculos', ['id_vehiculo' => 'PBA9876', 'concepto' => 'Lavado pre-entrega']);
        $this->assertDatabaseHas('bodega_elementos', ['id_vehiculo' => 'PBA9876', 'nombre' => 'Gata']);
        $this->assertDatabaseHas('validacion_documentos', ['placa' => 'PBA9876']);

        // Matrícula guardada en disco privado local y descargable con nosniff
        $doc = Documentos_vehiculo::query()->where('id_vehiculo', 'PBA9876')->firstOrFail();
        Storage::disk('local')->assertExists($doc->ruta_matricula);

        $this->actingAs($admin)
            ->get(route('vehiculos.documentos.descargar', ['PBA9876', 'matricula']))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Kardex registra el reemplazo de placa
        $this->assertTrue(
            Movimientos_vehiculo::query()
                ->where('id_vehiculo', 'PBA9876')
                ->where('descripcion', 'like', '%placa actualizada de NVO4821 a PBA9876%')
                ->exists(),
        );

        // En Inventario desaparece el indicador pendiente
        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $porPlaca = collect($page->toArray()['props']['vehiculos'])->keyBy('id_vehiculo');
                $this->assertArrayHasKey('PBA9876', $porPlaca->all());
                $this->assertFalse($porPlaca['PBA9876']['ficha_nuevo_pendiente']);
                $this->assertFalse($porPlaca['PBA9876']['es_placa_temporal']);
            });
    }
}

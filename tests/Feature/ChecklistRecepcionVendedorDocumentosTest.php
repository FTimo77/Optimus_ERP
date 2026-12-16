<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\CustodiaDocumentoVehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\SolicitudCompraAlistamiento;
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

class ChecklistRecepcionVendedorDocumentosTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function datosIngresoBase(string $placa): array
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'TOYOTA']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'AUTOMOVIL']);
        $pais = Pais::firstOrCreate(['nombre' => 'JAPON']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'BLANCO']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'GASOLINA']);
        $trans = Transmision::firstOrCreate(['nombre' => 'MANUAL']);
        $tipoVeh = TipoVehiculo::firstOrCreate(['nombre' => 'SEDAN']);
        $contrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        return [
            'id_vehiculo' => $placa,
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_tipo_vehiculo' => $tipoVeh->id_tipo_vehiculo,
            'id_tipo_contrato' => $contrato->id_tipo_contrato,
            'modelo' => 'COROLLA',
            'anio' => 2022,
            'motor' => "MTR{$placa}",
            'chasis' => "CHS{$placa}",
            'cilindraje' => '1800',
            'kilometraje' => 25000,
            'costo_adquisicion' => 16000,
            'precio_venta' => 19000,
        ];
    }

    public function test_particular_bloquea_pagos_hasta_que_vendedor_complete_checklist_de_recepcion(): void
    {
        $disk = config('filesystems.default', 'local');
        Storage::fake($disk);
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $vendedor = User::factory()->create(['name' => 'Carlos Vendedor']);
        $vendedor->assignRole('Vendedor');

        $administ = User::factory()->create(['name' => 'Lucia Administracion']);
        $administ->assignRole('Administracion');

        Storage::disk($disk)->put('validacion-documentos/pbc5501.jpg', 'contenido');

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'PBC5501',
            'categoria_ingreso' => 'particular',
            'forma_pago' => 'contado',
            'ruta_documento' => 'validacion-documentos/pbc5501.jpg',
            'estado_revision' => 'pendiente_comprobante',
            'checklist_recepcion_completado' => false,
            'subido_por' => $vendedor->id,
            'datos_documento' => ['placa' => 'PBC5501'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => $this->datosIngresoBase('PBC5501'),
        ]);

        // 1. Show indica requiere_checklist_previo_pagos = true para ambos roles
        $this->actingAs($vendedor)
            ->get(route('validacion-documentos.show', $validacion))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('validacion.requiere_checklist_previo_pagos', true)
                ->where('validacion.puede_completar_checklist_recepcion', true)
            );

        $this->actingAs($administ)
            ->get(route('validacion-documentos.show', $validacion))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('validacion.requiere_checklist_previo_pagos', true)
                ->where('validacion.puede_completar_checklist_recepcion', false)
            );

        // 2. Ni Administracion ni Vendedor pueden subir comprobante antes del checklist
        $this->actingAs($administ)
            ->post(route('validacion-documentos.pago.store', $validacion), [
                'forma_pago' => 'contado',
                'documento_comprobante' => UploadedFile::fake()->image('comp.jpg'),
                'monto' => 16000,
                'fecha_pago' => '2026-12-15',
            ])
            ->assertSessionHasErrors('checklist_recepcion');

        // 3. Administracion NO puede guardar el checklist (403)
        $payloadChecklist = [
            'checklist_sencillo' => [
                'gata' => 'faltante',
                'gata_observacion' => 'Sin gata al recibir',
                'llave_ruedas' => 'presente',
                'llave_ruedas_observacion' => '',
                'palancas' => 'no_aplica',
                'palancas_observacion' => '',
                'tapacubos' => 'presente',
                'tapacubos_observacion' => '',
                'estado_llanta_emergencia' => 'buen_estado',
                'llanta_emergencia_observacion' => '',
                'todo_electrico_ok' => false,
                'fallos_electricos' => ['Batería'],
                'fallos_electricos_detalle' => 'Batería descargada',
                'todo_mecanico_ok' => true,
                'fallos_mecanicos' => [],
                'fallos_mecanicos_detalle' => '',
            ],
            'checklist_documentacion' => [
                'tiene_matricula' => true,
                'tiene_rtv' => true,
                'tiene_llaves' => true,
                'cantidad_llaves_recibidas' => 2,
                'observacion' => 'Dos llaves originales',
            ],
            'observaciones' => 'Vehículo con falta de gata y batería baja',
        ];

        $this->actingAs($administ)
            ->post(route('validacion-documentos.checklist-recepcion.store', $validacion), $payloadChecklist)
            ->assertForbidden();

        // 4. Vendedor completa y guarda el checklist
        $this->actingAs($vendedor)
            ->post(route('validacion-documentos.checklist-recepcion.store', $validacion), $payloadChecklist)
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $validacion->refresh();
        $this->assertTrue($validacion->checklist_recepcion_completado);
        $this->assertNotNull($validacion->checklist_recepcion_at);
        $this->assertSame($vendedor->id, $validacion->checklist_recepcion_user_id);

        // 5. Ahora Administracion SÍ puede subir comprobante, sincroniza Alistamiento y Kardex
        $this->actingAs($administ)
            ->post(route('validacion-documentos.pago.store', $validacion), [
                'forma_pago' => 'contado',
                'documento_comprobante' => UploadedFile::fake()->image('comp.jpg'),
                'monto' => 16000,
                'fecha_pago' => '2026-12-15',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $orden = AlistamientoVehiculo::query()->where('id_vehiculo', 'PBC5501')->firstOrFail();
        $this->assertSame('faltante', $orden->checklist_sencillo['gata'] ?? null);

        // 6. Conexión 2: Faltantes (Gata) y Fallos eléctricos (Batería) se enviaron automáticamente a Compras
        $solicitudesCompras = SolicitudCompraAlistamiento::query()
            ->where('id_vehiculo', 'PBC5501')
            ->where('origen', 'Vendedor - Checklist Recepción')
            ->get();
        $this->assertCount(2, $solicitudesCompras);

        // 7. Conexión 1: Documentos y llaves aparecen directamente en la tabla nativa custodia_documentos_vehiculos
        $vehiculo = Vehiculo::query()->findOrFail('PBC5501');
        $this->assertSame(2, $vehiculo->llaves_recibidas_asesor);
        $this->assertContains('Matrícula física', $vehiculo->documentos_recibidos_asesor ?? []);

        $custodiasIniciales = CustodiaDocumentoVehiculo::query()
            ->where('id_vehiculo', 'PBC5501')
            ->get()
            ->keyBy('item');
        $this->assertCount(3, $custodiasIniciales);
        $this->assertSame('en_poder_asesor', $custodiasIniciales['matricula']->estado);
        $this->assertSame($vendedor->id, $custodiasIniciales['matricula']->usuario_entrega_id);
        $this->assertSame('en_poder_asesor', $custodiasIniciales['rtv']->estado);
        $this->assertSame('en_poder_asesor', $custodiasIniciales['llaves']->estado);
        $this->assertStringContainsString('2 llaves', (string) $custodiasIniciales['llaves']->observacion);

        $this->actingAs($administ)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehiculos.0.id_vehiculo', 'PBC5501')
                ->where('vehiculos.0.custodia_actual.0.item', 'matricula')
                ->where('vehiculos.0.custodia_actual.0.estado', 'en_poder_asesor')
                ->where('vehiculos.0.custodia_actual.0.usuario_entrega', 'Carlos Vendedor')
                ->where('vehiculos.0.custodia_actual.0.usuario_recepcion', 'Carlos Vendedor')
                ->where('vehiculos.0.custodia_actual.2.item', 'llaves')
                ->where('vehiculos.0.custodia_actual.2.estado', 'en_poder_asesor')
                ->where('vehiculos.0.custodia_actual.2.cantidad_llaves', 2)
            );

        // 7b. Fallback para expedientes históricos sin filas previas en custodia_documentos_vehiculos
        CustodiaDocumentoVehiculo::query()->where('id_vehiculo', 'PBC5501')->delete();

        $this->actingAs($administ)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehiculos.0.id_vehiculo', 'PBC5501')
                ->where('vehiculos.0.custodia_actual.0.estado', 'en_poder_asesor')
                ->where('vehiculos.0.custodia_actual.0.usuario_entrega', 'Carlos Vendedor')
                ->where('vehiculos.0.custodia_actual.0.usuario_recepcion', 'Carlos Vendedor')
                ->where('vehiculos.0.custodia_actual.1.estado', 'en_poder_asesor')
                ->where('vehiculos.0.custodia_actual.2.estado', 'en_poder_asesor')
                ->where('vehiculos.0.custodia_actual.2.cantidad_llaves', 2)
            );

        // 8. El Vendedor dispara la solicitud de entrega-recepción nativa hacia Administración y Administración la confirma
        $patioDestino = Patio::firstOrCreate(['nombre' => 'Patio Matriz']);

        $this->actingAs($vendedor)
            ->post(route('vehiculos.custodia.solicitar', $vehiculo), [
                'items' => ['matricula', 'rtv', 'llaves'],
                'usuario_recepcion_id' => $administ->id,
                'patio_destino_id' => $patioDestino->id_patio,
                'observacion' => 'Entrega física de documentos y 2 llaves a Administración',
                'es_autosolicitud' => false,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $custodiaMatriculaPendiente = CustodiaDocumentoVehiculo::query()
            ->where('id_vehiculo', 'PBC5501')
            ->where('item', 'matricula')
            ->orderByDesc('id_custodia')
            ->firstOrFail();
        $this->assertSame('pendiente_recepcion', $custodiaMatriculaPendiente->estado);
        $this->assertSame($vendedor->id, $custodiaMatriculaPendiente->usuario_entrega_id);
        $this->assertSame($administ->id, $custodiaMatriculaPendiente->usuario_recepcion_id);

        $this->actingAs($administ)
            ->patch(route('vehiculos.custodia.recibir', [$vehiculo, $custodiaMatriculaPendiente]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $custodiaMatriculaPendiente->refresh();
        $this->assertSame('recibido', $custodiaMatriculaPendiente->estado);
        $this->assertSame($patioDestino->id_patio, $custodiaMatriculaPendiente->patio_actual_id);

        // 9. Incluso después de pasar a 'recibido', el Vendedor puede volver a transferir la matrícula a otro patio/usuario
        $patioSecundario = Patio::firstOrCreate(['nombre' => 'Patio Sur']);

        $this->actingAs($vendedor)
            ->post(route('vehiculos.custodia.solicitar', $vehiculo), [
                'items' => ['matricula'],
                'usuario_recepcion_id' => $administ->id,
                'patio_destino_id' => $patioSecundario->id_patio,
                'observacion' => 'Segunda transferencia tras recepción previa',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $custodiaSegunda = CustodiaDocumentoVehiculo::query()
            ->where('id_vehiculo', 'PBC5501')
            ->where('item', 'matricula')
            ->orderByDesc('id_custodia')
            ->firstOrFail();
        $this->assertSame('pendiente_recepcion', $custodiaSegunda->estado);
        $this->assertSame($patioSecundario->id_patio, $custodiaSegunda->patio_destino_id);

        $mov = Movimientos_vehiculo::query()
            ->where('id_vehiculo', 'PBC5501')
            ->where('descripcion', 'like', '%Checklist de recepción (herramientas y estado general) completado por el Vendedor Carlos Vendedor%')
            ->first();
        $this->assertNotNull($mov);
    }

    public function test_empresa_no_requiere_checklist_de_recepcion_previo_a_comprobantes(): void
    {
        $disk = config('filesystems.default', 'local');
        Storage::fake($disk);
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        Storage::disk($disk)->put('validacion-documentos/emp5502.jpg', 'contenido');

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'EMP5502',
            'categoria_ingreso' => 'empresa',
            'forma_pago' => 'contado',
            'ruta_documento' => 'validacion-documentos/emp5502.jpg',
            'estado_revision' => 'pendiente_comprobante',
            'checklist_recepcion_completado' => false,
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'EMP5502'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => $this->datosIngresoBase('EMP5502'),
        ]);

        $this->actingAs($admin)
            ->post(route('validacion-documentos.pago.store', $validacion), [
                'forma_pago' => 'contado',
                'documento_comprobante' => UploadedFile::fake()->image('comp.jpg'),
                'monto' => 16000,
                'fecha_pago' => '2026-12-15',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();
    }
}

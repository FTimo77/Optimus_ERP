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
use App\Models\Proveedor;
use App\Models\SolicitudCompraAlistamiento;
use App\Models\Tipo_combustible;
use App\Models\TipoContrato;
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

class AlistamientoFlujoTest extends TestCase
{
    use RefreshDatabase;

    public function test_roles_and_access_control_for_conductor_and_alistamiento(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $vendedor = User::factory()->create();
        $vendedor->assignRole('Vendedor');

        $conductor = User::factory()->create();
        $conductor->assignRole('Conductor');

        $operadorAlistamiento = User::factory()->create();
        $operadorAlistamiento->assignRole('Alistamiento');

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $this->actingAs($vendedor)->get(route('conductor.index'))->assertForbidden();
        $this->actingAs($vendedor)->get(route('alistamiento.index'))->assertForbidden();
        $this->actingAs($operadorAlistamiento)->get(route('conductor.index'))->assertForbidden();
        $this->actingAs($conductor)->get(route('alistamiento.index'))->assertForbidden();

        $this->actingAs($conductor)
            ->get(route('conductor.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Conductor/Index')
                ->where('resumen.total', 0)
                ->has('checklistCatalogo', 6),
            );

        $this->actingAs($operadorAlistamiento)
            ->get(route('alistamiento.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Alistamiento/Index')
                ->where('resumen.total', 0)
                ->has('checklistCatalogo', 6),
            );

        $this->actingAs($admin)->get(route('conductor.index'))->assertOk();
        $this->actingAs($admin)->get(route('alistamiento.index'))->assertOk();
    }

    public function test_validacion_aprobada_entra_a_alistamiento_y_al_finalizar_pasa_a_disponible(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        config(['filesystems.default' => 'local']);

        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create(['name' => 'Admin Revisor']);
        $admin->assignRole('Administrador');

        $alistador = User::factory()->create(['name' => 'Carlos Alistamiento']);
        $alistador->assignRole('Alistamiento');

        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'TOYOTA']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'AUTOMOVIL']);
        $pais = Pais::firstOrCreate(['nombre' => 'JAPON']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'BLANCO']);
        $combustible = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $transmision = Transmision::firstOrCreate(['nombre' => 'Automática']);
        $patio = Patio::firstOrCreate(['nombre' => 'Matriz']);
        $tipoContrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => false, 'cantidad_documentos' => 0],
        );

        Storage::disk('local')->put('validacion-documentos/matricula_PBA1234.pdf', 'pdf-matricula');
        Storage::disk('local')->put('validacion-documentos/cuv_PBA1234.pdf', 'pdf-cuv');

        $validacion = ValidacionDocumento::create([
            'placa' => 'PBA1234',
            'categoria_ingreso' => 'particular',
            'id_tipo_contrato' => $tipoContrato->id_tipo_contrato,
            'estado_revision' => 'pendiente_comprobante',
            'ruta_documento' => 'validacion-documentos/matricula_PBA1234.pdf',
            'ruta_cuv' => 'validacion-documentos/cuv_PBA1234.pdf',
            'subido_por' => $admin->id,
            'revisado_por' => $admin->id,
            'revisado_en' => now(),
            'datos_documento' => ['placa' => 'PBA1234'],
            'datos_oficiales' => ['placa' => 'PBA1234'],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => [
                'id_vehiculo' => 'PBA1234',
                'id_marca' => $marca->id_marca,
                'id_clase' => $clase->id_clase,
                'id_pais' => $pais->id_pais,
                'id_color' => $color->id_color,
                'id_tipo_combustible' => $combustible->id_tipo_combustible,
                'id_transmision' => $transmision->id_transmision,
                'id_patio' => $patio->id_patio,
                'modelo' => 'COROLLA',
                'anio' => 2023,
                'motor' => 'MOT1234',
                'chasis' => 'CHS1234',
                'cilindraje' => '1800',
                'kilometraje' => 15000,
                'costo_adquisicion' => 18500,
                'precio_venta' => 22500,
            ],
        ]);

        $this->actingAs($admin)
            ->post(route('validacion-documentos.comprobante.store', $validacion), [
                'documento_comprobante' => UploadedFile::fake()->create('comprobante.pdf', 120, 'application/pdf'),
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $vehiculo = Vehiculo::with(['estado', 'alistamiento'])->findOrFail('PBA1234');
        $this->assertSame('En Alistamiento', $vehiculo->estado?->nombre);
        $this->assertSame('listo_para_retirar', $vehiculo->alistamiento?->estado);

        $this->actingAs($alistador)
            ->get(route('alistamiento.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Alistamiento/Index')
                ->where('resumen.total', 1)
                ->where('vehiculos.0.placa', 'PBA1234')
                ->where('alistamiento_pendientes_count', 1),
            );

        $this->actingAs($alistador)
            ->post(route('alistamiento.asignar-conductor', $vehiculo->alistamiento->id_alistamiento), [
                'ya_en_concesionario' => true,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAs($alistador)
            ->post(route('alistamiento.finalizar', $vehiculo), [
                'id_patio' => $patio->id_patio,
                'checklist' => [
                    'revision_mecanica' => true,
                    'carroceria_pintura' => true,
                    'limpieza_interior_exterior' => true,
                    'llantas_frenos' => true,
                    'sistema_electrico_luces' => true,
                    'niveles_fluidos' => true,
                ],
                'observaciones' => 'Unidad lista para exhibición y venta',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $vehiculoFinal = $vehiculo->fresh()->load(['estado', 'patio']);
        $this->assertSame('Disponible', $vehiculoFinal->estado?->nombre);
        $this->assertSame($patio->id_patio, $vehiculoFinal->id_patio);
    }

    public function test_flujo_completo_empresa_validacion_alistamiento_asigna_conductor_y_finaliza(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        config(['filesystems.default' => 'local']);

        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create(['name' => 'Admin Compras']);
        $admin->assignRole('Administrador');

        $administrativo = User::factory()->create(['name' => 'Sofía Administración']);
        $administrativo->assignRole('Administracion');

        $vendedor = User::factory()->create(['name' => 'Juan Vendedor']);
        $vendedor->assignRole('Vendedor');

        $conductorAsignado = User::factory()->create(['name' => 'Pedro Conductor']);
        $conductorAsignado->assignRole('Conductor');

        $otroConductor = User::factory()->create(['name' => 'Otro Conductor']);
        $otroConductor->assignRole('Conductor');

        $alistador = User::factory()->create(['name' => 'Carlos Alistamiento']);
        $alistador->assignRole('Alistamiento');

        $patioDestino = Patio::firstOrCreate(['nombre' => 'Patio Norte']);
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'CHEVROLET']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'CAMIONETA']);
        $pais = Pais::firstOrCreate(['nombre' => 'ECUADOR']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'GRIS']);
        $combustible = Tipo_combustible::firstOrCreate(['nombre' => 'Diésel']);
        $transmision = Transmision::firstOrCreate(['nombre' => 'Manual']);
        $proveedor = Proveedor::create([
            'nombre' => 'Flota Andina S.A.',
            'ruc_cedula' => '1790012345001',
            'tipo' => 'empresa',
            'ciudad' => 'Guayaquil',
        ]);

        // 1. Registrar ingreso Empresa -> va ÚNICAMENTE a Validación de Documentos (sin crear orden en Conductor/Alistamiento)
        $this->actingAs($admin)
            ->post(route('vehiculos.store'), [
                'categoria_ingreso' => 'empresa',
                'id_vehiculo' => 'GBA4567',
                'id_proveedor' => $proveedor->id_proveedor,
                'lugar_retiro' => 'Patio Guayaquil Norte',
                'id_marca' => $marca->id_marca,
                'id_clase' => $clase->id_clase,
                'id_pais' => $pais->id_pais,
                'id_color' => $color->id_color,
                'id_tipo_combustible' => $combustible->id_tipo_combustible,
                'id_transmision' => $transmision->id_transmision,
                'modelo' => 'D-MAX',
                'anio' => 2024,
                'motor' => 'MOT4567',
                'chasis' => 'CHS4567',
                'cilindraje' => '2500',
                'costo_adquisicion' => 28000,
            ])
            ->assertRedirect(route('vehiculos.create'))
            ->assertSessionHasNoErrors();

        $validacion = ValidacionDocumento::where('placa', 'GBA4567')->firstOrFail();
        $this->assertSame(1, AlistamientoVehiculo::where('estado', 'pendiente_validacion_documental')->count());

        // 2. Vendedor NO puede marcar "Listo para retirar" (403)
        $this->actingAs($vendedor)
            ->post(route('validacion-documentos.listo-para-retirar', $validacion))
            ->assertForbidden();

        // 2.5 Administración NO puede marcar "Listo para retirar" antes de aprobar y registrar pago
        $this->actingAs($administrativo)
            ->post(route('validacion-documentos.listo-para-retirar', $validacion))
            ->assertSessionHasErrors('listo_para_retirar');

        // 3. Una vez aprobado y con pago/comprobante registrado, Administración marca "Listo para retirar" (idempotente)
        $validacion->update([
            'estado_revision' => 'aprobada',
            'ruta_comprobante_pago' => 'validacion-documentos/pago_GBA4567.pdf',
        ]);

        $this->actingAs($administrativo)
            ->post(route('validacion-documentos.listo-para-retirar', $validacion))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAs($administrativo)
            ->post(route('validacion-documentos.listo-para-retirar', $validacion))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(1, AlistamientoVehiculo::count());
        $orden = AlistamientoVehiculo::where('validacion_documento_id', $validacion->id)->firstOrFail();
        $this->assertSame('listo_para_retirar', $orden->estado);
        $this->assertNull($orden->conductor_user_id);

        // 4. Alistamiento ve la unidad "Listo para retirar" y asigna al Conductor; Conductor aún no la ve antes de asignar
        $this->actingAs($conductorAsignado)
            ->get(route('conductor.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('resumen.total', 0));

        $this->actingAs($alistador)
            ->get(route('alistamiento.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('resumen.listos_retiro', 1)
                ->where('vehiculos.0.placa', 'GBA4567')
                ->has('usuariosConductor', 2),
            );

        $this->actingAs($alistador)
            ->post(route('alistamiento.asignar-conductor', $orden), [
                'conductor_user_id' => $conductorAsignado->id,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('pendiente_retiro', $orden->fresh()->estado);
        $this->assertSame($conductorAsignado->id, $orden->fresh()->conductor_user_id);

        // 5. Ahora el Conductor asignado SÍ la ve en /conductor; otro conductor no
        $this->actingAs($conductorAsignado)
            ->get(route('conductor.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('resumen.total', 1)
                ->where('ordenes.0.placa', 'GBA4567')
                ->where('ordenes.0.requiere_palancas', true),
            );

        $this->actingAs($otroConductor)
            ->get(route('conductor.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('resumen.total', 0));

        // 6. Conductor recoge, sube foto, reporta faltantes (alerta Compras) y entrega SIN documentos físicos -> Kardex
        $this->actingAs($conductorAsignado)
            ->post(route('conductor.recibir-y-entregar', $orden), [
                'fotos_recepcion' => [UploadedFile::fake()->image('danio.jpg', 600, 400)],
                'entregar_a_alistamiento' => 'true',
                'checklist_sencillo' => [
                    'gata' => 'faltante',
                    'llave_ruedas' => 'presente',
                    'palancas' => 'faltante',
                    'tapacubos' => 'no_aplica',
                    'estado_llanta_emergencia' => 'no_tiene',
                    'todo_electrico_ok' => 'false',
                    'fallos_electricos' => ['Batería'],
                ],
                'observaciones' => 'Entregado al área de Alistamiento',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // 3 solicitudes individuales creadas (Gata, Llanta de emergencia y Sistema Eléctrico; Palancas no aplica para Sedán)
        $this->assertSame(3, SolicitudCompraAlistamiento::where('id_alistamiento', $orden->id_alistamiento)->count());
        $this->assertSame(0, CustodiaDocumentoVehiculo::where('id_vehiculo', 'GBA4567')->count());
        $this->assertTrue(
            Movimientos_vehiculo::query()
                ->where('id_vehiculo', 'GBA4567')
                ->where('descripcion', 'like', '%Entregado sin matrícula física, sin RTV ni llaves físicas%')
                ->exists(),
        );

        // 7. Alistamiento exige patio destino y al finalizar pasa a Disponible
        $vehiculoGba = Vehiculo::findOrFail('GBA4567');
        $this->actingAs($alistador)
            ->post(route('alistamiento.finalizar', $vehiculoGba), [
                'checklist' => ['revision_mecanica' => true],
            ])
            ->assertSessionHasErrors('id_patio');

        $this->actingAs($alistador)
            ->post(route('alistamiento.finalizar', $vehiculoGba), [
                'id_patio' => $patioDestino->id_patio,
                'checklist' => ['revision_mecanica' => true],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $vehiculoGbaFinal = Vehiculo::with(['estado', 'patio'])->findOrFail('GBA4567');
        $this->assertSame('Disponible', $vehiculoGbaFinal->estado?->nombre);
        $this->assertSame($patioDestino->id_patio, $vehiculoGbaFinal->id_patio);
    }

    public function test_flujo_completo_nuevos_validacion_alistamiento_conductor_y_bloqueo_venta(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        config(['filesystems.default' => 'local']);

        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create(['name' => 'Admin Nuevos']);
        $admin->assignRole('Administrador');

        $administrativo = User::factory()->create(['name' => 'Sofía Administración']);
        $administrativo->assignRole('Administracion');

        $conductor = User::factory()->create(['name' => 'Marco Conductor']);
        $conductor->assignRole('Conductor');

        $alistador = User::factory()->create(['name' => 'Carlos Alistamiento']);
        $alistador->assignRole('Alistamiento');

        $vendedor = User::factory()->create(['name' => 'Luis Vendedor']);
        $vendedor->assignRole('Vendedor');

        $patioDefinitivo = Patio::firstOrCreate(['nombre' => 'Matriz']);
        $proveedorNuevo = Proveedor::firstOrCreate(
            ['nombre' => 'Importadora Kia Ecuador'],
            ['ruc' => '1798887776001'],
        );

        // 1. Registrar vehículo Nuevo -> va a Validación de Documentos (NO entra aún a vehiculos ni Conductor)
        $this->actingAs($admin)
            ->post(route('vehiculos.store'), [
                'categoria_ingreso' => 'nuevos',
                'id_vehiculo' => 'PNU7788',
                'id_proveedor' => $proveedorNuevo->id_proveedor,
                'marca_nombre' => 'KIA',
                'modelo' => 'SPORTAGE',
                'anio' => 2026,
                'color_nombre' => 'NEGRO',
                'lugar_retiro' => 'Bodega Importadora Quito',
            ])
            ->assertRedirect(route('vehiculos.create'))
            ->assertSessionHasNoErrors();

        $this->assertNull(Vehiculo::find('PNU7788'));
        $validacion = ValidacionDocumento::where('placa', 'PNU7788')->firstOrFail();
        $this->assertSame('pendiente', $validacion->estado_revision);
        $this->assertSame(1, AlistamientoVehiculo::where('estado', 'pendiente_validacion_documental')->count());

        // 2. Antes de aprobar y registrar pago, NO permite marcar "Listo para retirar"
        $this->actingAs($administrativo)
            ->post(route('validacion-documentos.listo-para-retirar', $validacion))
            ->assertSessionHasErrors('listo_para_retirar');

        // Una vez aprobado y con pago registrado, Administración marca "Listo para retirar" -> Alistamiento asigna Conductor
        $validacion->update([
            'estado_revision' => 'aprobada',
            'ruta_comprobante_pago' => 'validacion-documentos/pago_PNU7788.pdf',
        ]);

        $this->actingAs($administrativo)
            ->post(route('validacion-documentos.listo-para-retirar', $validacion))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $orden = AlistamientoVehiculo::where('validacion_documento_id', $validacion->id)->firstOrFail();
        $this->assertSame('listo_para_retirar', $orden->estado);

        $this->actingAs($alistador)
            ->post(route('alistamiento.asignar-conductor', $orden), [
                'conductor_user_id' => $conductor->id,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // 3. Conductor entrega marcando Matrícula y RTV (sin llaves) -> entra a En Alistamiento + solicitud selectiva
        $this->actingAs($conductor)
            ->post(route('conductor.recibir-y-entregar', $orden), [
                'entregar_a_alistamiento' => true,
                'checklist_documentacion' => [
                    'tiene_matricula' => true,
                    'tiene_rtv' => true,
                    'tiene_llaves' => false,
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $vehiculo = Vehiculo::with('estado')->findOrFail('PNU7788');
        $this->assertSame('En Alistamiento', $vehiculo->estado?->nombre);
        $itemsCustodia = CustodiaDocumentoVehiculo::where('id_vehiculo', 'PNU7788')
            ->where('estado', 'pendiente_recepcion')
            ->pluck('item')
            ->sort()
            ->values()
            ->all();
        $this->assertSame(['matricula', 'rtv'], $itemsCustodia);

        // Vendedor NO lo ve mientras esté En Alistamiento
        $this->actingAs($vendedor)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('vehiculos', 0));

        // 4. Alistamiento asigna patio definitivo -> Disponible y habilitado para venta (Validación ya aprobada)
        $vehiculo->update(['precio_venta' => 30000, 'precio_final' => 29000]);
        $this->actingAs($alistador)
            ->post(route('alistamiento.finalizar', $vehiculo), [
                'id_patio' => $patioDefinitivo->id_patio,
                'checklist' => ['revision_mecanica' => true],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAs($vendedor)
            ->post(route('mis-ventas.iniciar', $vehiculo))
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }
}

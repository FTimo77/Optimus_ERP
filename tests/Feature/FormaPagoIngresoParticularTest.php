<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Proveedor;
use App\Models\Servicio;
use App\Models\Tipo_combustible;
use App\Models\TipoContrato;
use App\Models\TipoVehiculo;
use App\Models\Transmision;
use App\Models\User;
use App\Models\ValidacionDocumento;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class FormaPagoIngresoParticularTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function basePayload(string $placa, string $categoria): array
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'TOYOTA']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'AUTOMOVIL']);
        $pais = Pais::firstOrCreate(['nombre' => 'JAPON']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'BLANCO']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'GASOLINA']);
        $trans = Transmision::firstOrCreate(['nombre' => 'MANUAL']);
        $tipoVeh = TipoVehiculo::firstOrCreate(['nombre' => 'SEDAN']);
        $serv = Servicio::firstOrCreate(['nombre' => 'PARTICULAR']);
        $patio = Patio::firstOrCreate(['nombre' => 'Patio Matriz']);
        $contrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );
        Estado_vehiculo::firstOrCreate(['nombre' => 'Creado']);

        return [
            'categoria_ingreso' => $categoria,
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
            'modelo' => 'COROLLA',
            'anio' => 2022,
            'chasis' => "CHS{$placa}",
            'motor' => "MTR{$placa}",
            'cilindraje' => '1800',
            'kilometraje' => 25000,
            'costo_adquisicion' => 18500,
            'precio_venta' => 21500,
            'ultima_fecha_revision' => '15-06-2026 10:00:00',
            'lugar_revision' => 'QUITO',
        ];
    }

    public function test_particular_ingreso_requiere_forma_de_pago_y_la_guarda_en_validacion(): void
    {
        $disk = config('filesystems.default', 'local');
        Storage::fake($disk);
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        Storage::disk($disk)->put('validacion-documentos/test.jpg', 'contenido');

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'PBC1234',
            'categoria_ingreso' => 'particular',
            'ruta_documento' => 'validacion-documentos/test.jpg',
            'estado_revision' => 'borrador',
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'PBC1234'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
        ]);

        // Sin forma_pago debe fallar validación para Particular
        $payloadSinFormaPago = array_merge(
            $this->basePayload('PBC1234', 'particular'),
            ['validacion_id' => $validacion->id],
        );

        $this->actingAs($admin)
            ->post(route('vehiculos.store'), $payloadSinFormaPago)
            ->assertSessionHasErrors('forma_pago');

        // Con forma_pago = cuotas_contado debe pasar a pendiente y guardarla
        $payloadConFormaPago = array_merge($payloadSinFormaPago, [
            'forma_pago' => 'cuotas_contado',
        ]);

        $this->actingAs($admin)
            ->post(route('vehiculos.store'), $payloadConFormaPago)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('vehiculos.create'));

        $validacion->refresh();
        $this->assertSame('pendiente', $validacion->estado_revision);
        $this->assertSame('cuotas_contado', $validacion->forma_pago);
        $this->assertSame('cuotas_contado', $validacion->datos_ingreso['forma_pago'] ?? null);
    }

    public function test_empresa_ingreso_no_requiere_forma_de_pago(): void
    {
        $disk = config('filesystems.default', 'local');
        Storage::fake($disk);
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        Storage::disk($disk)->put('validacion-documentos/emp.jpg', 'contenido');

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'EMP5678',
            'categoria_ingreso' => 'empresa',
            'ruta_documento' => 'validacion-documentos/emp.jpg',
            'estado_revision' => 'borrador',
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'EMP5678'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
        ]);

        $proveedor = Proveedor::query()->create([
            'nombre' => 'Empresa Demo SA',
            'ruc_cedula' => '1790011223001',
            'telefono' => '0999999999',
        ]);

        $payload = array_merge(
            $this->basePayload('EMP5678', 'empresa'),
            [
                'validacion_id' => $validacion->id,
                'id_proveedor' => $proveedor->id_proveedor,
                'lugar_retiro' => 'Agencia Norte',
            ],
        );

        $this->actingAs($admin)
            ->post(route('vehiculos.store'), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('vehiculos.create'));

        $validacion->refresh();
        $this->assertSame('pendiente', $validacion->estado_revision);
        $this->assertNull($validacion->forma_pago);
    }

    public function test_empresa_ingreso_directo_a_revision_sin_forma_de_pago_guarda_null(): void
    {
        $disk = config('filesystems.default', 'local');
        Storage::fake($disk);
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $proveedor = Proveedor::query()->create([
            'nombre' => 'Flota Corporativa SA',
            'ruc_cedula' => '1790011224001',
            'telefono' => '0999999998',
        ]);

        $payload = array_merge(
            $this->basePayload('EMP8899', 'empresa'),
            [
                'id_proveedor' => $proveedor->id_proveedor,
                'lugar_retiro' => 'Agencia Sur',
            ],
        );

        $this->actingAs($admin)
            ->post(route('vehiculos.store'), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('vehiculos.create'));

        $validacion = ValidacionDocumento::query()->where('placa', 'EMP8899')->firstOrFail();
        $this->assertSame('empresa', $validacion->categoria_ingreso);
        $this->assertSame('pendiente', $validacion->estado_revision);
        $this->assertNull($validacion->forma_pago);
        $this->assertNull($validacion->datos_ingreso['forma_pago'] ?? null);
    }

    public function test_validacion_documentos_precarga_forma_pago_y_acepta_cuotas_contado(): void
    {
        $disk = config('filesystems.default', 'local');
        Storage::fake($disk);
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        Storage::disk($disk)->put('validacion-documentos/pbc.jpg', 'contenido');

        $validacion = ValidacionDocumento::query()->create([
            'placa' => 'PBC9012',
            'categoria_ingreso' => 'particular',
            'forma_pago' => 'cuotas_contado',
            'ruta_documento' => 'validacion-documentos/pbc.jpg',
            'estado_revision' => 'pendiente_comprobante',
            'subido_por' => $admin->id,
            'datos_documento' => ['placa' => 'PBC9012'],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
            'datos_ingreso' => $this->basePayload('PBC9012', 'particular') + ['forma_pago' => 'cuotas_contado'],
        ]);

        // Show debe exponer la forma_pago precargada
        $this->actingAs($admin)
            ->get(route('validacion-documentos.show', $validacion))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ValidacionDocumentos/Show')
                ->where('validacion.forma_pago', 'cuotas_contado')
            );

        // Registrar forma de pago aceptando 'cuotas_contado'
        $comprobante = UploadedFile::fake()->image('comprobante.jpg');

        $this->actingAs($admin)
            ->post(route('validacion-documentos.pago.store', $validacion), [
                'forma_pago' => 'cuotas_contado',
                'cuotas' => [
                    [
                        'comprobante' => $comprobante,
                        'monto' => 18500,
                        'fecha_pago' => '2026-12-14',
                        'nombre_pagador' => 'Juan Perez',
                        'numero_comprobante' => 'COMP-001',
                    ],
                ],
            ])
            ->assertSessionHasNoErrors();

        $validacion->refresh();
        $this->assertSame('cuotas', $validacion->forma_pago);
    }
}

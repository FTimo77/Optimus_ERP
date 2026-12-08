<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\User;
use App\Models\ValidacionDocumento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ValidacionListoParaRetirarManualTest extends TestCase
{
    use RefreshDatabase;

    public function test_flujo_completo_ingreso_informativo_en_alistamiento_y_desbloqueo_solo_al_confirmar_listo_para_retirar(): void
    {
        Storage::fake(config('filesystems.default', 'r2'));

        $rolAdmin = Role::firstOrCreate(['name' => 'Administrador']);
        $rolConductor = Role::firstOrCreate(['name' => 'Conductor']);

        $admin = User::factory()->create(['name' => 'Admin Prueba']);
        $admin->assignRole($rolAdmin);

        $conductor = User::factory()->create(['name' => 'Conductor Prueba']);
        $conductor->assignRole($rolConductor);

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Chevrolet', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Automóvil', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Ecuador', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Gris', 'created_at' => now(), 'updated_at' => now()]);
        $idCombustible = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTransmision = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);
        $idProveedor = DB::table('proveedores')->insertGetId(['nombre' => 'Proveedor Norte SA', 'created_at' => now(), 'updated_at' => now()]);

        // 1. Ingreso de vehículo categoría Empresa -> crea registro informativo temprano en Alistamiento
        $this->actingAs($admin)
            ->post(route('vehiculos.store'), [
                'categoria_ingreso' => 'empresa',
                'id_vehiculo' => 'PBA4321',
                'id_marca' => $idMarca,
                'id_clase' => $idClase,
                'id_pais' => $idPais,
                'id_color' => $idColor,
                'id_tipo_combustible' => $idCombustible,
                'id_transmision' => $idTransmision,
                'id_proveedor' => $idProveedor,
                'lugar_retiro' => 'Patio Proveedor Norte',
                'modelo' => 'Onix',
                'anio' => 2023,
                'motor' => 'MTR432100',
                'chasis' => 'CHS432100',
                'cilindraje' => '1200',
                'costo_adquisicion' => 14500,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $validacion = ValidacionDocumento::query()->where('placa', 'PBA4321')->firstOrFail();
        $orden = AlistamientoVehiculo::query()->where('validacion_documento_id', $validacion->id)->first();

        $this->assertNotNull($orden);
        $this->assertSame('pendiente_validacion_documental', $orden->estado);
        $this->assertSame(1, AlistamientoVehiculo::query()->where('validacion_documento_id', $validacion->id)->count());

        // 2. Aparece en Alistamiento/Index como solo lectura y bloquea asignación de conductor (409)
        $this->actingAs($admin)
            ->get(route('alistamiento.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Alistamiento/Index')
                ->where('resumen.pendientes_validacion', 1)
                ->where('vehiculos.0.placa', 'PBA4321')
                ->where('vehiculos.0.estado_alistamiento', 'pendiente_validacion_documental')
            );

        $this->actingAs($admin)
            ->post(route('alistamiento.asignar-conductor', $orden->id_alistamiento), [
                'conductor_user_id' => $conductor->id,
            ])
            ->assertStatus(409);

        // 3. Aprobar y registrar pago de contado -> sigue bloqueado en pendiente_validacion_documental (sin duplicar orden)
        $validacion->update(['estado_revision' => 'pendiente_comprobante']);

        $this->actingAs($admin)
            ->post(route('validacion-documentos.pago.store', $validacion), [
                'forma_pago' => 'contado',
                'documento_comprobante' => UploadedFile::fake()->create('comprobante.pdf', 120, 'application/pdf'),
                'fecha_pago' => '2026-12-07',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $validacion->refresh();
        $orden->refresh();

        $this->assertSame('aprobada', $validacion->estado_revision);
        $this->assertSame('pendiente_validacion_documental', $orden->estado);
        $this->assertSame('PBA4321', $orden->id_vehiculo);
        $this->assertSame(1, AlistamientoVehiculo::query()->where('validacion_documento_id', $validacion->id)->count());

        $this->actingAs($admin)
            ->get(route('validacion-documentos.show', $validacion))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ValidacionDocumentos/Show')
                ->where('validacion.estado_revision', 'aprobada')
                ->where('validacion.listo_para_retirar_enviado', false)
                ->where('validacion.listo_retiro_confirmado_por', null)
            );

        // 4. Confirmación manual "Confirmar Listo para Retirar" -> actualiza el mismo registro a listo_para_retirar y desbloquea
        $this->actingAs($admin)
            ->post(route('validacion-documentos.listo-para-retirar', $validacion))
            ->assertRedirect()
            ->assertSessionHas('success');

        $validacion->refresh();
        $orden->refresh();

        $this->assertSame($admin->id, $validacion->listo_retiro_confirmado_por);
        $this->assertNotNull($validacion->listo_retiro_confirmado_en);
        $this->assertSame('listo_para_retirar', $orden->estado);
        $this->assertSame(1, AlistamientoVehiculo::query()->where('validacion_documento_id', $validacion->id)->count());

        // Ahora sí permite asignar conductor desde Alistamiento
        $this->actingAs($admin)
            ->post(route('alistamiento.asignar-conductor', $orden->id_alistamiento), [
                'conductor_user_id' => $conductor->id,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $orden->refresh();
        $this->assertSame('pendiente_retiro', $orden->estado);
        $this->assertSame($conductor->id, $orden->conductor_user_id);

        // El vehículo sigue visible en el dashboard de Alistamiento como "Pendiente de retirar" con el Conductor asignado
        $this->actingAs($admin)
            ->get(route('alistamiento.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Alistamiento/Index')
                ->where('resumen.pendientes_retiro', 1)
                ->where('vehiculos.0.placa', 'PBA4321')
                ->where('vehiculos.0.estado_alistamiento', 'pendiente_retiro')
                ->where('vehiculos.0.conductor_nombre', 'Conductor Prueba')
                ->where('vehiculos.0.lugar_retiro', 'Patio Proveedor Norte')
            );
    }
}

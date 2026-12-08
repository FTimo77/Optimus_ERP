<?php

namespace Tests\Feature;

use App\Models\AlistamientoVehiculo;
use App\Models\User;
use App\Models\ValidacionDocumento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AlistamientoPrioridadRetiroTest extends TestCase
{
    use RefreshDatabase;

    public function test_asignar_conductor_con_prioridad_y_ordenar_alta_media_baja_en_modulo_conductor(): void
    {
        $rolAdmin = Role::firstOrCreate(['name' => 'Administrador']);
        $rolConductor = Role::firstOrCreate(['name' => 'Conductor']);

        $admin = User::factory()->create(['name' => 'Admin']);
        $admin->assignRole($rolAdmin);

        $conductor = User::factory()->create(['name' => 'Conductor Uno']);
        $conductor->assignRole($rolConductor);

        $crearOrden = function (string $placa, int $minutosAtras) use ($admin): AlistamientoVehiculo {
            $validacion = ValidacionDocumento::create([
                'placa' => $placa,
                'categoria_ingreso' => 'empresa',
                'lugar_retiro' => "Patio {$placa}",
                'estado_revision' => 'aprobada',
                'subido_por' => $admin->id,
                'datos_documento' => [],
                'datos_oficiales' => [],
                'comparacion' => [],
                'resumen_auditoria' => [],
            ]);

            $orden = AlistamientoVehiculo::create([
                'validacion_documento_id' => $validacion->id,
                'placa_referencia' => $placa,
                'lugar_retiro' => "Patio {$placa}",
                'estado' => 'listo_para_retirar',
                'fecha_inicio' => now()->subMinutes($minutosAtras),
            ]);

            $orden->forceFill([
                'created_at' => now()->subMinutes($minutosAtras),
            ])->saveQuietly();

            return $orden;
        };

        $ordenBaja = $crearOrden('PBA1111', 30);
        $ordenAltaNueva = $crearOrden('PBA2222', 5);
        $ordenMedia = $crearOrden('PBA3333', 20);
        $ordenAltaAntigua = $crearOrden('PBA4444', 40);

        // Asignar en orden mezclado: Baja, Alta (nueva), Media, Alta (antigua)
        foreach ([
            [$ordenBaja, 'baja'],
            [$ordenAltaNueva, 'alta'],
            [$ordenMedia, 'media'],
            [$ordenAltaAntigua, 'alta'],
        ] as [$orden, $prioridad]) {
            $this->actingAs($admin)
                ->post(route('alistamiento.asignar-conductor', $orden->id_alistamiento), [
                    'conductor_user_id' => $conductor->id,
                    'prioridad' => $prioridad,
                ])
                ->assertRedirect()
                ->assertSessionHas('success');
        }

        // Verificar en módulo Conductor: estrictamente Alta (antigua) -> Alta (nueva) -> Media -> Baja
        $this->actingAs($conductor)
            ->get(route('conductor.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Conductor/Index')
                ->has('ordenes', 4)
                ->where('ordenes.0.placa', 'PBA4444')
                ->where('ordenes.0.prioridad', 'alta')
                ->where('ordenes.1.placa', 'PBA2222')
                ->where('ordenes.1.prioridad', 'alta')
                ->where('ordenes.2.placa', 'PBA3333')
                ->where('ordenes.2.prioridad', 'media')
                ->where('ordenes.3.placa', 'PBA1111')
                ->where('ordenes.3.prioridad', 'baja')
            );
    }
}

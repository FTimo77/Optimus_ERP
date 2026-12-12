<?php

namespace Tests\Feature;

use App\Models\BodegaElemento;
use App\Models\BodegaKardex;
use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\CustodiaHerramientaVehiculo;
use App\Models\Documentos_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Tipo_combustible;
use App\Models\TipoContrato;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class JefePatioYHerramientasInventarioTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculo(string $placa, string $estadoNombre = 'Disponible'): Vehiculo
    {
        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'Hyundai']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']);
        $pais = Pais::firstOrCreate(['nombre' => 'Corea']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'Negro']);
        $comb = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $trans = Transmision::firstOrCreate(['nombre' => 'Automática']);
        $patio = Patio::firstOrCreate(['nombre' => 'Patio Norte']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => $estadoNombre]);

        return Vehiculo::query()->create([
            'id_vehiculo' => $placa,
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $comb->id_tipo_combustible,
            'id_transmision' => $trans->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'modelo' => 'Tucson',
            'anio' => 2023,
            'motor' => 'MOT'.$placa,
            'chasis' => 'CHA'.$placa,
            'cilindraje' => 2000,
            'kilometraje' => 18000,
            'costo_adquisicion' => 21000,
            'precio_venta' => 25500,
        ]);
    }

    public function test_diferenciacion_de_permisos_entre_jefe_de_patio_y_vendedor(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $jefePatio = User::factory()->create();
        $jefePatio->assignRole('Jefe de Patio');

        $vendedor = User::factory()->create();
        $vendedor->assignRole('Vendedor');

        $this->crearVehiculo('PBA3001', 'Disponible');
        $this->crearVehiculo('PBA3002', 'En Alistamiento');

        // Jefe de Patio: ve ambos vehículos, gestiona patio y transferencias, pero no ve costos confidenciales
        $this->actingAs($jefePatio)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Vehiculos/Inventario')
                ->where('usuarioActual.es_jefe_patio', true)
                ->where('usuarioActual.es_solo_vendedor', false)
                ->where('usuarioActual.puede_transferir_patio', true)
                ->where('usuarioActual.puede_gestionar_patio', true)
                ->where('usuarioActual.puede_ver_datos_financieros', false)
                ->has('vehiculos', 2)
            );

        // Vendedor: solo ve el Disponible, sin transferencia de patio ni gestión de entregas
        $this->actingAs($vendedor)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Vehiculos/Inventario')
                ->where('usuarioActual.es_solo_vendedor', true)
                ->where('usuarioActual.puede_transferir_patio', false)
                ->where('usuarioActual.puede_gestionar_patio', false)
                ->has('vehiculos', 1)
            );
    }

    public function test_entrega_recepcion_de_herramientas_desde_bodega_a_patio_con_kardex(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $jefePatio = User::factory()->create();
        $jefePatio->assignRole('Jefe de Patio');

        $vendedor = User::factory()->create();
        $vendedor->assignRole('Vendedor');

        $vehiculo = $this->crearVehiculo('PBA4001', 'Disponible');

        $gata = BodegaElemento::query()->create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'nombre' => 'Gata',
            'categoria' => 'Herramienta Vehicular',
            'cantidad' => 1,
            'estado_fisico' => 'Bueno',
            'ubicacion_bodega' => 'Estante A-2',
            'ubicacion_actual' => 'En Bodega',
            'en_custodia' => true,
        ]);

        $llave = BodegaElemento::query()->create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'nombre' => 'Llave de ruedas',
            'categoria' => 'Herramienta Vehicular',
            'cantidad' => 1,
            'estado_fisico' => 'Regular',
            'ubicacion_bodega' => 'Estante A-2',
            'ubicacion_actual' => 'En Bodega',
            'en_custodia' => true,
        ]);

        // Vendedor no puede solicitar entrega de herramientas
        $this->actingAs($vendedor)
            ->post(route('vehiculos.herramientas.solicitar', $vehiculo->id_vehiculo), [
                'elementos_ids' => [$gata->id],
            ])
            ->assertForbidden();

        // Inventario muestra las 2 herramientas de Bodega vinculadas a la placa
        $this->actingAs($jefePatio)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehiculos.0.herramientas_bodega.estado_resumen', 'sin_solicitar')
                ->where('vehiculos.0.herramientas_bodega.total_elementos', 2)
                ->where('vehiculos.0.herramientas_bodega.en_bodega_count', 2)
            );

        // 1) Jefe de Patio solicita Entrega-Recepción de Herramientas
        $this->actingAs($jefePatio)
            ->post(route('vehiculos.herramientas.solicitar', $vehiculo->id_vehiculo), [
                'elementos_ids' => [$gata->id, $llave->id],
                'usuario_recepcion_id' => $jefePatio->id,
                'patio_destino_id' => $vehiculo->id_patio,
                'observacion' => 'Solicitado para exhibición en patio',
            ])
            ->assertRedirect();

        $custodia = CustodiaHerramientaVehiculo::query()
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->firstOrFail();

        $this->assertSame('pendiente_recepcion', $custodia->estado);

        // 2) Jefe de Patio confirma recepción física con checklist individual
        $this->actingAs($jefePatio)
            ->patch(route('vehiculos.herramientas.recibir', [$vehiculo->id_vehiculo, $custodia->id]), [
                'elementos_recibidos_ids' => [$gata->id, $llave->id],
                'observacion_recepcion' => 'Recibido completo en cajuela',
            ])
            ->assertRedirect();

        $this->assertSame('recibido', $custodia->fresh()->estado);
        $this->assertFalse($gata->fresh()->en_custodia);
        $this->assertSame('En Vehículo / Patio', $gata->fresh()->ubicacion_actual);
        $this->assertFalse($llave->fresh()->en_custodia);
        $this->assertSame('En Vehículo / Patio', $llave->fresh()->ubicacion_actual);

        // Se asentó en bodega_kardex (2 salidas) y en movimientos_vehiculos (solicitud + recepción)
        $this->assertSame(
            2,
            BodegaKardex::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->where('tipo_movimiento', 'Asignación a Vehículo / Despacho')
                ->count(),
        );
        $this->assertGreaterThanOrEqual(
            2,
            Movimientos_vehiculo::query()->where('id_vehiculo', $vehiculo->id_vehiculo)->count(),
        );
    }

    public function test_custodia_rechaza_contrato_legalizado_y_expone_control_de_firmas_desde_validacion(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('Administrador');

        $tipoContrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        $vehiculo = $this->crearVehiculo('PBA5001', 'Disponible');
        $vehiculo->update(['id_tipo_contrato' => $tipoContrato->id_tipo_contrato]);

        Documentos_vehiculo::query()->create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'firma_nosotros' => true,
            'firma_proveedor' => false,
            'contrato_en_oficina' => false,
        ]);

        // 1) Contrato legalizado ya no es aceptado en custodia
        $this->actingAs($admin)
            ->post(route('vehiculos.custodia.solicitar', $vehiculo->id_vehiculo), [
                'items' => ['contrato_legalizado'],
                'patio_destino_id' => $vehiculo->id_patio,
            ])
            ->assertSessionHasErrors(['items.0']);

        // 2) Inventario expone solo matricula, rtv, llaves en custodia_actual y control_firmas_contrato en solo lectura
        $this->actingAs($admin)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('vehiculos.0.custodia_actual', function ($custodia): bool {
                    $claves = collect($custodia)->pluck('item')->all();

                    return $claves === ['matricula', 'rtv', 'llaves'];
                })
                ->where('vehiculos.0.control_firmas_contrato.requiere_contrato_fisico', true)
                ->where('vehiculos.0.control_firmas_contrato.firma_nosotros', true)
                ->where('vehiculos.0.control_firmas_contrato.firma_proveedor', false)
                ->where('vehiculos.0.control_firmas_contrato.contrato_en_oficina', false)
                ->where('vehiculos.0.control_firmas_contrato.completo', false)
                ->where('vehiculos.0.control_firmas_contrato.faltantes', ['Firma del proveedor', 'Posesión en oficina'])
            );
    }
}

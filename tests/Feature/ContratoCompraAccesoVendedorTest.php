<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Cliente;
use App\Models\Color_vehiculo;
use App\Models\Documentos_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Metodo_pago;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Tipo_combustible;
use App\Models\TipoContrato;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ContratoCompraAccesoVendedorTest extends TestCase
{
    use RefreshDatabase;

    private function crearVehiculoConContrato(): Vehiculo
    {
        config()->set('filesystems.default', 'local');
        Storage::fake('local');

        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'TOYOTA']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']);
        $pais = Pais::firstOrCreate(['nombre' => 'JAPON']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'NEGRO']);
        $combustible = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $transmision = Transmision::firstOrCreate(['nombre' => 'Automática']);
        $patio = Patio::firstOrCreate(['nombre' => 'Matriz']);
        $estado = Estado_vehiculo::firstOrCreate(['nombre' => 'En Inventario']);
        $tipoContrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => 'PBA3322',
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $combustible->id_tipo_combustible,
            'id_transmision' => $transmision->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estado->id_estado,
            'id_tipo_contrato' => $tipoContrato->id_tipo_contrato,
            'modelo' => 'COROLLA',
            'anio' => 2024,
            'motor' => 'MOT3322',
            'chasis' => 'CHS3322',
            'cilindraje' => 1800,
            'kilometraje' => 12000,
            'costo_adquisicion' => 18000,
            'precio_venta' => 23000,
        ]);

        $ruta = 'documentos/contratos/PBA3322/contrato-1.pdf';
        Storage::disk('local')->put($ruta, '%PDF-1.4 contenido contrato de prueba');

        Documentos_vehiculo::create([
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'id_tipo_contrato' => $tipoContrato->id_tipo_contrato,
            'ruta_contrato' => $ruta,
        ]);

        return $vehiculo;
    }

    public function test_vendedor_cannot_see_or_download_purchase_contract_in_inventario_but_can_in_mis_ventas(): void
    {
        $vehiculo = $this->crearVehiculoConContrato();

        $rolVendedor = Role::firstOrCreate(['name' => 'Vendedor']);
        $rolAdmin = Role::firstOrCreate(['name' => 'Administrador']);

        $vendedor = User::factory()->create(['name' => 'Luis Vendedor']);
        $vendedor->assignRole($rolVendedor);

        $otroVendedor = User::factory()->create(['name' => 'Otro Vendedor']);
        $otroVendedor->assignRole($rolVendedor);

        $admin = User::factory()->create(['name' => 'Admin']);
        $admin->assignRole($rolAdmin);

        // 1. En Inventario: Vendedor NO recibe contrato_archivo_url ni contrato en expediente_documental
        $this->actingAs($vendedor)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Vehiculos/Inventario')
                ->where('vehiculos.0.contrato_archivo_url', null)
                ->where('vehiculos.0.documentos_expediente', []),
            );

        // 2. En Inventario: Vendedor recibe 403 al intentar descargar por URL directa
        $this->actingAs($vendedor)
            ->get(route('vehiculos.contrato.descargar', $vehiculo))
            ->assertForbidden();

        $this->actingAs($vendedor)
            ->get(route('vehiculos.documentos.descargar', [$vehiculo, 'contrato']))
            ->assertForbidden();

        // 3. En Inventario: Administrador SÍ puede descargar
        $this->actingAs($admin)
            ->get(route('vehiculos.contrato.descargar', $vehiculo))
            ->assertOk();

        // 4. En Mis Ventas: el Vendedor asignado SÍ ve el botón y puede descargar el contrato de compra
        $metodo = Metodo_pago::firstOrCreate(['nombre' => 'Transferencia']);
        $cliente = Cliente::create([
            'cedula' => '1712345678',
            'nombre' => 'Juan',
            'apellido' => 'Comprador',
            'telefono' => '0991112223',
        ]);

        $venta = Venta::create([
            'id_cliente' => $cliente->id_cliente,
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'id_user' => $vendedor->id,
            'id_metodo_pago' => $metodo->id_metodo_pago,
            'fecha_venta' => now()->format('Y-m-d'),
            'precio_base' => 23000,
            'precio_venta' => 23000,
            'estado' => 'en_proceso',
        ]);

        $this->actingAs($vendedor)
            ->get(route('mis-ventas.show', $venta))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('MisVentas/Show')
                ->where('venta.contrato_compra_url', route('mis-ventas.contrato-compra', [$venta->id_venta, 'numero' => 1])),
            );

        $this->actingAs($vendedor)
            ->get(route('mis-ventas.contrato-compra', $venta))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // 5. Otro vendedor NO asignado a la venta recibe 403
        $this->actingAs($otroVendedor)
            ->get(route('mis-ventas.contrato-compra', $venta))
            ->assertForbidden();
    }
}

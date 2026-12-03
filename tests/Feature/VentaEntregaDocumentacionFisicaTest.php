<?php

namespace Tests\Feature;

use App\Models\Clase_Vehiculo;
use App\Models\Cliente;
use App\Models\Color_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Metodo_pago;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Patio;
use App\Models\Tipo_combustible;
use App\Models\Transmision;
use App\Models\User;
use App\Models\Vehiculo;
use App\Models\Venta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class VentaEntregaDocumentacionFisicaTest extends TestCase
{
    use RefreshDatabase;

    private function crearEscenarioVenta(string $placa, string $formaPago): array
    {
        $rolVendedor = Role::firstOrCreate(['name' => 'Vendedor']);
        $rolAdmin = Role::firstOrCreate(['name' => 'Administrativo']);

        $vendedor = User::factory()->create(['name' => 'Pedro Vendedor']);
        $vendedor->assignRole($rolVendedor);

        $administrativo = User::factory()->create(['name' => 'Sofía Administración']);
        $administrativo->assignRole($rolAdmin);

        $marca = Marca_vehiculo::firstOrCreate(['nombre' => 'HYUNDAI']);
        $clase = Clase_Vehiculo::firstOrCreate(['nombre' => 'SUV']);
        $pais = Pais::firstOrCreate(['nombre' => 'COREA']);
        $color = Color_vehiculo::firstOrCreate(['nombre' => 'PLATA']);
        $combustible = Tipo_combustible::firstOrCreate(['nombre' => 'Gasolina']);
        $transmision = Transmision::firstOrCreate(['nombre' => 'Automática']);
        $patio = Patio::firstOrCreate(['nombre' => 'Matriz']);
        $estadoPendienteDoc = Estado_vehiculo::firstOrCreate(['nombre' => 'Pendiente entrega documentación física']);
        $metodo = Metodo_pago::firstOrCreate(['nombre' => 'Transferencia']);

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => $placa,
            'id_marca' => $marca->id_marca,
            'id_clase' => $clase->id_clase,
            'id_pais' => $pais->id_pais,
            'id_color' => $color->id_color,
            'id_tipo_combustible' => $combustible->id_tipo_combustible,
            'id_transmision' => $transmision->id_transmision,
            'id_patio' => $patio->id_patio,
            'id_estado' => $estadoPendienteDoc->id_estado,
            'modelo' => 'TUCSON',
            'anio' => 2024,
            'motor' => 'MOT'.$placa,
            'chasis' => 'CHS'.$placa,
            'cilindraje' => 2000,
            'kilometraje' => 8000,
            'costo_adquisicion' => 22000,
            'precio_venta' => 27000,
        ]);

        $cliente = Cliente::create([
            'cedula' => '17'.substr(preg_replace('/\D/', '', $placa).'99999999', 0, 8),
            'nombre' => 'María',
            'apellido' => 'Compradora',
            'telefono' => '0998877665',
        ]);

        $venta = Venta::create([
            'id_cliente' => $cliente->id_cliente,
            'id_vehiculo' => $vehiculo->id_vehiculo,
            'id_user' => $vendedor->id,
            'id_metodo_pago' => $metodo->id_metodo_pago,
            'fecha_venta' => now()->format('Y-m-d'),
            'precio_base' => 27000,
            'precio_acordado' => 27000,
            'precio_venta' => 27000,
            'forma_pago' => $formaPago,
            'ruta_constancia_generada' => "documentos/contratos/ventas/constancia_{$placa}.docx",
            'estado' => 'pendiente_documentacion_fisica',
        ]);

        return [$vendedor, $administrativo, $vehiculo, $venta];
    }

    public function test_contado_vendedor_sends_4_docs_and_administrativo_confirms_receipt_to_vendido(): void
    {
        [$vendedor, $administrativo, $vehiculo, $venta] = $this->crearEscenarioVenta('PBA8811', 'contado');

        // 1. Vista MisVentas/Show para vendedor muestra estado intermedio
        $this->actingAs($vendedor)
            ->get(route('mis-ventas.show', $venta))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('MisVentas/Show')
                ->where('venta.estado', 'pendiente_documentacion_fisica')
                ->where('venta.cliente_nombre', 'María Compradora')
                ->has('usuarios'),
            );

        // 2. Vendedor envía los 4 documentos de Contado (NO pasa a Vendido aún)
        $docsContado = ['constancia_venta', 'uafe', 'acta_entrega', 'contrato_compra_venta'];

        $this->actingAs($vendedor)
            ->post(route('mis-ventas.entrega-documentacion-fisica', $venta), [
                'items' => $docsContado,
                'observaciones' => 'Carpeta completa de contado entregada en matriz',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $venta->refresh();
        $vehiculo->refresh()->load('estado');
        $this->assertSame('pendiente_documentacion_fisica', $venta->estado);
        $this->assertSame('Pendiente entrega documentación física', $vehiculo->estado?->nombre);
        $this->assertSame('enviado_vendedor', $venta->entrega_documentacion_fisica['estado'] ?? null);

        // 3. Vendedor NO puede confirmar recepción administrativa (403)
        $this->actingAs($vendedor)
            ->post(route('vehiculos.recepcion-documentacion-venta.store', $vehiculo), [
                'items_recibidos' => $docsContado,
            ])
            ->assertForbidden();

        // 4. Administrativo ve el módulo con 4 documentos en Inventario
        $this->actingAs($administrativo)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Vehiculos/Inventario')
                ->where('vehiculos.0.id_vehiculo', 'PBA8811')
                ->where('vehiculos.0.venta_documentacion_fisica.es_credito', false)
                ->where('vehiculos.0.venta_documentacion_fisica.total_documentos', 4)
                ->where('vehiculos.0.venta_documentacion_fisica.entregados_count', 4)
                ->where('vehiculos.0.venta_documentacion_fisica.recibidos_count', 0)
                ->where('vehiculos.0.venta_documentacion_fisica.recepcion_completa', false),
            );

        // 5. Recepción parcial (2 de 4) guarda avance pero mantiene pendiente
        $this->actingAs($administrativo)
            ->post(route('vehiculos.recepcion-documentacion-venta.store', $vehiculo), [
                'items_recibidos' => ['constancia_venta', 'uafe'],
                'codigo_carpeta' => 'VENTA-2026-001',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $venta->refresh();
        $vehiculo->refresh()->load('estado');
        $this->assertSame('pendiente_documentacion_fisica', $venta->estado);
        $this->assertSame('Pendiente entrega documentación física', $vehiculo->estado?->nombre);

        // 6. Recepción completa (4 de 4) cierra venta -> 'aprobada' y vehículo -> 'Vendido'
        $this->actingAs($administrativo)
            ->post(route('vehiculos.recepcion-documentacion-venta.store', $vehiculo), [
                'items_recibidos' => $docsContado,
                'codigo_carpeta' => 'VENTA-2026-001',
                'observaciones_administrativo' => 'Recibidos y archivados en bóveda',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $venta->refresh();
        $vehiculo->refresh()->load('estado');
        $this->assertSame('aprobada', $venta->estado);
        $this->assertSame('Vendido', $vehiculo->estado?->nombre);
        $this->assertSame('recibido_administracion', $venta->entrega_documentacion_fisica['estado'] ?? null);
        $this->assertSame('Sofía Administración', $venta->entrega_documentacion_fisica['receptor_nombre'] ?? null);
        $this->assertSame('VENTA-2026-001', $venta->entrega_documentacion_fisica['codigo_carpeta'] ?? null);

        $this->assertTrue(
            Movimientos_vehiculo::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->where('descripcion', 'like', '%Venta cerrada y vehículo marcado como Vendido%')
                ->exists(),
        );
    }

    public function test_credito_requires_6_docs_including_pagare_and_letra_cambio(): void
    {
        [$vendedor, $administrativo, $vehiculo, $venta] = $this->crearEscenarioVenta('PCC9922', 'credito');

        $docsBase = ['constancia_venta', 'uafe', 'acta_entrega', 'contrato_compra_venta'];
        $docsCredito = [...$docsBase, 'pagare', 'letra_cambio'];

        // Vendedor envía los 6 documentos requeridos para Crédito
        $this->actingAs($vendedor)
            ->post(route('mis-ventas.entrega-documentacion-fisica', $venta), [
                'items' => $docsCredito,
                'observaciones' => 'Incluye pagaré y letra de cambio firmados',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // Administrativo ve 6 documentos requeridos en Inventario
        $this->actingAs($administrativo)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Vehiculos/Inventario')
                ->where('vehiculos.0.id_vehiculo', 'PCC9922')
                ->where('vehiculos.0.venta_documentacion_fisica.es_credito', true)
                ->where('vehiculos.0.venta_documentacion_fisica.total_documentos', 6)
                ->where('vehiculos.0.venta_documentacion_fisica.entregados_count', 6),
            );

        // Confirmar solo los 4 documentos base NO marca Vendido en crédito
        $this->actingAs($administrativo)
            ->post(route('vehiculos.recepcion-documentacion-venta.store', $vehiculo), [
                'items_recibidos' => $docsBase,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $venta->refresh();
        $vehiculo->refresh()->load('estado');
        $this->assertSame('pendiente_documentacion_fisica', $venta->estado);
        $this->assertSame('Pendiente entrega documentación física', $vehiculo->estado?->nombre);

        // Confirmar los 6 documentos (con pagaré y letra de cambio) marca Vendido
        $this->actingAs($administrativo)
            ->post(route('vehiculos.recepcion-documentacion-venta.store', $vehiculo), [
                'items_recibidos' => $docsCredito,
                'codigo_carpeta' => 'CRED-2026-009',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $venta->refresh();
        $vehiculo->refresh()->load('estado');
        $this->assertSame('aprobada', $venta->estado);
        $this->assertSame('Vendido', $vehiculo->estado?->nombre);
        $this->assertSame('credito', $venta->entrega_documentacion_fisica['modalidad'] ?? null);
    }
}

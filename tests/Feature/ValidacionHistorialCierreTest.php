<?php

namespace Tests\Feature;

use App\Models\TipoContrato;
use App\Models\User;
use App\Models\ValidacionDocumento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ValidacionHistorialCierreTest extends TestCase
{
    use RefreshDatabase;

    public function test_expediente_empresa_aprobado_con_puntos_pendientes_permanece_en_activas_hasta_cerrar_todo(): void
    {
        $usuario = User::factory()->create();
        $tipoContrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        $validacion = ValidacionDocumento::create([
            'placa' => 'PBA7788',
            'categoria_ingreso' => 'empresa',
            'id_tipo_contrato' => $tipoContrato->id_tipo_contrato,
            'ruta_documento' => 'validacion-documentos/matricula.pdf',
            'ruta_comprobante_pago' => 'validacion-documentos/pago.pdf',
            'estado_revision' => 'aprobada',
            'subido_por' => $usuario->id,
            'revisado_por' => $usuario->id,
            'revisado_en' => now(),
            'firma_nosotros' => true,
            'firma_proveedor' => false,
            'contrato_en_oficina' => false,
            'datos_documento' => [],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
        ]);

        // Aún faltan: Firma proveedor/vendedor, Contrato físico en oficina y Confirmar listo para retirar
        $this->actingAs($usuario)
            ->get(route('validacion-documentos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ValidacionDocumentos/Index')
                ->where('totalActivas', 1)
                ->where('totalHistorial', 0)
                ->where('validaciones.data.0.placa', 'PBA7788')
                ->where('validaciones.data.0.esta_completo_para_historial', false)
                ->where('validaciones.data.0.puntos_pendientes', [
                    'Firma proveedor/vendedor',
                    'Contrato físico en oficina',
                    'Confirmar listo para retirar',
                ])
            );

        // Completar el último conjunto de puntos pendientes
        $validacion->update([
            'firma_proveedor' => true,
            'contrato_en_oficina' => true,
            'listo_retiro_confirmado_por' => $usuario->id,
            'listo_retiro_confirmado_en' => now(),
        ]);

        // Ahora desaparece de activas y pasa automáticamente a Historial de aprobaciones
        $this->actingAs($usuario)
            ->get(route('validacion-documentos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('totalActivas', 0)
                ->where('totalHistorial', 1)
                ->has('validaciones.data', 0)
            );

        $this->actingAs($usuario)
            ->get(route('validacion-documentos.index', ['tab' => 'historial']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('tabActiva', 'historial')
                ->where('totalActivas', 0)
                ->where('totalHistorial', 1)
                ->where('validaciones.data.0.placa', 'PBA7788')
                ->where('validaciones.data.0.esta_completo_para_historial', true)
                ->where('validaciones.data.0.puntos_pendientes', [])
            );
    }

    public function test_expediente_particular_firma_directa_omite_firmas_y_pasa_a_historial_al_estar_aprobado_y_pagado(): void
    {
        $usuario = User::factory()->create();
        $firmaDirecta = TipoContrato::firstOrCreate(
            ['nombre' => 'Firma directa'],
            ['requiere_documento' => false, 'cantidad_documentos' => 0],
        );

        ValidacionDocumento::create([
            'placa' => 'PBA5544',
            'categoria_ingreso' => 'particular',
            'id_tipo_contrato' => $firmaDirecta->id_tipo_contrato,
            'ruta_documento' => 'validacion-documentos/matricula.pdf',
            'ruta_comprobante_pago' => 'validacion-documentos/pago.pdf',
            'estado_revision' => 'aprobada',
            'subido_por' => $usuario->id,
            'revisado_por' => $usuario->id,
            'revisado_en' => now(),
            'datos_documento' => [],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
        ]);

        $this->actingAs($usuario)
            ->get(route('validacion-documentos.index', ['tab' => 'historial']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('totalActivas', 0)
                ->where('totalHistorial', 1)
                ->where('validaciones.data.0.placa', 'PBA5544')
                ->where('validaciones.data.0.puntos_pendientes', [])
            );
    }
}

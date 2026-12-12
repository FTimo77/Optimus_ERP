<?php

namespace Tests\Feature;

use App\Models\Documentos_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\TipoContrato;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ValidacionTramitesOpcionalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_tramites_opcionales_bloquean_historial_al_activarse_y_se_saldan_con_monto_comprobante_y_costo(): void
    {
        $disk = config('filesystems.default', 'local');
        if ($disk === 'public') {
            $disk = 'local';
        }
        Storage::fake($disk);

        $usuario = User::factory()->create(['name' => 'Admin Trámites']);
        $tipoContrato = TipoContrato::firstOrCreate(
            ['nombre' => 'Contrato de compra y venta'],
            ['requiere_documento' => true, 'cantidad_documentos' => 1],
        );

        $idMarca = DB::table('marca_vehiculos')->insertGetId(['nombre' => 'Kia', 'created_at' => now(), 'updated_at' => now()]);
        $idClase = DB::table('clase_vehiculos')->insertGetId(['nombre' => 'Automóvil', 'created_at' => now(), 'updated_at' => now()]);
        $idPais = DB::table('paises')->insertGetId(['nombre' => 'Corea', 'created_at' => now(), 'updated_at' => now()]);
        $idColor = DB::table('color_vehiculos')->insertGetId(['nombre' => 'Negro', 'created_at' => now(), 'updated_at' => now()]);
        $idCombustible = DB::table('tipo_combustibles')->insertGetId(['nombre' => 'Gasolina', 'created_at' => now(), 'updated_at' => now()]);
        $idTransmision = DB::table('transmisiones')->insertGetId(['nombre' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);
        $idEstado = DB::table('estado_vehiculos')->insertGetId(['nombre' => 'Disponible', 'created_at' => now(), 'updated_at' => now()]);

        $vehiculo = Vehiculo::create([
            'id_vehiculo' => 'PBA6677',
            'id_marca' => $idMarca,
            'id_clase' => $idClase,
            'id_pais' => $idPais,
            'id_color' => $idColor,
            'id_tipo_combustible' => $idCombustible,
            'id_transmision' => $idTransmision,
            'id_estado' => $idEstado,
            'modelo' => 'Rio',
            'anio' => 2023,
            'motor' => 'MTR6677',
            'chasis' => 'CHS6677',
            'cilindraje' => '1400',
            'costo_adquisicion' => 12000,
        ]);

        $validacion = ValidacionDocumento::create([
            'placa' => 'PBA6677',
            'categoria_ingreso' => 'empresa',
            'id_tipo_contrato' => $tipoContrato->id_tipo_contrato,
            'ruta_documento' => 'validacion-documentos/matricula.pdf',
            'ruta_comprobante_pago' => 'validacion-documentos/pago.pdf',
            'estado_revision' => 'aprobada',
            'subido_por' => $usuario->id,
            'revisado_por' => $usuario->id,
            'revisado_en' => now(),
            'firma_nosotros' => true,
            'firma_proveedor' => true,
            'contrato_en_oficina' => true,
            'listo_retiro_confirmado_por' => $usuario->id,
            'listo_retiro_confirmado_en' => now(),
            'datos_documento' => [],
            'datos_oficiales' => [],
            'comparacion' => [],
            'resumen_auditoria' => [],
        ]);

        // 1. Por defecto ambos desactivados -> no generan bloqueo y está completo para Historial
        $this->assertTrue($validacion->esta_completo_para_historial);
        $this->assertSame([], $validacion->puntos_pendientes);

        // 2. Activar ambos trámites opcionales -> pasa a tener 2 puntos pendientes y sale de Historial
        $this->actingAs($usuario)
            ->patch(route('validacion-documentos.tramites-opcionales.configurar', $validacion), [
                'requiere_transferencia_dominio' => true,
                'requiere_generar_matricula' => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $validacion->refresh();
        $this->assertFalse($validacion->esta_completo_para_historial);
        $this->assertSame(['Transferencia de dominio', 'Generar matrícula'], $validacion->puntos_pendientes);

        // 3. Saldar Transferencia de dominio ($150 + comprobante privado)
        $this->actingAs($usuario)
            ->post(route('validacion-documentos.tramites-opcionales.saldar', $validacion), [
                'tipo' => 'transferencia_dominio',
                'monto' => 150.50,
                'comprobante' => UploadedFile::fake()->create('transferencia.pdf', 100, 'application/pdf'),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $validacion->refresh();
        $this->assertTrue($validacion->transferencia_dominio_saldada);
        $this->assertSame(['Generar matrícula'], $validacion->puntos_pendientes);
        Storage::disk($disk)->assertExists($validacion->ruta_comprobante_transferencia_dominio);

        // Descarga protegida con X-Content-Type-Options: nosniff
        $this->actingAs($usuario)
            ->get(route('validacion-documentos.tramites-opcionales.comprobante', [$validacion, 'transferencia_dominio']))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // 4. Saldar Generar matrícula ($220 + comprobante privado)
        $this->actingAs($usuario)
            ->post(route('validacion-documentos.tramites-opcionales.saldar', $validacion), [
                'tipo' => 'generar_matricula',
                'monto' => 220.00,
                'comprobante' => UploadedFile::fake()->image('matricula_comprobante.jpg'),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $validacion->refresh();
        $vehiculo->refresh();

        $this->assertTrue($validacion->generar_matricula_saldada);
        $this->assertSame([], $validacion->puntos_pendientes);
        $this->assertTrue($validacion->esta_completo_para_historial);

        // Costo de adquisición puro (12000) + gastos acumulados (150.50 + 220.00 = 370.50 -> costo total = 12370.50)
        $this->assertSame(12000.0, (float) $vehiculo->costo_adquisicion);
        $this->assertSame(370.5, (float) $vehiculo->gastos_acumulados);
        $this->assertSame((int) now()->year, $vehiculo->ultimo_anio_matricula_pagada);

        $tipoPropio = TipoContrato::query()->where('nombre', 'Propio')->first();
        $this->assertNotNull($tipoPropio);
        $this->assertFalse($tipoPropio->requiere_documento);
        $this->assertSame($tipoPropio->id_tipo_contrato, $validacion->id_tipo_contrato);
        $this->assertSame($tipoPropio->id_tipo_contrato, $vehiculo->id_tipo_contrato);

        // Sincronizado en documentos_vehiculos y registrado en Kardex (2 movimientos)
        $doc = Documentos_vehiculo::query()->where('id_vehiculo', 'PBA6677')->first();
        $this->assertNotNull($doc);
        $this->assertSame($tipoPropio->id_tipo_contrato, $doc->id_tipo_contrato);
        $this->assertTrue($doc->transferencia_dominio_saldada);
        $this->assertTrue($doc->generar_matricula_saldada);
        $this->assertSame(2, Movimientos_vehiculo::query()->where('id_vehiculo', 'PBA6677')->count());

        // En Inventario: aparece como Propio, sin alerta de contrato pendiente, con slot opcional habilitado
        $this->actingAs($usuario)
            ->get(route('vehiculos.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $v = collect($page->toArray()['props']['vehiculos'])->firstWhere('id_vehiculo', 'PBA6677');
                $this->assertSame('Propio', $v['tipo_contrato_nombre']);
                $this->assertFalse($v['contrato_pendiente']);
                $this->assertTrue($v['habilita_matricula_actualizada']);
                $this->assertFalse($v['tiene_matricula_actualizada']);
            });

        // Subir Matrícula Actualizada opcional -> se guarda en disco privado 'local' y se descarga protegida
        Storage::fake('local');
        $this->actingAs($usuario)
            ->post(route('vehiculos.matricula-actualizada.store', 'PBA6677'), [
                'archivo' => UploadedFile::fake()->create('matricula_propia.pdf', 120, 'application/pdf'),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $doc->refresh();
        $this->assertNotNull($doc->ruta_matricula_actualizada_pdf);
        Storage::disk('local')->assertExists($doc->ruta_matricula_actualizada_pdf);

        $this->actingAs($usuario)
            ->get(route('vehiculos.matricula-actualizada.descargar', ['PBA6677', 'inline' => 1]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Ya figura en Historial de aprobaciones
        $this->actingAs($usuario)
            ->get(route('validacion-documentos.index', ['tab' => 'historial']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('totalActivas', 0)
                ->where('totalHistorial', 1)
                ->where('validaciones.data.0.placa', 'PBA6677')
            );
    }
}

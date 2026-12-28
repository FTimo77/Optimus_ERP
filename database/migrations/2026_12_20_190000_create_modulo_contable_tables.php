<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('configuracion_fiscal')) {
            Schema::create('configuracion_fiscal', function (Blueprint $table): void {
                $table->id();
                $table->string('clave', 60)->unique();
                $table->string('nombre', 120);
                $table->decimal('valor', 8, 4)->default(0);
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        // Seed inicial idempotente de IVA general (15% Ecuador)
        $ahora = now();
        DB::table('configuracion_fiscal')->updateOrInsert(
            ['clave' => 'iva_general'],
            [
                'nombre' => 'IVA General Ecuador (%)',
                'valor' => 15.0000,
                'activo' => true,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ],
        );

        if (! Schema::hasTable('configuracion_retenciones')) {
            Schema::create('configuracion_retenciones', function (Blueprint $table): void {
                $table->id();
                $table->string('codigo_sri', 20)->nullable()->index();
                $table->enum('tipo', ['IR', 'IVA'])->index();
                $table->string('nombre', 160);
                $table->decimal('porcentaje', 5, 2);
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        // Seed inicial idempotente de retenciones básicas de Ecuador (IR e IVA)
        $retencionesIniciales = [
            // Impuesto a la Renta (IR)
            ['codigo_sri' => '310', 'tipo' => 'IR', 'nombre' => 'IR 1% — Servicio de transporte privado de pasajeros o carga', 'porcentaje' => 1.00],
            ['codigo_sri' => '312', 'tipo' => 'IR', 'nombre' => 'IR 1.75% — Transferencia de bienes muebles de naturaleza corporal', 'porcentaje' => 1.75],
            ['codigo_sri' => '3440', 'tipo' => 'IR', 'nombre' => 'IR 2.75% — Otras retenciones aplicables (servicios generales)', 'porcentaje' => 2.75],
            ['codigo_sri' => '320', 'tipo' => 'IR', 'nombre' => 'IR 8% — Arrendamiento de bienes inmuebles', 'porcentaje' => 8.00],
            ['codigo_sri' => '303', 'tipo' => 'IR', 'nombre' => 'IR 10% — Honorarios profesionales y demás pagos por servicios', 'porcentaje' => 10.00],
            // Impuesto al Valor Agregado (IVA)
            ['codigo_sri' => '9', 'tipo' => 'IVA', 'nombre' => 'IVA 10% — Retención en bienes entre contribuyentes especiales', 'porcentaje' => 10.00],
            ['codigo_sri' => '10', 'tipo' => 'IVA', 'nombre' => 'IVA 20% — Retención en servicios entre contribuyentes especiales', 'porcentaje' => 20.00],
            ['codigo_sri' => '1', 'tipo' => 'IVA', 'nombre' => 'IVA 30% — Adquisición de bienes gravados con tarifa IVA', 'porcentaje' => 30.00],
            ['codigo_sri' => '2', 'tipo' => 'IVA', 'nombre' => 'IVA 70% — Prestación de servicios gravados con tarifa IVA', 'porcentaje' => 70.00],
            ['codigo_sri' => '3', 'tipo' => 'IVA', 'nombre' => 'IVA 100% — Honorarios profesionales / liquidación de compra', 'porcentaje' => 100.00],
        ];

        foreach ($retencionesIniciales as $ret) {
            $existe = DB::table('configuracion_retenciones')
                ->where('tipo', $ret['tipo'])
                ->where('codigo_sri', $ret['codigo_sri'])
                ->exists();

            if (! $existe) {
                DB::table('configuracion_retenciones')->insert([
                    'codigo_sri' => $ret['codigo_sri'],
                    'tipo' => $ret['tipo'],
                    'nombre' => $ret['nombre'],
                    'porcentaje' => $ret['porcentaje'],
                    'activo' => true,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
            }
        }

        if (! Schema::hasTable('asientos_contables')) {
            Schema::create('asientos_contables', function (Blueprint $table): void {
                $table->id();
                $table->enum('tipo_movimiento', ['egreso', 'ingreso', 'cxp'])->default('egreso')->index();
                $table->string('origen_modulo', 60)->default('Manual')->index();
                $table->string('referencia_tabla', 80)->nullable();
                $table->unsignedBigInteger('referencia_id')->nullable();

                // Enlaces operativos (vehiculos.id_vehiculo es placa string(20))
                $table->string('id_vehiculo', 20)->nullable()->index();
                $table->unsignedBigInteger('id_proveedor')->nullable()->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();

                // Datos de factura electrónica (listos para futuro XML SRI)
                $table->string('numero_factura', 20)->nullable()->index();
                $table->string('clave_acceso_sri', 49)->nullable()->index();
                $table->date('fecha_emision_factura')->nullable();
                $table->string('ruc_emisor', 13)->nullable()->index();
                $table->string('razon_social_emisor', 255)->nullable();

                // Desglose IVA
                $table->decimal('subtotal_0', 12, 2)->default(0);
                $table->decimal('subtotal_iva', 12, 2)->default(0);
                $table->decimal('porcentaje_iva', 5, 2)->default(15.00);
                $table->decimal('valor_iva', 12, 2)->default(0);
                $table->decimal('total_factura', 12, 2)->default(0);

                // Retenciones (cálculo y registro interno)
                $table->unsignedBigInteger('retencion_ir_id')->nullable();
                $table->decimal('valor_retencion_ir', 12, 2)->default(0);
                $table->unsignedBigInteger('retencion_iva_id')->nullable();
                $table->decimal('valor_retencion_iva', 12, 2)->default(0);
                $table->string('numero_comprobante_retencion', 20)->nullable();
                $table->decimal('total_neto_a_pagar', 12, 2)->default(0);

                // Datos de pago / comprobante
                $table->string('numero_comprobante', 100)->nullable();
                $table->dateTime('fecha_hora_comprobante')->nullable();
                $table->string('nombre_pagador', 180)->nullable();
                $table->string('beneficiario', 180)->nullable();

                // Archivos privados (disco 'local')
                $table->string('ruta_factura', 255)->nullable();
                $table->string('ruta_comprobante', 255)->nullable();

                $table->enum('estado', ['pendiente', 'parcial', 'pagado', 'anulado'])->default('pendiente')->index();
                $table->json('datos_ocr_json')->nullable();
                $table->timestamps();

                $table->unique(['referencia_tabla', 'referencia_id'], 'asientos_contables_ref_unique');

                $table->foreign('retencion_ir_id', 'asientos_ret_ir_fk')
                    ->references('id')
                    ->on('configuracion_retenciones')
                    ->nullOnDelete();

                $table->foreign('retencion_iva_id', 'asientos_ret_iva_fk')
                    ->references('id')
                    ->on('configuracion_retenciones')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('asientos_contables');
        Schema::dropIfExists('configuracion_retenciones');
        Schema::dropIfExists('configuracion_fiscal');
    }
};

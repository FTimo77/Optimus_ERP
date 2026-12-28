<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('proveedores') && ! Schema::hasColumn('proveedores', 'notaria_id')) {
            Schema::table('proveedores', static function (Blueprint $table): void {
                $table->unsignedBigInteger('notaria_id')->nullable()->after('tipo');
                $table->index('notaria_id', 'prov_notaria_idx');
                $table->foreign('notaria_id', 'prov_notaria_fk')
                    ->references('id_proveedor')
                    ->on('proveedores')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasTable('proveedor_tarifas')) {
            Schema::create('proveedor_tarifas', static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('proveedor_id');
                $table->string('concepto', 150);
                $table->decimal('monto', 10, 2);
                $table->boolean('activo')->default(true);
                $table->timestamps();

                $table->index(['proveedor_id', 'activo'], 'pt_proveedor_activo_idx');
                $table->unique(['proveedor_id', 'concepto'], 'pt_proveedor_concepto_uq');
                $table->foreign('proveedor_id', 'pt_proveedor_fk')
                    ->references('id_proveedor')
                    ->on('proveedores')
                    ->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('ordenes_pago_proveedores')) {
            Schema::create('ordenes_pago_proveedores', static function (Blueprint $table): void {
                $table->id();
                $table->string('numero_orden', 40)->unique('opp_numero_orden_uq');
                $table->string('vehiculo_id', 20)->nullable()->index('opp_vehiculo_idx');
                $table->unsignedBigInteger('expediente_id')->nullable()->index('opp_expediente_idx');
                $table->unsignedBigInteger('proveedor_id')->index('opp_proveedor_idx');
                $table->unsignedBigInteger('proveedor_origen_id')->nullable()->index('opp_prov_origen_idx');
                $table->string('tipo_contrato', 150)->nullable();
                $table->string('concepto', 200);
                $table->decimal('monto', 10, 2);
                $table->string('estado', 30)->default('pendiente')->index('opp_estado_idx');
                $table->timestamp('fecha_emision')->nullable();
                $table->timestamp('fecha_pago')->nullable();
                $table->string('ruta_comprobante_pago')->nullable();
                $table->text('observaciones')->nullable();
                $table->unsignedBigInteger('creado_por')->nullable();
                $table->unsignedBigInteger('pagado_por')->nullable();
                $table->timestamps();

                $table->index(['expediente_id', 'concepto'], 'opp_exp_concepto_idx');
                $table->foreign('expediente_id', 'opp_expediente_fk')
                    ->references('id')
                    ->on('validacion_documentos')
                    ->nullOnDelete();
                $table->foreign('proveedor_id', 'opp_proveedor_fk')
                    ->references('id_proveedor')
                    ->on('proveedores')
                    ->restrictOnDelete();
                $table->foreign('proveedor_origen_id', 'opp_prov_origen_fk')
                    ->references('id_proveedor')
                    ->on('proveedores')
                    ->nullOnDelete();
                $table->foreign('creado_por', 'opp_creado_por_fk')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
                $table->foreign('pagado_por', 'opp_pagado_por_fk')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ordenes_pago_proveedores');
        Schema::dropIfExists('proveedor_tarifas');

        if (Schema::hasTable('proveedores') && Schema::hasColumn('proveedores', 'notaria_id')) {
            Schema::table('proveedores', static function (Blueprint $table): void {
                $table->dropForeign('prov_notaria_fk');
                $table->dropIndex('prov_notaria_idx');
                $table->dropColumn('notaria_id');
            });
        }
    }
};

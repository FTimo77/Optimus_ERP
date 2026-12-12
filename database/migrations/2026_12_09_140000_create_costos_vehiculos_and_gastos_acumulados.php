<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vehiculos') && ! Schema::hasColumn('vehiculos', 'gastos_acumulados')) {
            Schema::table('vehiculos', function (Blueprint $table): void {
                $table->decimal('gastos_acumulados', 12, 2)->default(0)->after('costo_adquisicion');
            });
        }

        if (! Schema::hasTable('costos_vehiculos')) {
            Schema::create('costos_vehiculos', function (Blueprint $table): void {
                $table->id();
                $table->string('id_vehiculo', 20);
                $table->unsignedBigInteger('user_id')->nullable();
                $table->unsignedBigInteger('proveedor_id')->nullable();
                $table->string('categoria', 60);
                $table->string('origen_modulo', 40)->default('Manual');
                $table->unsignedBigInteger('referencia_origen_id')->nullable();
                $table->string('concepto', 255);
                $table->decimal('monto', 10, 2);
                $table->date('fecha_pago');
                $table->string('nombre_pagador', 180)->nullable();
                $table->string('numero_comprobante', 100)->nullable();
                $table->string('numero_factura', 80)->nullable();
                $table->string('banco_comprobante', 120)->nullable();
                $table->string('ruta_comprobante', 500)->nullable();
                $table->string('ruta_factura', 500)->nullable();
                $table->boolean('lectura_manual_forzada')->default(false);
                $table->json('datos_ocr_json')->nullable();
                $table->text('observaciones')->nullable();
                $table->timestamps();

                $table->foreign('id_vehiculo')
                    ->references('id_vehiculo')
                    ->on('vehiculos')
                    ->cascadeOnDelete();

                $table->foreign('user_id')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();

                $table->foreign('proveedor_id')
                    ->references('id_proveedor')
                    ->on('proveedores')
                    ->nullOnDelete();

                $table->index(['id_vehiculo', 'fecha_pago']);
                $table->unique(
                    ['id_vehiculo', 'origen_modulo', 'referencia_origen_id'],
                    'costos_vehiculos_origen_unico',
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('costos_vehiculos');

        if (Schema::hasTable('vehiculos') && Schema::hasColumn('vehiculos', 'gastos_acumulados')) {
            Schema::table('vehiculos', function (Blueprint $table): void {
                $table->dropColumn('gastos_acumulados');
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('proveedores_lavanderia')) {
            Schema::create('proveedores_lavanderia', function (Blueprint $table): void {
                $table->id();
                $table->string('nombre', 150)->unique();
                $table->string('ruc_ci', 30)->nullable();
                $table->string('telefono', 40)->nullable();
                $table->string('direccion', 255)->nullable();
                $table->decimal('tarifa_referencial', 10, 2)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('proveedores_pintura')) {
            Schema::create('proveedores_pintura', function (Blueprint $table): void {
                $table->id();
                $table->string('nombre', 150)->unique();
                $table->string('ruc_ci', 30)->nullable();
                $table->string('telefono', 40)->nullable();
                $table->string('direccion', 255)->nullable();
                $table->decimal('tarifa_por_pieza', 10, 2)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('alistamiento_preparacion_servicios')) {
            Schema::create('alistamiento_preparacion_servicios', function (Blueprint $table): void {
                $table->id();
                $table->string('id_vehiculo', 20);
                $table->unsignedBigInteger('orden_alistamiento_id')->nullable();
                $table->string('tipo_servicio', 30); // lavanderia | pintura | electronica | mecanica
                $table->boolean('es_opcional')->default(true);
                $table->string('proveedor_nombre', 180)->nullable();
                $table->unsignedBigInteger('proveedor_lavanderia_id')->nullable();
                $table->unsignedBigInteger('proveedor_pintura_id')->nullable();
                $table->unsignedInteger('cantidad_piezas')->nullable();
                $table->json('items_arrastrados_conductor')->nullable();
                $table->text('descripcion_trabajo')->nullable();
                $table->string('estado', 30)->default('pendiente'); // pendiente | en_proceso | saldado | no_aplica
                $table->decimal('monto_final', 10, 2)->nullable();
                $table->string('numero_factura', 80)->nullable();
                $table->string('ruta_factura', 500)->nullable();
                $table->string('ruta_comprobante', 500)->nullable();
                $table->date('fecha_comprobante')->nullable();
                $table->string('nombre_pagador', 180)->nullable();
                $table->string('numero_comprobante', 100)->nullable();
                $table->string('banco_comprobante', 120)->nullable();
                $table->boolean('lectura_manual_forzada')->default(false);
                $table->json('datos_ocr_json')->nullable();
                $table->unsignedBigInteger('saldado_por_user_id')->nullable();
                $table->timestamp('fecha_saldado')->nullable();
                $table->timestamps();

                $table->foreign('id_vehiculo', 'fk_al_prep_vehiculo')
                    ->references('id_vehiculo')
                    ->on('vehiculos')
                    ->cascadeOnDelete();

                $table->foreign('orden_alistamiento_id', 'fk_al_prep_orden')
                    ->references('id_alistamiento')
                    ->on('alistamientos_vehiculos')
                    ->nullOnDelete();

                $table->foreign('proveedor_lavanderia_id', 'fk_al_prep_lavanderia')
                    ->references('id')
                    ->on('proveedores_lavanderia')
                    ->nullOnDelete();

                $table->foreign('proveedor_pintura_id', 'fk_al_prep_pintura')
                    ->references('id')
                    ->on('proveedores_pintura')
                    ->nullOnDelete();

                $table->foreign('saldado_por_user_id', 'fk_al_prep_saldado_por')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();

                $table->unique(['id_vehiculo', 'tipo_servicio'], 'alistamiento_prep_vehiculo_tipo_unico');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('alistamiento_preparacion_servicios');
        Schema::dropIfExists('proveedores_pintura');
        Schema::dropIfExists('proveedores_lavanderia');
    }
};

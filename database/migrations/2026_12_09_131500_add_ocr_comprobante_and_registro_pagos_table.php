<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('solicitudes_compra_alistamiento')) {
            Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'fecha_comprobante')) {
                    $table->date('fecha_comprobante')->nullable()->after('fecha_saldado');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'hora_comprobante')) {
                    $table->time('hora_comprobante')->nullable()->after('fecha_comprobante');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'nombre_pagador')) {
                    $table->string('nombre_pagador', 180)->nullable()->after('hora_comprobante');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'numero_comprobante')) {
                    $table->string('numero_comprobante', 100)->nullable()->after('nombre_pagador');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'monto_comprobante')) {
                    $table->decimal('monto_comprobante', 10, 2)->nullable()->after('numero_comprobante');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'banco_comprobante')) {
                    $table->string('banco_comprobante', 120)->nullable()->after('monto_comprobante');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'lectura_manual_forzada')) {
                    $table->boolean('lectura_manual_forzada')->default(false)->after('banco_comprobante');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'datos_ocr_comprobante')) {
                    $table->json('datos_ocr_comprobante')->nullable()->after('lectura_manual_forzada');
                }
            });
        }

        if (! Schema::hasTable('registro_pagos')) {
            Schema::create('registro_pagos', function (Blueprint $table): void {
                $table->id();
                $table->string('modulo_origen', 60)->default('general')->index();
                $table->unsignedBigInteger('referencia_id')->nullable()->index();
                $table->string('id_vehiculo', 20)->nullable()->index();
                $table->unsignedBigInteger('proveedor_id')->nullable()->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->date('fecha_comprobante')->nullable()->index();
                $table->time('hora_comprobante')->nullable();
                $table->string('nombre_pagador', 180)->nullable();
                $table->string('numero_comprobante', 100)->nullable()->index();
                $table->decimal('monto_comprobante', 10, 2);
                $table->string('banco_comprobante', 120)->nullable();
                $table->string('ruta_comprobante', 255)->nullable();
                $table->boolean('lectura_manual_forzada')->default(false);
                $table->json('datos_ocr_comprobante')->nullable();
                $table->text('observaciones')->nullable();
                $table->timestamps();

                $table->foreign('id_vehiculo')
                    ->references('id_vehiculo')
                    ->on('vehiculos')
                    ->cascadeOnUpdate()
                    ->nullOnDelete();

                $table->foreign('proveedor_id')
                    ->references('id_proveedor')
                    ->on('proveedores')
                    ->nullOnDelete();

                $table->foreign('user_id')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('registro_pagos');

        if (Schema::hasTable('solicitudes_compra_alistamiento')) {
            Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                $cols = [
                    'fecha_comprobante',
                    'hora_comprobante',
                    'nombre_pagador',
                    'numero_comprobante',
                    'monto_comprobante',
                    'banco_comprobante',
                    'lectura_manual_forzada',
                    'datos_ocr_comprobante',
                ];
                foreach ($cols as $col) {
                    if (Schema::hasColumn('solicitudes_compra_alistamiento', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};

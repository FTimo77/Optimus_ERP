<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('pagos_vehiculos')) {
            return;
        }

        Schema::table('pagos_vehiculos', function (Blueprint $table): void {
            if (! Schema::hasColumn('pagos_vehiculos', 'fecha_comprobante')) {
                $table->date('fecha_comprobante')->nullable()->after('fecha_pago');
            }
            if (! Schema::hasColumn('pagos_vehiculos', 'nombre_pagador')) {
                $table->string('nombre_pagador', 180)->nullable()->after('fecha_comprobante');
            }
            if (! Schema::hasColumn('pagos_vehiculos', 'numero_comprobante')) {
                $table->string('numero_comprobante', 100)->nullable()->after('nombre_pagador');
            }
            if (! Schema::hasColumn('pagos_vehiculos', 'banco_comprobante')) {
                $table->string('banco_comprobante', 120)->nullable()->after('numero_comprobante');
            }
            if (! Schema::hasColumn('pagos_vehiculos', 'lectura_manual_forzada')) {
                $table->boolean('lectura_manual_forzada')->default(false)->after('banco_comprobante');
            }
            if (! Schema::hasColumn('pagos_vehiculos', 'datos_ocr_comprobante')) {
                $table->json('datos_ocr_comprobante')->nullable()->after('lectura_manual_forzada');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('pagos_vehiculos')) {
            return;
        }

        Schema::table('pagos_vehiculos', function (Blueprint $table): void {
            $cols = array_filter(
                [
                    'fecha_comprobante',
                    'nombre_pagador',
                    'numero_comprobante',
                    'banco_comprobante',
                    'lectura_manual_forzada',
                    'datos_ocr_comprobante',
                ],
                static fn (string $c): bool => Schema::hasColumn('pagos_vehiculos', $c),
            );
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};

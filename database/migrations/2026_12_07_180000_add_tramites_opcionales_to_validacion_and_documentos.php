<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['validacion_documentos', 'documentos_vehiculos'] as $tabla) {
            if (! Schema::hasTable($tabla)) {
                continue;
            }

            Schema::table($tabla, function (Blueprint $table) use ($tabla): void {
                if (! Schema::hasColumn($tabla, 'requiere_transferencia_dominio')) {
                    $table->boolean('requiere_transferencia_dominio')->default(false);
                }
                if (! Schema::hasColumn($tabla, 'transferencia_dominio_saldada')) {
                    $table->boolean('transferencia_dominio_saldada')->default(false);
                }
                if (! Schema::hasColumn($tabla, 'monto_transferencia_dominio')) {
                    $table->decimal('monto_transferencia_dominio', 10, 2)->nullable();
                }
                if (! Schema::hasColumn($tabla, 'ruta_comprobante_transferencia_dominio')) {
                    $table->string('ruta_comprobante_transferencia_dominio')->nullable();
                }
                if (! Schema::hasColumn($tabla, 'transferencia_dominio_saldada_en')) {
                    $table->timestamp('transferencia_dominio_saldada_en')->nullable();
                }
                if (! Schema::hasColumn($tabla, 'requiere_generar_matricula')) {
                    $table->boolean('requiere_generar_matricula')->default(false);
                }
                if (! Schema::hasColumn($tabla, 'generar_matricula_saldada')) {
                    $table->boolean('generar_matricula_saldada')->default(false);
                }
                if (! Schema::hasColumn($tabla, 'monto_generar_matricula')) {
                    $table->decimal('monto_generar_matricula', 10, 2)->nullable();
                }
                if (! Schema::hasColumn($tabla, 'ruta_comprobante_generar_matricula')) {
                    $table->string('ruta_comprobante_generar_matricula')->nullable();
                }
                if (! Schema::hasColumn($tabla, 'generar_matricula_saldada_en')) {
                    $table->timestamp('generar_matricula_saldada_en')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        $cols = [
            'requiere_transferencia_dominio',
            'transferencia_dominio_saldada',
            'monto_transferencia_dominio',
            'ruta_comprobante_transferencia_dominio',
            'transferencia_dominio_saldada_en',
            'requiere_generar_matricula',
            'generar_matricula_saldada',
            'monto_generar_matricula',
            'ruta_comprobante_generar_matricula',
            'generar_matricula_saldada_en',
        ];

        foreach (['validacion_documentos', 'documentos_vehiculos'] as $tabla) {
            if (! Schema::hasTable($tabla)) {
                continue;
            }

            Schema::table($tabla, function (Blueprint $table) use ($tabla, $cols): void {
                $existentes = array_values(array_filter(
                    $cols,
                    static fn (string $c): bool => Schema::hasColumn($tabla, $c),
                ));
                if ($existentes !== []) {
                    $table->dropColumn($existentes);
                }
            });
        }
    }
};

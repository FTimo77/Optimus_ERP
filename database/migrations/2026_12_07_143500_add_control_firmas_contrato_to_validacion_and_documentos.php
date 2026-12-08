<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('validacion_documentos')) {
            Schema::table('validacion_documentos', function (Blueprint $table): void {
                if (! Schema::hasColumn('validacion_documentos', 'firma_nosotros')) {
                    $table->boolean('firma_nosotros')->default(false)->after('ruta_contrato_generado');
                }
                if (! Schema::hasColumn('validacion_documentos', 'firma_proveedor')) {
                    $table->boolean('firma_proveedor')->default(false)->after('firma_nosotros');
                }
                if (! Schema::hasColumn('validacion_documentos', 'contrato_en_oficina')) {
                    $table->boolean('contrato_en_oficina')->default(false)->after('firma_proveedor');
                }
                if (! Schema::hasColumn('validacion_documentos', 'observacion_firmas')) {
                    $table->text('observacion_firmas')->nullable()->after('contrato_en_oficina');
                }
                if (! Schema::hasColumn('validacion_documentos', 'firmas_actualizado_por')) {
                    $table->foreignId('firmas_actualizado_por')
                        ->nullable()
                        ->after('observacion_firmas')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('validacion_documentos', 'firmas_actualizado_en')) {
                    $table->timestamp('firmas_actualizado_en')->nullable()->after('firmas_actualizado_por');
                }
            });
        }

        if (Schema::hasTable('documentos_vehiculos')) {
            Schema::table('documentos_vehiculos', function (Blueprint $table): void {
                if (! Schema::hasColumn('documentos_vehiculos', 'firma_nosotros')) {
                    $table->boolean('firma_nosotros')->default(false)->after('ruta_factura');
                }
                if (! Schema::hasColumn('documentos_vehiculos', 'firma_proveedor')) {
                    $table->boolean('firma_proveedor')->default(false)->after('firma_nosotros');
                }
                if (! Schema::hasColumn('documentos_vehiculos', 'contrato_en_oficina')) {
                    $table->boolean('contrato_en_oficina')->default(false)->after('firma_proveedor');
                }
                if (! Schema::hasColumn('documentos_vehiculos', 'observacion_firmas')) {
                    $table->text('observacion_firmas')->nullable()->after('contrato_en_oficina');
                }
                if (! Schema::hasColumn('documentos_vehiculos', 'firmas_actualizado_por')) {
                    $table->foreignId('firmas_actualizado_por')
                        ->nullable()
                        ->after('observacion_firmas')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('documentos_vehiculos', 'firmas_actualizado_en')) {
                    $table->timestamp('firmas_actualizado_en')->nullable()->after('firmas_actualizado_por');
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['validacion_documentos', 'documentos_vehiculos'] as $tabla) {
            if (! Schema::hasTable($tabla)) {
                continue;
            }

            Schema::table($tabla, function (Blueprint $table) use ($tabla): void {
                if (Schema::hasColumn($tabla, 'firmas_actualizado_por')) {
                    $table->dropConstrainedForeignId('firmas_actualizado_por');
                }

                $columnas = array_values(array_filter(
                    ['firma_nosotros', 'firma_proveedor', 'contrato_en_oficina', 'observacion_firmas', 'firmas_actualizado_en'],
                    fn (string $col): bool => Schema::hasColumn($tabla, $col)
                ));

                if ($columnas !== []) {
                    $table->dropColumn($columnas);
                }
            });
        }
    }
};

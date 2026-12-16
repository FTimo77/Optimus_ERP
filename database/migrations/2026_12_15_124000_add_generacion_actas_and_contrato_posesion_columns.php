<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('validacion_documentos', function (Blueprint $table) {
            if (! Schema::hasColumn('validacion_documentos', 'generacion_actas')) {
                $table->boolean('generacion_actas')
                    ->default(false)
                    ->after('ruta_contrato_generado');
            }

            if (! Schema::hasColumn('validacion_documentos', 'contrato_posesion_at')) {
                $table->timestamp('contrato_posesion_at')
                    ->nullable()
                    ->after('contrato_en_oficina');
            }

            if (! Schema::hasColumn('validacion_documentos', 'contrato_posesion_user_id')) {
                $table->foreignId('contrato_posesion_user_id')
                    ->nullable()
                    ->after('contrato_posesion_at')
                    ->constrained('users')
                    ->nullOnDelete();
            }
        });

        Schema::table('vehiculos', function (Blueprint $table) {
            if (! Schema::hasColumn('vehiculos', 'contrato_en_posesion')) {
                $table->boolean('contrato_en_posesion')
                    ->default(false)
                    ->after('propietario_empresa_confirmado');
            }

            if (! Schema::hasColumn('vehiculos', 'contrato_posesion_at')) {
                $table->timestamp('contrato_posesion_at')
                    ->nullable()
                    ->after('contrato_en_posesion');
            }

            if (! Schema::hasColumn('vehiculos', 'contrato_posesion_user_id')) {
                $table->foreignId('contrato_posesion_user_id')
                    ->nullable()
                    ->after('contrato_posesion_at')
                    ->constrained('users')
                    ->nullOnDelete();
            }
        });

        Schema::table('documentos_vehiculos', function (Blueprint $table) {
            if (! Schema::hasColumn('documentos_vehiculos', 'generacion_actas')) {
                $table->boolean('generacion_actas')
                    ->default(false)
                    ->after('ruta_factura');
            }

            if (! Schema::hasColumn('documentos_vehiculos', 'contrato_posesion_at')) {
                $table->timestamp('contrato_posesion_at')
                    ->nullable()
                    ->after('contrato_en_oficina');
            }

            if (! Schema::hasColumn('documentos_vehiculos', 'contrato_posesion_user_id')) {
                $table->foreignId('contrato_posesion_user_id')
                    ->nullable()
                    ->after('contrato_posesion_at')
                    ->constrained('users')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('documentos_vehiculos', function (Blueprint $table) {
            if (Schema::hasColumn('documentos_vehiculos', 'contrato_posesion_user_id')) {
                $table->dropConstrainedForeignId('contrato_posesion_user_id');
            }
            if (Schema::hasColumn('documentos_vehiculos', 'contrato_posesion_at')) {
                $table->dropColumn('contrato_posesion_at');
            }
            if (Schema::hasColumn('documentos_vehiculos', 'generacion_actas')) {
                $table->dropColumn('generacion_actas');
            }
        });

        Schema::table('vehiculos', function (Blueprint $table) {
            if (Schema::hasColumn('vehiculos', 'contrato_posesion_user_id')) {
                $table->dropConstrainedForeignId('contrato_posesion_user_id');
            }
            if (Schema::hasColumn('vehiculos', 'contrato_posesion_at')) {
                $table->dropColumn('contrato_posesion_at');
            }
            if (Schema::hasColumn('vehiculos', 'contrato_en_posesion')) {
                $table->dropColumn('contrato_en_posesion');
            }
        });

        Schema::table('validacion_documentos', function (Blueprint $table) {
            if (Schema::hasColumn('validacion_documentos', 'contrato_posesion_user_id')) {
                $table->dropConstrainedForeignId('contrato_posesion_user_id');
            }
            if (Schema::hasColumn('validacion_documentos', 'contrato_posesion_at')) {
                $table->dropColumn('contrato_posesion_at');
            }
            if (Schema::hasColumn('validacion_documentos', 'generacion_actas')) {
                $table->dropColumn('generacion_actas');
            }
        });
    }
};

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
                if (! Schema::hasColumn('validacion_documentos', 'lugar_retiro')) {
                    $table->string('lugar_retiro', 255)->nullable()->after('cantidad_llaves_confirmadas');
                }
                if (! Schema::hasColumn('validacion_documentos', 'usuario_alistamiento_id')) {
                    $table->foreignId('usuario_alistamiento_id')
                        ->nullable()
                        ->after('lugar_retiro')
                        ->constrained('users')
                        ->nullOnDelete();
                }
            });
        }

        if (Schema::hasTable('vehiculos')) {
            Schema::table('vehiculos', function (Blueprint $table): void {
                if (! Schema::hasColumn('vehiculos', 'lugar_retiro')) {
                    $table->string('lugar_retiro', 255)->nullable()->after('lugar_revision');
                }
                if (! Schema::hasColumn('vehiculos', 'usuario_alistamiento_id')) {
                    $table->foreignId('usuario_alistamiento_id')
                        ->nullable()
                        ->after('lugar_retiro')
                        ->constrained('users')
                        ->nullOnDelete();
                }
            });
        }

        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                $table->dropForeign(['id_vehiculo']);
            });

            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                $table->string('id_vehiculo', 20)->nullable()->change();

                if (! Schema::hasColumn('alistamientos_vehiculos', 'validacion_documento_id')) {
                    $table->foreignId('validacion_documento_id')
                        ->nullable()
                        ->unique()
                        ->after('id_vehiculo')
                        ->constrained('validacion_documentos')
                        ->nullOnDelete();
                }

                if (! Schema::hasColumn('alistamientos_vehiculos', 'placa_referencia')) {
                    $table->string('placa_referencia', 20)->nullable()->index()->after('validacion_documento_id');
                }

                if (! Schema::hasColumn('alistamientos_vehiculos', 'lugar_retiro')) {
                    $table->string('lugar_retiro', 255)->nullable()->after('user_id');
                }

                if (! Schema::hasColumn('alistamientos_vehiculos', 'fecha_planificada_retiro')) {
                    $table->timestamp('fecha_planificada_retiro')->nullable()->after('lugar_retiro');
                }

                if (! Schema::hasColumn('alistamientos_vehiculos', 'retiro_confirmado_en')) {
                    $table->timestamp('retiro_confirmado_en')->nullable()->after('fecha_planificada_retiro');
                }
            });

            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                $table->foreign('id_vehiculo')
                    ->references('id_vehiculo')
                    ->on('vehiculos')
                    ->onDelete('cascade');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                if (Schema::hasColumn('alistamientos_vehiculos', 'validacion_documento_id')) {
                    $table->dropConstrainedForeignId('validacion_documento_id');
                }
                foreach (['placa_referencia', 'lugar_retiro', 'fecha_planificada_retiro', 'retiro_confirmado_en'] as $col) {
                    if (Schema::hasColumn('alistamientos_vehiculos', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('vehiculos') && Schema::hasColumn('vehiculos', 'usuario_alistamiento_id')) {
            Schema::table('vehiculos', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('usuario_alistamiento_id');
            });
        }

        if (Schema::hasTable('validacion_documentos')) {
            Schema::table('validacion_documentos', function (Blueprint $table): void {
                if (Schema::hasColumn('validacion_documentos', 'usuario_alistamiento_id')) {
                    $table->dropConstrainedForeignId('usuario_alistamiento_id');
                }
                if (Schema::hasColumn('validacion_documentos', 'lugar_retiro')) {
                    $table->dropColumn('lugar_retiro');
                }
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('validacion_documentos')) {
            Schema::table('validacion_documentos', function (Blueprint $table): void {
                if (! Schema::hasColumn('validacion_documentos', 'usuario_conductor_id')) {
                    $table->foreignId('usuario_conductor_id')
                        ->nullable()
                        ->after('lugar_retiro')
                        ->constrained('users')
                        ->nullOnDelete();
                }
            });
        }

        if (Schema::hasTable('vehiculos')) {
            Schema::table('vehiculos', function (Blueprint $table): void {
                if (! Schema::hasColumn('vehiculos', 'usuario_conductor_id')) {
                    $table->foreignId('usuario_conductor_id')
                        ->nullable()
                        ->after('lugar_retiro')
                        ->constrained('users')
                        ->nullOnDelete();
                }
            });
        }

        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                if (! Schema::hasColumn('alistamientos_vehiculos', 'conductor_user_id')) {
                    $table->foreignId('conductor_user_id')
                        ->nullable()
                        ->after('user_id')
                        ->constrained('users')
                        ->nullOnDelete();
                }

                if (! Schema::hasColumn('alistamientos_vehiculos', 'patio_destino_id')) {
                    $table->unsignedBigInteger('patio_destino_id')->nullable()->after('lugar_retiro');
                    $table->foreign('patio_destino_id')
                        ->references('id_patio')
                        ->on('patios')
                        ->nullOnDelete();
                }

                if (! Schema::hasColumn('alistamientos_vehiculos', 'entregado_alistamiento_en')) {
                    $table->timestamp('entregado_alistamiento_en')->nullable()->after('fecha_recepcion_fisica');
                }
            });

            DB::table('alistamientos_vehiculos')
                ->where('estado', 'pendiente_retiro')
                ->whereNull('conductor_user_id')
                ->whereNotNull('user_id')
                ->update([
                    'conductor_user_id' => DB::raw('user_id'),
                ]);
        }

        if (Schema::hasTable('estado_vehiculos')) {
            foreach (['Pendiente de Retiro', 'En Traslado Conductor', 'En Alistamiento', 'Disponible'] as $nombreEstado) {
                $existe = DB::table('estado_vehiculos')->where('nombre', $nombreEstado)->exists();
                if (! $existe) {
                    DB::table('estado_vehiculos')->insert([
                        'nombre' => $nombreEstado,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                if (Schema::hasColumn('alistamientos_vehiculos', 'conductor_user_id')) {
                    $table->dropConstrainedForeignId('conductor_user_id');
                }
                if (Schema::hasColumn('alistamientos_vehiculos', 'patio_destino_id')) {
                    $table->dropForeign(['patio_destino_id']);
                    $table->dropColumn('patio_destino_id');
                }
                if (Schema::hasColumn('alistamientos_vehiculos', 'entregado_alistamiento_en')) {
                    $table->dropColumn('entregado_alistamiento_en');
                }
            });
        }

        if (Schema::hasTable('vehiculos') && Schema::hasColumn('vehiculos', 'usuario_conductor_id')) {
            Schema::table('vehiculos', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('usuario_conductor_id');
            });
        }

        if (Schema::hasTable('validacion_documentos') && Schema::hasColumn('validacion_documentos', 'usuario_conductor_id')) {
            Schema::table('validacion_documentos', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('usuario_conductor_id');
            });
        }
    }
};

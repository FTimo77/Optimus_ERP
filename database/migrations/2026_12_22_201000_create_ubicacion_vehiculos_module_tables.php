<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Patios y Bodegas: agregar tipo y activo
        if (Schema::hasTable('patios')) {
            Schema::table('patios', function (Blueprint $table): void {
                if (! Schema::hasColumn('patios', 'tipo')) {
                    $table->string('tipo', 30)->default('patio')->after('nombre');
                }
                if (! Schema::hasColumn('patios', 'activo')) {
                    $table->boolean('activo')->default(true)->after('tipo');
                }
            });

            DB::table('patios')
                ->whereRaw('LOWER(nombre) LIKE ?', ['%bodega%'])
                ->update(['tipo' => 'bodega']);

            DB::table('patios')
                ->whereRaw('LOWER(nombre) LIKE ?', ['%alistamiento%'])
                ->update(['tipo' => 'alistamiento']);
        }

        // 2. Users: flag es_jefe_patio
        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'es_jefe_patio')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->boolean('es_jefe_patio')->default(false)->after('role_id');
            });
        }

        // 3. Tabla pivote user_patios (patios asignados a Vendedores con flag es_jefe_patio)
        if (! Schema::hasTable('user_patios')) {
            Schema::create('user_patios', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedBigInteger('patio_id');
                $table->timestamps();

                $table->foreign('patio_id')
                    ->references('id_patio')
                    ->on('patios')
                    ->cascadeOnDelete();

                $table->unique(['user_id', 'patio_id'], 'uq_user_patios_user_patio');
            });
        }

        // 4. Tabla ubicacion_movimientos (solicitudes y trazabilidad origen -> destino)
        if (! Schema::hasTable('ubicacion_movimientos')) {
            Schema::create('ubicacion_movimientos', function (Blueprint $table): void {
                $table->id();
                $table->string('vehiculo_id', 20);

                // Origen
                $table->string('ubicacion_origen_tipo', 30);
                $table->unsignedBigInteger('ubicacion_origen_id')->nullable();
                $table->string('ubicacion_origen_nombre', 180);

                // Destino
                $table->string('ubicacion_destino_tipo', 30);
                $table->unsignedBigInteger('ubicacion_destino_id')->nullable();
                $table->string('ubicacion_destino_nombre', 180);

                // Responsables y aprobación
                $table->foreignId('solicitado_por')->constrained('users')->restrictOnDelete();
                $table->foreignId('autorizado_por')->nullable()->constrained('users')->nullOnDelete();
                $table->string('rol_autorizador_requerido', 30);
                $table->foreignId('responsable_traslado_id')->nullable()->constrained('users')->nullOnDelete();

                // Flujo de estados
                $table->string('estado', 30)->default('pendiente_aprobacion');

                // Trazabilidad
                $table->text('motivo')->nullable();
                $table->text('observaciones')->nullable();
                $table->timestamp('fecha_solicitud')->useCurrent();
                $table->timestamp('fecha_autorizacion')->nullable();
                $table->timestamp('fecha_entrega')->nullable();
                $table->timestamps();

                $table->foreign('vehiculo_id')
                    ->references('id_vehiculo')
                    ->on('vehiculos')
                    ->cascadeOnUpdate()
                    ->cascadeOnDelete();

                $table->index(['vehiculo_id', 'estado'], 'idx_ubic_mov_vehiculo_estado');
                $table->index(['estado', 'rol_autorizador_requerido'], 'idx_ubic_mov_estado_rol');
                $table->index(['responsable_traslado_id', 'estado'], 'idx_ubic_mov_resp_estado');
            });
        }

        // 5. Vehículos: campos rápidos de ubicación actual (sin N+1)
        if (Schema::hasTable('vehiculos')) {
            Schema::table('vehiculos', function (Blueprint $table): void {
                if (! Schema::hasColumn('vehiculos', 'ubicacion_actual_tipo')) {
                    $table->string('ubicacion_actual_tipo', 30)->nullable()->after('id_patio');
                }
                if (! Schema::hasColumn('vehiculos', 'ubicacion_actual_nombre')) {
                    $table->string('ubicacion_actual_nombre', 180)->nullable()->after('ubicacion_actual_tipo');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('vehiculos')) {
            Schema::table('vehiculos', function (Blueprint $table): void {
                if (Schema::hasColumn('vehiculos', 'ubicacion_actual_nombre')) {
                    $table->dropColumn('ubicacion_actual_nombre');
                }
                if (Schema::hasColumn('vehiculos', 'ubicacion_actual_tipo')) {
                    $table->dropColumn('ubicacion_actual_tipo');
                }
            });
        }

        Schema::dropIfExists('ubicacion_movimientos');
        Schema::dropIfExists('user_patios');

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'es_jefe_patio')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('es_jefe_patio');
            });
        }

        if (Schema::hasTable('patios')) {
            Schema::table('patios', function (Blueprint $table): void {
                if (Schema::hasColumn('patios', 'activo')) {
                    $table->dropColumn('activo');
                }
                if (Schema::hasColumn('patios', 'tipo')) {
                    $table->dropColumn('tipo');
                }
            });
        }
    }
};

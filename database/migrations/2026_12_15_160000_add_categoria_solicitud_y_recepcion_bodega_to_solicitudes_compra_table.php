<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('solicitudes_compra_alistamiento')) {
            return;
        }

        Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'categoria_solicitud')) {
                $table->string('categoria_solicitud', 30)
                    ->default('repuesto_herramienta')
                    ->after('origen');
                $table->index('categoria_solicitud', 'idx_sol_compra_cat_sol');
            }

            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'servicio_completado_at')) {
                $table->timestamp('servicio_completado_at')->nullable()->after('fecha_saldado');
            }

            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'servicio_completado_user_id')) {
                $table->unsignedBigInteger('servicio_completado_user_id')
                    ->nullable()
                    ->after('servicio_completado_at');
                $table->foreign('servicio_completado_user_id', 'fk_sol_comp_srv_user')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'pendiente_recepcion_bodega')) {
                $table->boolean('pendiente_recepcion_bodega')
                    ->default(false)
                    ->after('estado');
                $table->index('pendiente_recepcion_bodega', 'idx_sol_compra_pend_bodega');
            }

            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'recibido_bodega')) {
                $table->boolean('recibido_bodega')
                    ->default(false)
                    ->after('pendiente_recepcion_bodega');
            }

            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'recibido_bodega_at')) {
                $table->timestamp('recibido_bodega_at')
                    ->nullable()
                    ->after('recibido_bodega');
            }

            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'recibido_bodega_user_id')) {
                $table->unsignedBigInteger('recibido_bodega_user_id')
                    ->nullable()
                    ->after('recibido_bodega_at');
                $table->foreign('recibido_bodega_user_id', 'fk_sol_comp_bod_user')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'observacion_bodega')) {
                $table->text('observacion_bodega')
                    ->nullable()
                    ->after('recibido_bodega_user_id');
            }
        });

        // Clasificar registros históricos de servicios externos hacia 'servicio'
        DB::table('solicitudes_compra_alistamiento')
            ->where(function ($query): void {
                $query->whereIn('tipo_orden', [
                    'tapiceria',
                    'volante',
                    'placa',
                    'plasticos',
                    'fluidos',
                    'lavanderia',
                    'pintura',
                    'pulido',
                    'enderezada',
                    'electronica',
                    'mecanica',
                ])
                    ->orWhereIn('categoria_item', [
                        'Tapicería',
                        'Volante',
                        'Placa',
                        'Plásticos',
                        'Fluidos',
                        'Sistema Eléctrico',
                        'Sistema Mecánico',
                        'Servicio',
                    ]);
            })
            ->update(['categoria_solicitud' => 'servicio']);
    }

    public function down(): void
    {
        if (! Schema::hasTable('solicitudes_compra_alistamiento')) {
            return;
        }

        Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
            if (Schema::hasColumn('solicitudes_compra_alistamiento', 'recibido_bodega_user_id')) {
                $table->dropForeign('fk_sol_comp_bod_user');
                $table->dropColumn('recibido_bodega_user_id');
            }
            if (Schema::hasColumn('solicitudes_compra_alistamiento', 'servicio_completado_user_id')) {
                $table->dropForeign('fk_sol_comp_srv_user');
                $table->dropColumn('servicio_completado_user_id');
            }
            foreach ([
                'observacion_bodega',
                'recibido_bodega_at',
                'recibido_bodega',
                'pendiente_recepcion_bodega',
                'servicio_completado_at',
                'categoria_solicitud',
            ] as $columna) {
                if (Schema::hasColumn('solicitudes_compra_alistamiento', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }
};

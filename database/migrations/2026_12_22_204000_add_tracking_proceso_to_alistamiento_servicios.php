<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('solicitudes_compra_alistamiento')) {
            Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'estado_servicio')) {
                    $table->string('estado_servicio', 30)->default('solicitado')->after('estado');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'ubicacion_movimiento_id')) {
                    $table->unsignedBigInteger('ubicacion_movimiento_id')->nullable()->after('estado_servicio');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'ubicacion_movimiento_retorno_id')) {
                    $table->unsignedBigInteger('ubicacion_movimiento_retorno_id')->nullable()->after('ubicacion_movimiento_id');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'fecha_inicio_proceso')) {
                    $table->timestamp('fecha_inicio_proceso')->nullable()->after('ubicacion_movimiento_retorno_id');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'fecha_finalizacion')) {
                    $table->timestamp('fecha_finalizacion')->nullable()->after('fecha_inicio_proceso');
                }
            });

            if (Schema::hasTable('ubicacion_movimientos')) {
                Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                    $table->index(['id_vehiculo', 'categoria_solicitud', 'estado_servicio'], 'idx_sol_alist_veh_cat_est_srv');
                });
            }

            if (Schema::hasColumn('solicitudes_compra_alistamiento', 'categoria_solicitud')) {
                DB::table('solicitudes_compra_alistamiento')
                    ->where('categoria_solicitud', 'servicio')
                    ->where('estado', 'comprado')
                    ->update(['estado_servicio' => 'completado']);
            }
        }

        if (Schema::hasTable('alistamiento_preparacion_servicios')) {
            Schema::table('alistamiento_preparacion_servicios', function (Blueprint $table): void {
                if (! Schema::hasColumn('alistamiento_preparacion_servicios', 'proveedor_id')) {
                    $table->unsignedBigInteger('proveedor_id')->nullable()->after('proveedor_nombre');
                }
                if (! Schema::hasColumn('alistamiento_preparacion_servicios', 'ubicacion_movimiento_id')) {
                    $table->unsignedBigInteger('ubicacion_movimiento_id')->nullable()->after('estado');
                }
                if (! Schema::hasColumn('alistamiento_preparacion_servicios', 'fecha_inicio_proceso')) {
                    $table->timestamp('fecha_inicio_proceso')->nullable()->after('ubicacion_movimiento_id');
                }
                if (! Schema::hasColumn('alistamiento_preparacion_servicios', 'fecha_finalizacion')) {
                    $table->timestamp('fecha_finalizacion')->nullable()->after('fecha_inicio_proceso');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('alistamiento_preparacion_servicios')) {
            Schema::table('alistamiento_preparacion_servicios', function (Blueprint $table): void {
                foreach (['fecha_finalizacion', 'fecha_inicio_proceso', 'ubicacion_movimiento_id', 'proveedor_id'] as $col) {
                    if (Schema::hasColumn('alistamiento_preparacion_servicios', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('solicitudes_compra_alistamiento')) {
            Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                foreach (['fecha_finalizacion', 'fecha_inicio_proceso', 'ubicacion_movimiento_retorno_id', 'ubicacion_movimiento_id', 'estado_servicio'] as $col) {
                    if (Schema::hasColumn('solicitudes_compra_alistamiento', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};

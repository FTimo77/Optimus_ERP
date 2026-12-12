<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                if (! Schema::hasColumn('alistamientos_vehiculos', 'cantidad_placas')) {
                    $table->unsignedTinyInteger('cantidad_placas')->default(1)->after('etapa1_guardada_en');
                }
                if (! Schema::hasColumn('alistamientos_vehiculos', 'tipo_trabajo_placa')) {
                    $table->string('tipo_trabajo_placa', 40)->nullable()->after('cantidad_placas');
                }
            });
        }

        if (Schema::hasTable('solicitudes_compra_alistamiento')) {
            Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'cantidad_placas')) {
                    $table->unsignedTinyInteger('cantidad_placas')->nullable()->after('cantidad_piezas');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'tipo_trabajo_placa')) {
                    $table->string('tipo_trabajo_placa', 40)->nullable()->after('cantidad_placas');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('solicitudes_compra_alistamiento')) {
            Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                if (Schema::hasColumn('solicitudes_compra_alistamiento', 'tipo_trabajo_placa')) {
                    $table->dropColumn('tipo_trabajo_placa');
                }
                if (Schema::hasColumn('solicitudes_compra_alistamiento', 'cantidad_placas')) {
                    $table->dropColumn('cantidad_placas');
                }
            });
        }

        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                if (Schema::hasColumn('alistamientos_vehiculos', 'tipo_trabajo_placa')) {
                    $table->dropColumn('tipo_trabajo_placa');
                }
                if (Schema::hasColumn('alistamientos_vehiculos', 'cantidad_placas')) {
                    $table->dropColumn('cantidad_placas');
                }
            });
        }
    }
};

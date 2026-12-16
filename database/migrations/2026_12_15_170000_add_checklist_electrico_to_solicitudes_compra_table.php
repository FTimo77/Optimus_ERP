<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('solicitudes_compra_alistamiento')) {
            return;
        }

        Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'checklist_electrico_completado')) {
                $table->boolean('checklist_electrico_completado')
                    ->default(false)
                    ->after('servicio_completado_user_id');
            }

            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'checklist_electrico_datos')) {
                $table->json('checklist_electrico_datos')
                    ->nullable()
                    ->after('checklist_electrico_completado');
            }

            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'checklist_electrico_at')) {
                $table->timestamp('checklist_electrico_at')
                    ->nullable()
                    ->after('checklist_electrico_datos');
            }

            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'checklist_electrico_user_id')) {
                $table->unsignedBigInteger('checklist_electrico_user_id')
                    ->nullable()
                    ->after('checklist_electrico_at');
                $table->foreign('checklist_electrico_user_id', 'fk_sol_comp_elec_user')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('solicitudes_compra_alistamiento')) {
            return;
        }

        Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
            if (Schema::hasColumn('solicitudes_compra_alistamiento', 'checklist_electrico_user_id')) {
                $table->dropForeign('fk_sol_comp_elec_user');
                $table->dropColumn('checklist_electrico_user_id');
            }

            foreach ([
                'checklist_electrico_at',
                'checklist_electrico_datos',
                'checklist_electrico_completado',
            ] as $col) {
                if (Schema::hasColumn('solicitudes_compra_alistamiento', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

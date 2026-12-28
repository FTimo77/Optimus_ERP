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

        Schema::table('solicitudes_compra_alistamiento', static function (Blueprint $table): void {
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'desvinculado_logico')) {
                $table->boolean('desvinculado_logico')->default(false);
            }
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'motivo_desvinculacion')) {
                $table->string('motivo_desvinculacion', 100)->nullable();
            }
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'desvinculado_at')) {
                $table->timestamp('desvinculado_at')->nullable();
            }
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'disponible_bodega_permanente')) {
                $table->boolean('disponible_bodega_permanente')->default(false);
            }
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'modelo_referencia')) {
                $table->string('modelo_referencia', 150)->nullable();
            }
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'vehiculo_reasignado_id')) {
                $table->string('vehiculo_reasignado_id', 20)->nullable();
            }
        });

        Schema::table('solicitudes_compra_alistamiento', static function (Blueprint $table): void {
            if (! Schema::hasIndex('solicitudes_compra_alistamiento', ['desvinculado_logico'])) {
                $table->index('desvinculado_logico', 'sca_desvinculado_idx');
            }
            if (! Schema::hasIndex('solicitudes_compra_alistamiento', ['disponible_bodega_permanente'])) {
                $table->index('disponible_bodega_permanente', 'sca_disp_bodega_perm_idx');
            }
            if (! Schema::hasIndex('solicitudes_compra_alistamiento', ['modelo_referencia'])) {
                $table->index('modelo_referencia', 'sca_modelo_ref_idx');
            }
            if (! Schema::hasIndex('solicitudes_compra_alistamiento', ['vehiculo_reasignado_id'])) {
                $table->index('vehiculo_reasignado_id', 'sca_veh_reasignado_idx');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('solicitudes_compra_alistamiento')) {
            return;
        }

        $cols = array_values(array_filter([
            'vehiculo_reasignado_id',
            'modelo_referencia',
            'disponible_bodega_permanente',
            'desvinculado_at',
            'motivo_desvinculacion',
            'desvinculado_logico',
        ], static fn (string $c): bool => Schema::hasColumn('solicitudes_compra_alistamiento', $c)));

        if ($cols !== []) {
            Schema::table('solicitudes_compra_alistamiento', static function (Blueprint $table) use ($cols): void {
                $table->dropColumn($cols);
            });
        }
    }
};

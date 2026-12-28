<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('proveedores')) {
            return;
        }

        Schema::table('proveedores', function (Blueprint $table): void {
            if (! Schema::hasColumn('proveedores', 'retencion_ir_id')) {
                $table->unsignedBigInteger('retencion_ir_id')->nullable()->after('notaria_id');
                $table->foreign('retencion_ir_id', 'proveedores_ret_ir_fk')
                    ->references('id')
                    ->on('configuracion_retenciones')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('proveedores', 'retencion_iva_id')) {
                $table->unsignedBigInteger('retencion_iva_id')->nullable()->after('retencion_ir_id');
                $table->foreign('retencion_iva_id', 'proveedores_ret_iva_fk')
                    ->references('id')
                    ->on('configuracion_retenciones')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('proveedores')) {
            return;
        }

        Schema::table('proveedores', function (Blueprint $table): void {
            if (Schema::hasColumn('proveedores', 'retencion_iva_id')) {
                $table->dropForeign('proveedores_ret_iva_fk');
                $table->dropColumn('retencion_iva_id');
            }

            if (Schema::hasColumn('proveedores', 'retencion_ir_id')) {
                $table->dropForeign('proveedores_ret_ir_fk');
                $table->dropColumn('retencion_ir_id');
            }
        });
    }
};

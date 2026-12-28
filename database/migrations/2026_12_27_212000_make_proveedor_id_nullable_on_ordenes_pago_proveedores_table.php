<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ordenes_pago_proveedores') || ! Schema::hasColumn('ordenes_pago_proveedores', 'proveedor_id')) {
            return;
        }

        Schema::table('ordenes_pago_proveedores', static function (Blueprint $table): void {
            try {
                $table->dropForeign('opp_proveedor_fk');
            } catch (Throwable) {
                // Ignorar si la FK no existe con ese nombre
            }
        });

        Schema::table('ordenes_pago_proveedores', static function (Blueprint $table): void {
            $table->unsignedBigInteger('proveedor_id')->nullable()->change();
        });

        Schema::table('ordenes_pago_proveedores', static function (Blueprint $table): void {
            if (Schema::hasTable('proveedores')) {
                try {
                    $table->foreign('proveedor_id', 'opp_proveedor_fk')
                        ->references('id_proveedor')
                        ->on('proveedores')
                        ->nullOnDelete();
                } catch (Throwable) {
                    // Ignorar si la FK ya existe
                }
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ordenes_pago_proveedores') || ! Schema::hasColumn('ordenes_pago_proveedores', 'proveedor_id')) {
            return;
        }

        Schema::table('ordenes_pago_proveedores', static function (Blueprint $table): void {
            try {
                $table->dropForeign('opp_proveedor_fk');
            } catch (Throwable) {
                // Ignorar si la FK no existe
            }
        });
    }
};

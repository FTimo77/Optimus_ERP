<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ordenes_pago_proveedores')) {
            return;
        }

        Schema::table('ordenes_pago_proveedores', static function (Blueprint $table): void {
            if (! Schema::hasColumn('ordenes_pago_proveedores', 'asiento_contable_id')) {
                $table->unsignedBigInteger('asiento_contable_id')
                    ->nullable()
                    ->after('expediente_id');

                if (Schema::hasTable('asientos_contables')) {
                    $table->foreign('asiento_contable_id', 'opp_asiento_contable_fk')
                        ->references('id')
                        ->on('asientos_contables')
                        ->nullOnDelete();
                }
            }

            if (! Schema::hasColumn('ordenes_pago_proveedores', 'subtotal')) {
                $table->decimal('subtotal', 12, 2)
                    ->nullable()
                    ->after('concepto');
            }

            if (! Schema::hasColumn('ordenes_pago_proveedores', 'iva')) {
                $table->decimal('iva', 12, 2)
                    ->nullable()
                    ->after('subtotal');
            }

            if (! Schema::hasColumn('ordenes_pago_proveedores', 'retencion')) {
                $table->decimal('retencion', 12, 2)
                    ->nullable()
                    ->default(0)
                    ->after('iva');
            }

            if (! Schema::hasColumn('ordenes_pago_proveedores', 'categoria_pago')) {
                $table->string('categoria_pago', 40)
                    ->default('proveedor')
                    ->after('retencion');
                $table->index('categoria_pago', 'opp_categoria_pago_idx');
            }
        });

        if (
            Schema::hasColumn('ordenes_pago_proveedores', 'notaria_id')
            && Schema::hasColumn('ordenes_pago_proveedores', 'categoria_pago')
        ) {
            DB::table('ordenes_pago_proveedores')
                ->whereNotNull('notaria_id')
                ->where('categoria_pago', 'proveedor')
                ->update(['categoria_pago' => 'notaria']);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('ordenes_pago_proveedores')) {
            return;
        }

        Schema::table('ordenes_pago_proveedores', static function (Blueprint $table): void {
            if (Schema::hasColumn('ordenes_pago_proveedores', 'asiento_contable_id')) {
                try {
                    $table->dropForeign('opp_asiento_contable_fk');
                } catch (Throwable) {
                    // Ignorar si el índice/FK ya no existe
                }
                $table->dropColumn('asiento_contable_id');
            }

            if (Schema::hasColumn('ordenes_pago_proveedores', 'categoria_pago')) {
                try {
                    $table->dropIndex('opp_categoria_pago_idx');
                } catch (Throwable) {
                    // Ignorar si el índice ya no existe
                }
                $table->dropColumn('categoria_pago');
            }

            foreach (['retencion', 'iva', 'subtotal'] as $col) {
                if (Schema::hasColumn('ordenes_pago_proveedores', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

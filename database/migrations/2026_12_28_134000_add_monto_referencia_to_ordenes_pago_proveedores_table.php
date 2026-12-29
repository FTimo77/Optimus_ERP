<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ordenes_pago_proveedores') || Schema::hasColumn('ordenes_pago_proveedores', 'monto_referencia')) {
            return;
        }

        Schema::table('ordenes_pago_proveedores', static function (Blueprint $table): void {
            $table->decimal('monto_referencia', 10, 2)->nullable()->after('monto');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ordenes_pago_proveedores') || ! Schema::hasColumn('ordenes_pago_proveedores', 'monto_referencia')) {
            return;
        }

        Schema::table('ordenes_pago_proveedores', static function (Blueprint $table): void {
            $table->dropColumn('monto_referencia');
        });
    }
};

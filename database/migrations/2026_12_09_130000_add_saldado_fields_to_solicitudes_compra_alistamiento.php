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
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'proveedor_id')) {
                $table->unsignedBigInteger('proveedor_id')->nullable()->after('tipo_orden')->index();
                $table->foreign('proveedor_id')
                    ->references('id_proveedor')
                    ->on('proveedores')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'monto_final')) {
                $table->decimal('monto_final', 10, 2)->nullable()->after('monto_estimado');
            }
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'numero_factura')) {
                $table->string('numero_factura', 80)->nullable()->after('monto_final');
            }
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'ruta_factura')) {
                $table->string('ruta_factura', 255)->nullable()->after('numero_factura');
            }
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'ruta_comprobante')) {
                $table->string('ruta_comprobante', 255)->nullable()->after('ruta_factura');
            }
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'saldado_por_user_id')) {
                $table->unsignedBigInteger('saldado_por_user_id')->nullable()->after('ruta_comprobante')->index();
                $table->foreign('saldado_por_user_id')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'fecha_saldado')) {
                $table->timestamp('fecha_saldado')->nullable()->after('saldado_por_user_id');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('solicitudes_compra_alistamiento')) {
            return;
        }

        Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
            if (Schema::hasColumn('solicitudes_compra_alistamiento', 'saldado_por_user_id')) {
                $table->dropForeign(['saldado_por_user_id']);
            }
            foreach (['monto_final', 'numero_factura', 'ruta_factura', 'ruta_comprobante', 'saldado_por_user_id', 'fecha_saldado'] as $col) {
                if (Schema::hasColumn('solicitudes_compra_alistamiento', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

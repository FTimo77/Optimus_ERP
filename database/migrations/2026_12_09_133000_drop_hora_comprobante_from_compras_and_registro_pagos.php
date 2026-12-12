<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('solicitudes_compra_alistamiento') && Schema::hasColumn('solicitudes_compra_alistamiento', 'hora_comprobante')) {
            Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                $table->dropColumn('hora_comprobante');
            });
        }

        if (Schema::hasTable('registro_pagos') && Schema::hasColumn('registro_pagos', 'hora_comprobante')) {
            Schema::table('registro_pagos', function (Blueprint $table): void {
                $table->dropColumn('hora_comprobante');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('solicitudes_compra_alistamiento') && ! Schema::hasColumn('solicitudes_compra_alistamiento', 'hora_comprobante')) {
            Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                $table->string('hora_comprobante', 15)->nullable()->after('fecha_comprobante');
            });
        }

        if (Schema::hasTable('registro_pagos') && ! Schema::hasColumn('registro_pagos', 'hora_comprobante')) {
            Schema::table('registro_pagos', function (Blueprint $table): void {
                $table->string('hora_comprobante', 15)->nullable()->after('fecha_comprobante');
            });
        }
    }
};

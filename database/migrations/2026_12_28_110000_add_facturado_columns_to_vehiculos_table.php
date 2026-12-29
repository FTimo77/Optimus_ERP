<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vehiculos')) {
            return;
        }

        Schema::table('vehiculos', function (Blueprint $table): void {
            if (! Schema::hasColumn('vehiculos', 'facturado')) {
                $table->boolean('facturado')->default(true)->index();
            }

            if (! Schema::hasColumn('vehiculos', 'fecha_facturacion')) {
                $table->timestamp('fecha_facturacion')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('vehiculos')) {
            return;
        }

        Schema::table('vehiculos', function (Blueprint $table): void {
            if (Schema::hasColumn('vehiculos', 'fecha_facturacion')) {
                $table->dropColumn('fecha_facturacion');
            }

            if (Schema::hasColumn('vehiculos', 'facturado')) {
                $table->dropIndex(['facturado']);
                $table->dropColumn('facturado');
            }
        });
    }
};

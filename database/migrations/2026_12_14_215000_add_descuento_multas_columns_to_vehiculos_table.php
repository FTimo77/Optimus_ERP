<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehiculos', function (Blueprint $table) {
            if (! Schema::hasColumn('vehiculos', 'tiene_descuento_multas')) {
                $table->boolean('tiene_descuento_multas')
                    ->default(false)
                    ->after('costo_adquisicion');
            }

            if (! Schema::hasColumn('vehiculos', 'descuento_multas')) {
                $table->decimal('descuento_multas', 10, 2)
                    ->default(0.00)
                    ->after('tiene_descuento_multas');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vehiculos', function (Blueprint $table) {
            if (Schema::hasColumn('vehiculos', 'descuento_multas')) {
                $table->dropColumn('descuento_multas');
            }

            if (Schema::hasColumn('vehiculos', 'tiene_descuento_multas')) {
                $table->dropColumn('tiene_descuento_multas');
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehiculos', function (Blueprint $table) {
            if (! Schema::hasColumn('vehiculos', 'ya_en_concesionario')) {
                $table->boolean('ya_en_concesionario')
                    ->default(false)
                    ->after('contrato_posesion_user_id');
            }
        });

        Schema::table('alistamientos_vehiculos', function (Blueprint $table) {
            if (! Schema::hasColumn('alistamientos_vehiculos', 'ya_en_concesionario')) {
                $table->boolean('ya_en_concesionario')
                    ->default(false)
                    ->after('estado');
            }
        });
    }

    public function down(): void
    {
        Schema::table('alistamientos_vehiculos', function (Blueprint $table) {
            if (Schema::hasColumn('alistamientos_vehiculos', 'ya_en_concesionario')) {
                $table->dropColumn('ya_en_concesionario');
            }
        });

        Schema::table('vehiculos', function (Blueprint $table) {
            if (Schema::hasColumn('vehiculos', 'ya_en_concesionario')) {
                $table->dropColumn('ya_en_concesionario');
            }
        });
    }
};

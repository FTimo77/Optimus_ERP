<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pagos_vehiculos', function (Blueprint $table) {
            if (! Schema::hasColumn('pagos_vehiculos', 'beneficiario')) {
                $table->string('beneficiario', 180)
                    ->nullable()
                    ->after('nombre_pagador');
            }
        });
    }

    public function down(): void
    {
        Schema::table('pagos_vehiculos', function (Blueprint $table) {
            if (Schema::hasColumn('pagos_vehiculos', 'beneficiario')) {
                $table->dropColumn('beneficiario');
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('alistamientos_vehiculos')) {
            return;
        }

        Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
            if (! Schema::hasColumn('alistamientos_vehiculos', 'prioridad')) {
                $table->string('prioridad', 20)->default('media')->after('estado')->index();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('alistamientos_vehiculos')) {
            return;
        }

        Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
            if (Schema::hasColumn('alistamientos_vehiculos', 'prioridad')) {
                $table->dropColumn('prioridad');
            }
        });
    }
};

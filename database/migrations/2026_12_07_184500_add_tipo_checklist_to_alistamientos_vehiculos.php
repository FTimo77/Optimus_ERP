<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('alistamientos_vehiculos', 'tipo_checklist')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                $table->string('tipo_checklist', 20)->nullable()->after('prioridad');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('alistamientos_vehiculos', 'tipo_checklist')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                $table->dropColumn('tipo_checklist');
            });
        }
    }
};

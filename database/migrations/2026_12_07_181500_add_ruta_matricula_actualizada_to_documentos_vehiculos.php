<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('documentos_vehiculos')) {
            return;
        }

        Schema::table('documentos_vehiculos', function (Blueprint $table): void {
            if (! Schema::hasColumn('documentos_vehiculos', 'ruta_matricula_actualizada_pdf')) {
                $table->string('ruta_matricula_actualizada_pdf')->nullable()->after('ruta_matricula');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('documentos_vehiculos')) {
            return;
        }

        Schema::table('documentos_vehiculos', function (Blueprint $table): void {
            if (Schema::hasColumn('documentos_vehiculos', 'ruta_matricula_actualizada_pdf')) {
                $table->dropColumn('ruta_matricula_actualizada_pdf');
            }
        });
    }
};

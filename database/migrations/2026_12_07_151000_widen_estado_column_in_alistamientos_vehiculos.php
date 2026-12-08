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
            if (Schema::hasColumn('alistamientos_vehiculos', 'estado')) {
                $table->string('estado', 50)->default('pendiente')->change();
            }
        });
    }

    public function down(): void
    {
        // No se recorta la longitud de estado para evitar truncar valores existentes.
    }
};

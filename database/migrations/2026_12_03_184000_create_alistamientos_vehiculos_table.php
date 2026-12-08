<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('alistamientos_vehiculos')) {
            Schema::create('alistamientos_vehiculos', function (Blueprint $table): void {
                $table->id('id_alistamiento');
                $table->string('id_vehiculo', 20)->unique();
                $table->foreignId('user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->string('estado', 30)->default('pendiente')->index();
                $table->json('checklist_verificacion')->nullable();
                $table->text('observaciones')->nullable();
                $table->timestamp('fecha_inicio')->nullable();
                $table->timestamp('fecha_finalizacion')->nullable();
                $table->timestamps();

                $table->foreign('id_vehiculo')
                    ->references('id_vehiculo')
                    ->on('vehiculos')
                    ->onDelete('cascade');
            });
        }

        if (Schema::hasTable('estado_vehiculos')) {
            foreach (['En Alistamiento', 'Disponible'] as $estadoNombre) {
                $existe = DB::table('estado_vehiculos')
                    ->where('nombre', $estadoNombre)
                    ->exists();

                if (! $existe) {
                    DB::table('estado_vehiculos')->insert([
                        'nombre' => $estadoNombre,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('alistamientos_vehiculos');
    }
};

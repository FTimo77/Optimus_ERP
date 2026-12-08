<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bodega_elementos')) {
            return;
        }

        Schema::create('bodega_elementos', function (Blueprint $table): void {
            $table->id();
            $table->string('id_vehiculo', 20)->index();
            $table->unsignedBigInteger('solicitud_recepcion_id')->nullable()->index();
            $table->string('codigo_interno', 50)->nullable();
            $table->string('nombre', 120);
            $table->string('categoria', 80)->default('Herramienta Vehicular');
            $table->unsignedInteger('cantidad')->default(1);
            $table->string('estado_fisico', 30)->default('Bueno');
            $table->string('ubicacion_bodega', 100)->nullable();
            $table->boolean('en_custodia')->default(true)->index();
            $table->text('observaciones')->nullable();
            $table->timestamps();

            $table->foreign('id_vehiculo')
                ->references('id_vehiculo')
                ->on('vehiculos')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();

            $table->foreign('solicitud_recepcion_id')
                ->references('id')
                ->on('bodega_solicitudes_recepcion')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bodega_elementos');
    }
};

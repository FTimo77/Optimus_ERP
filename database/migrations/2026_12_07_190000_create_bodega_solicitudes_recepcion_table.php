<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bodega_solicitudes_recepcion')) {
            return;
        }

        Schema::create('bodega_solicitudes_recepcion', function (Blueprint $table): void {
            $table->id();
            $table->string('id_vehiculo', 20)->index();
            $table->unsignedBigInteger('orden_alistamiento_id')->nullable()->index();
            $table->unsignedBigInteger('conductor_user_id')->index();
            $table->unsignedBigInteger('bodeguero_user_id')->nullable()->index();
            $table->string('estado', 30)->default('pendiente')->index();
            $table->json('items_reportados');
            $table->text('observaciones_conductor')->nullable();
            $table->text('observaciones_bodega')->nullable();
            $table->timestamp('fecha_recepcion')->nullable();
            $table->timestamps();

            $table->foreign('id_vehiculo')
                ->references('id_vehiculo')
                ->on('vehiculos')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();

            $table->foreign('orden_alistamiento_id')
                ->references('id_alistamiento')
                ->on('alistamientos_vehiculos')
                ->nullOnDelete();

            $table->foreign('conductor_user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            $table->foreign('bodeguero_user_id')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bodega_solicitudes_recepcion');
    }
};

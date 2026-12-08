<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bodega_kardex')) {
            return;
        }

        Schema::create('bodega_kardex', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('bodega_elemento_id')->nullable()->index();
            $table->string('id_vehiculo', 20)->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('tipo_movimiento', 60)->index();
            $table->unsignedInteger('cantidad')->default(1);
            $table->unsignedInteger('stock_anterior')->default(0);
            $table->unsignedInteger('stock_nuevo')->default(1);
            $table->text('motivo');
            $table->timestamps();

            $table->foreign('bodega_elemento_id')
                ->references('id')
                ->on('bodega_elementos')
                ->nullOnDelete();

            $table->foreign('id_vehiculo')
                ->references('id_vehiculo')
                ->on('vehiculos')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();

            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bodega_kardex');
    }
};

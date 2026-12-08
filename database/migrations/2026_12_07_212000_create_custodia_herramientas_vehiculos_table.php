<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bodega_elementos') && ! Schema::hasColumn('bodega_elementos', 'ubicacion_actual')) {
            Schema::table('bodega_elementos', function (Blueprint $table): void {
                $table->string('ubicacion_actual', 80)->default('En Bodega')->after('ubicacion_bodega');
            });
        }

        if (Schema::hasTable('custodia_herramientas_vehiculos')) {
            return;
        }

        Schema::create('custodia_herramientas_vehiculos', function (Blueprint $table): void {
            $table->id();
            $table->string('id_vehiculo', 20)->index();
            $table->string('estado', 30)->default('pendiente_recepcion')->index();
            $table->unsignedBigInteger('usuario_entrega_id')->index();
            $table->unsignedBigInteger('usuario_recepcion_id')->nullable()->index();
            $table->unsignedBigInteger('patio_destino_id')->nullable()->index();
            $table->json('elementos_ids');
            $table->json('elementos_recibidos_ids')->nullable();
            $table->text('observacion')->nullable();
            $table->text('observacion_recepcion')->nullable();
            $table->timestamp('solicitado_en')->nullable();
            $table->timestamp('recibido_en')->nullable();
            $table->timestamps();

            $table->foreign('id_vehiculo')
                ->references('id_vehiculo')
                ->on('vehiculos')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();

            $table->foreign('usuario_entrega_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            $table->foreign('usuario_recepcion_id')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            $table->foreign('patio_destino_id')
                ->references('id_patio')
                ->on('patios')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custodia_herramientas_vehiculos');

        if (Schema::hasTable('bodega_elementos') && Schema::hasColumn('bodega_elementos', 'ubicacion_actual')) {
            Schema::table('bodega_elementos', function (Blueprint $table): void {
                $table->dropColumn('ubicacion_actual');
            });
        }
    }
};

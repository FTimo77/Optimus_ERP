<?php

use App\Models\Estado_vehiculo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('solicitudes_anulacion_vehiculo')) {
            Schema::create('solicitudes_anulacion_vehiculo', static function (Blueprint $table): void {
                $table->id();
                $table->string('id_vehiculo', 20);
                $table->unsignedBigInteger('solicitado_por_user_id');
                $table->text('motivo');
                $table->string('estado', 40)->default('pendiente_contabilidad')->index('sav_estado_idx');
                $table->unsignedBigInteger('aprobado_contabilidad_user_id')->nullable();
                $table->timestamp('aprobado_contabilidad_at')->nullable();
                $table->unsignedBigInteger('aprobado_admin_user_id')->nullable();
                $table->timestamp('aprobado_admin_at')->nullable();
                $table->unsignedBigInteger('rechazado_por_user_id')->nullable();
                $table->text('observacion_rechazo')->nullable();
                $table->timestamps();

                $table->index(['id_vehiculo', 'estado'], 'sav_vehiculo_estado_idx');
                $table->foreign('id_vehiculo', 'sav_vehiculo_fk')
                    ->references('id_vehiculo')
                    ->on('vehiculos')
                    ->cascadeOnDelete();
                $table->foreign('solicitado_por_user_id', 'sav_solicitante_fk')
                    ->references('id')
                    ->on('users')
                    ->restrictOnDelete();
                $table->foreign('aprobado_contabilidad_user_id', 'sav_aprob_cont_fk')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
                $table->foreign('aprobado_admin_user_id', 'sav_aprob_admin_fk')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
                $table->foreign('rechazado_por_user_id', 'sav_rechazo_fk')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            });
        }

        if (Schema::hasTable('estado_vehiculos')) {
            Estado_vehiculo::firstOrCreate(['nombre' => 'Inactivo']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitudes_anulacion_vehiculo');
    }
};

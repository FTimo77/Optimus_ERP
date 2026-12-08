<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                if (! Schema::hasColumn('alistamientos_vehiculos', 'checklist_sencillo')) {
                    $table->json('checklist_sencillo')->nullable()->after('checklist_verificacion');
                }
                if (! Schema::hasColumn('alistamientos_vehiculos', 'checklist_completo')) {
                    $table->json('checklist_completo')->nullable()->after('checklist_sencillo');
                }
                if (! Schema::hasColumn('alistamientos_vehiculos', 'fotos_recepcion')) {
                    $table->json('fotos_recepcion')->nullable()->after('checklist_completo');
                }
                if (! Schema::hasColumn('alistamientos_vehiculos', 'fecha_recepcion_fisica')) {
                    $table->timestamp('fecha_recepcion_fisica')->nullable()->after('retiro_confirmado_en');
                }
            });
        }

        if (! Schema::hasTable('solicitudes_compra_alistamiento')) {
            Schema::create('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                $table->id();
                $table->string('id_vehiculo', 20)->nullable()->index();
                $table->string('placa_referencia', 20)->index();
                $table->unsignedBigInteger('id_alistamiento')->nullable()->index();
                $table->foreignId('solicitante_user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->json('items_faltantes');
                $table->text('observaciones')->nullable();
                $table->string('estado', 30)->default('pendiente')->index();
                $table->timestamps();

                $table->foreign('id_vehiculo')
                    ->references('id_vehiculo')
                    ->on('vehiculos')
                    ->onDelete('cascade');

                $table->foreign('id_alistamiento')
                    ->references('id_alistamiento')
                    ->on('alistamientos_vehiculos')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitudes_compra_alistamiento');

        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                foreach (['checklist_sencillo', 'checklist_completo', 'fotos_recepcion', 'fecha_recepcion_fisica'] as $col) {
                    if (Schema::hasColumn('alistamientos_vehiculos', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};

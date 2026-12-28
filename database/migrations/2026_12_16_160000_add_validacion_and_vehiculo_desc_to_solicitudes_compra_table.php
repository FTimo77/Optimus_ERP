<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('solicitudes_compra_alistamiento')) {
            return;
        }

        if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'validacion_documento_id')) {
            Schema::table('solicitudes_compra_alistamiento', static function (Blueprint $table): void {
                $table->unsignedBigInteger('validacion_documento_id')
                    ->nullable()
                    ->after('id_alistamiento')
                    ->index();

                if (Schema::hasTable('validacion_documentos')) {
                    $table->foreign('validacion_documento_id')
                        ->references('id')
                        ->on('validacion_documentos')
                        ->nullOnDelete();
                }
            });
        }

        if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'vehiculo_descripcion')) {
            Schema::table('solicitudes_compra_alistamiento', static function (Blueprint $table): void {
                $table->string('vehiculo_descripcion', 255)
                    ->nullable()
                    ->after('placa_referencia');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('solicitudes_compra_alistamiento')) {
            return;
        }

        Schema::table('solicitudes_compra_alistamiento', static function (Blueprint $table): void {
            if (Schema::hasColumn('solicitudes_compra_alistamiento', 'validacion_documento_id')) {
                try {
                    $table->dropForeign(['validacion_documento_id']);
                } catch (Throwable) {
                    // Ignorar si la FK no existe en SQLite o ya fue eliminada
                }
                $table->dropColumn('validacion_documento_id');
            }

            if (Schema::hasColumn('solicitudes_compra_alistamiento', 'vehiculo_descripcion')) {
                $table->dropColumn('vehiculo_descripcion');
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vehiculos')) {
            return;
        }

        Schema::table('vehiculos', function (Blueprint $table): void {
            if (! Schema::hasColumn('vehiculos', 'traspaso_propietario_verificado')) {
                $table->boolean('traspaso_propietario_verificado')->default(false)->after('observacion_llaves');
            }
            if (! Schema::hasColumn('vehiculos', 'traspaso_verificado_at')) {
                $table->timestamp('traspaso_verificado_at')->nullable()->after('traspaso_propietario_verificado');
            }
            if (! Schema::hasColumn('vehiculos', 'traspaso_verificado_por_user_id')) {
                $table->unsignedBigInteger('traspaso_verificado_por_user_id')->nullable()->after('traspaso_verificado_at');
                $table->foreign('traspaso_verificado_por_user_id', 'vehiculos_traspaso_verif_user_fk')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('vehiculos', 'ultimo_propietario_consultado')) {
                $table->string('ultimo_propietario_consultado', 180)->nullable()->after('traspaso_verificado_por_user_id');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('vehiculos')) {
            return;
        }

        Schema::table('vehiculos', function (Blueprint $table): void {
            if (Schema::hasColumn('vehiculos', 'traspaso_verificado_por_user_id')) {
                try {
                    $table->dropForeign('vehiculos_traspaso_verif_user_fk');
                } catch (Throwable) {
                    // Ignorar si el índice FK no existe en SQLite/entorno previo
                }
            }

            $cols = array_filter(
                [
                    'traspaso_propietario_verificado',
                    'traspaso_verificado_at',
                    'traspaso_verificado_por_user_id',
                    'ultimo_propietario_consultado',
                ],
                static fn (string $c): bool => Schema::hasColumn('vehiculos', $c),
            );
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};

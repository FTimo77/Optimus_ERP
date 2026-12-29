<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('movimientos_vehiculos') || ! Schema::hasColumn('movimientos_vehiculos', 'id_usuario')) {
            return;
        }

        $esSqlite = Schema::getConnection()->getDriverName() === 'sqlite';

        if (! $esSqlite) {
            try {
                Schema::table('movimientos_vehiculos', static function (Blueprint $table): void {
                    $table->dropForeign(['id_usuario']);
                });
            } catch (Throwable) {
                // Ignorar si no existe la FK estándar
            }
        }

        Schema::table('movimientos_vehiculos', static function (Blueprint $table): void {
            $table->unsignedBigInteger('id_usuario')->nullable()->change();
        });

        if (! $esSqlite && Schema::hasTable('users')) {
            try {
                Schema::table('movimientos_vehiculos', static function (Blueprint $table): void {
                    $table->foreign('id_usuario')
                        ->references('id')
                        ->on('users')
                        ->nullOnDelete();
                });
            } catch (Throwable) {
                // Ignorar si la FK ya existe
            }
        }
    }

    public function down(): void
    {
        // Reversible solo si no existen registros con id_usuario NULL
    }
};

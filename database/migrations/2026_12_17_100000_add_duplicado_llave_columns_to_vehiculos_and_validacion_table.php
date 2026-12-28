<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['vehiculos', 'validacion_documentos'] as $tabla) {
            if (! Schema::hasTable($tabla)) {
                continue;
            }

            if (! Schema::hasColumn($tabla, 'recibio_duplicado')) {
                Schema::table($tabla, static function (Blueprint $table): void {
                    $table->boolean('recibio_duplicado')->default(false);
                });
            }

            if (! Schema::hasColumn($tabla, 'tiene_segunda_llave')) {
                Schema::table($tabla, static function (Blueprint $table): void {
                    $table->boolean('tiene_segunda_llave')->default(false);
                });
            }

            if (! Schema::hasColumn($tabla, 'estado_duplicado_llave')) {
                Schema::table($tabla, static function (Blueprint $table): void {
                    $table->string('estado_duplicado_llave', 30)->nullable()->index();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['vehiculos', 'validacion_documentos'] as $tabla) {
            if (! Schema::hasTable($tabla)) {
                continue;
            }

            $columnas = array_values(array_filter(
                ['estado_duplicado_llave', 'tiene_segunda_llave', 'recibio_duplicado'],
                static fn (string $col): bool => Schema::hasColumn($tabla, $col),
            ));

            if ($columnas !== []) {
                Schema::table($tabla, static function (Blueprint $table) use ($columnas): void {
                    $table->dropColumn($columnas);
                });
            }
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehiculos', function (Blueprint $table): void {
            if (! Schema::hasColumn('vehiculos', 'cantidad_llaves_confirmadas')) {
                $table->unsignedTinyInteger('cantidad_llaves_confirmadas')->default(0)->after('lugar_retiro');
            }
            if (! Schema::hasColumn('vehiculos', 'llaves_en_posesion')) {
                $table->boolean('llaves_en_posesion')->default(false)->after('cantidad_llaves_confirmadas');
            }
            if (! Schema::hasColumn('vehiculos', 'cantidad_llaves_fisicas')) {
                $table->unsignedTinyInteger('cantidad_llaves_fisicas')->default(0)->after('llaves_en_posesion');
            }
            if (! Schema::hasColumn('vehiculos', 'fecha_recepcion_llaves')) {
                $table->timestamp('fecha_recepcion_llaves')->nullable()->after('cantidad_llaves_fisicas');
            }
            if (! Schema::hasColumn('vehiculos', 'observacion_llaves')) {
                $table->string('observacion_llaves', 500)->nullable()->after('fecha_recepcion_llaves');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vehiculos', function (Blueprint $table): void {
            $columnas = array_values(array_filter([
                'cantidad_llaves_confirmadas',
                'llaves_en_posesion',
                'cantidad_llaves_fisicas',
                'fecha_recepcion_llaves',
                'observacion_llaves',
            ], static fn (string $col): bool => Schema::hasColumn('vehiculos', $col)));

            if ($columnas !== []) {
                $table->dropColumn($columnas);
            }
        });
    }
};

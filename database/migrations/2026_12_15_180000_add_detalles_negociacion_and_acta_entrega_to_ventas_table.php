<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ventas')) {
            return;
        }

        if (! Schema::hasColumn('ventas', 'detalles_negociacion')) {
            Schema::table('ventas', static function (Blueprint $table): void {
                $table->text('detalles_negociacion')->nullable()->after('ruta_constancia_generada');
            });
        }

        if (! Schema::hasColumn('ventas', 'ruta_acta_entrega')) {
            Schema::table('ventas', static function (Blueprint $table): void {
                $table->string('ruta_acta_entrega', 255)->nullable()->after('detalles_negociacion');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('ventas')) {
            return;
        }

        $columnas = array_values(array_filter(
            ['ruta_acta_entrega', 'detalles_negociacion'],
            static fn (string $col): bool => Schema::hasColumn('ventas', $col),
        ));

        if ($columnas !== []) {
            Schema::table('ventas', static function (Blueprint $table) use ($columnas): void {
                $table->dropColumn($columnas);
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('validacion_documentos', function (Blueprint $table): void {
            if (! Schema::hasColumn('validacion_documentos', 'ruta_revision')) {
                $table->string('ruta_revision')->nullable()->after('ruta_cuv');
            }

            if (! Schema::hasColumn('validacion_documentos', 'fecha_ultima_revision_manual')) {
                $table->date('fecha_ultima_revision_manual')->nullable()->after('ruta_revision');
            }

            if (! Schema::hasColumn('validacion_documentos', 'cantidad_llaves_confirmadas')) {
                $table->unsignedTinyInteger('cantidad_llaves_confirmadas')->nullable()->after('fecha_ultima_revision_manual');
            }
        });
    }

    public function down(): void
    {
        Schema::table('validacion_documentos', function (Blueprint $table): void {
            $columnas = array_values(array_filter(
                ['ruta_revision', 'fecha_ultima_revision_manual', 'cantidad_llaves_confirmadas'],
                static fn (string $col): bool => Schema::hasColumn('validacion_documentos', $col),
            ));

            if ($columnas !== []) {
                $table->dropColumn($columnas);
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('validacion_documentos')) {
            Schema::table('validacion_documentos', function (Blueprint $table): void {
                if (! Schema::hasColumn('validacion_documentos', 'lugar_matricula')) {
                    $table->string('lugar_matricula', 180)->nullable()->after('placa');
                }
                if (! Schema::hasColumn('validacion_documentos', 'lugar_matricula_cuv')) {
                    $table->string('lugar_matricula_cuv', 180)->nullable()->after('lugar_matricula');
                }
                if (! Schema::hasColumn('validacion_documentos', 'lugar_emision_cuv')) {
                    $table->string('lugar_emision_cuv', 180)->nullable()->after('lugar_matricula_cuv');
                }
            });
        }

        if (Schema::hasTable('vehiculos')) {
            Schema::table('vehiculos', function (Blueprint $table): void {
                if (! Schema::hasColumn('vehiculos', 'lugar_matricula')) {
                    $table->string('lugar_matricula', 180)->nullable()->after('lugar_revision');
                }
                if (! Schema::hasColumn('vehiculos', 'lugar_matricula_cuv')) {
                    $table->string('lugar_matricula_cuv', 180)->nullable()->after('lugar_matricula');
                }
                if (! Schema::hasColumn('vehiculos', 'lugar_emision_cuv')) {
                    $table->string('lugar_emision_cuv', 180)->nullable()->after('lugar_matricula_cuv');
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['validacion_documentos', 'vehiculos'] as $tabla) {
            if (! Schema::hasTable($tabla)) {
                continue;
            }

            Schema::table($tabla, function (Blueprint $table) use ($tabla): void {
                $cols = array_filter(
                    ['lugar_matricula', 'lugar_matricula_cuv', 'lugar_emision_cuv'],
                    static fn (string $c): bool => Schema::hasColumn($tabla, $c),
                );
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};

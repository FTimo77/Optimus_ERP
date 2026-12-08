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
            if (! Schema::hasColumn('vehiculos', 'ultimo_anio_matricula_pagada')) {
                $table->unsignedSmallInteger('ultimo_anio_matricula_pagada')
                    ->nullable()
                    ->after('ruta_matricula');
            }

            if (! Schema::hasColumn('vehiculos', 'matricula_pagada_en')) {
                $table->timestamp('matricula_pagada_en')
                    ->nullable()
                    ->after('ultimo_anio_matricula_pagada');
            }

            if (! Schema::hasColumn('vehiculos', 'matricula_caducada_notificada_anio')) {
                $table->unsignedSmallInteger('matricula_caducada_notificada_anio')
                    ->nullable()
                    ->after('matricula_pagada_en');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('vehiculos')) {
            return;
        }

        Schema::table('vehiculos', function (Blueprint $table): void {
            $columnas = array_values(array_filter(
                ['ultimo_anio_matricula_pagada', 'matricula_pagada_en', 'matricula_caducada_notificada_anio'],
                static fn (string $col): bool => Schema::hasColumn('vehiculos', $col),
            ));

            if ($columnas !== []) {
                $table->dropColumn($columnas);
            }
        });
    }
};

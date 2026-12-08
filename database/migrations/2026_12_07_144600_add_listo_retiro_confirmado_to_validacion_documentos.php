<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('validacion_documentos')) {
            return;
        }

        Schema::table('validacion_documentos', function (Blueprint $table): void {
            if (! Schema::hasColumn('validacion_documentos', 'listo_retiro_confirmado_por')) {
                $table->foreignId('listo_retiro_confirmado_por')
                    ->nullable()
                    ->after('firmas_actualizado_en')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('validacion_documentos', 'listo_retiro_confirmado_en')) {
                $table->timestamp('listo_retiro_confirmado_en')
                    ->nullable()
                    ->after('listo_retiro_confirmado_por');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('validacion_documentos')) {
            return;
        }

        Schema::table('validacion_documentos', function (Blueprint $table): void {
            if (Schema::hasColumn('validacion_documentos', 'listo_retiro_confirmado_por')) {
                $table->dropConstrainedForeignId('listo_retiro_confirmado_por');
            }

            if (Schema::hasColumn('validacion_documentos', 'listo_retiro_confirmado_en')) {
                $table->dropColumn('listo_retiro_confirmado_en');
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('validacion_documentos', function (Blueprint $table) {
            if (! Schema::hasColumn('validacion_documentos', 'checklist_recepcion_completado')) {
                $table->boolean('checklist_recepcion_completado')
                    ->default(false)
                    ->after('estado_revision');
            }

            if (! Schema::hasColumn('validacion_documentos', 'checklist_recepcion_at')) {
                $table->timestamp('checklist_recepcion_at')
                    ->nullable()
                    ->after('checklist_recepcion_completado');
            }

            if (! Schema::hasColumn('validacion_documentos', 'checklist_recepcion_user_id')) {
                $table->foreignId('checklist_recepcion_user_id')
                    ->nullable()
                    ->after('checklist_recepcion_at')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('validacion_documentos', 'checklist_recepcion_datos')) {
                $table->json('checklist_recepcion_datos')
                    ->nullable()
                    ->after('checklist_recepcion_user_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('validacion_documentos', function (Blueprint $table) {
            if (Schema::hasColumn('validacion_documentos', 'checklist_recepcion_datos')) {
                $table->dropColumn('checklist_recepcion_datos');
            }
            if (Schema::hasColumn('validacion_documentos', 'checklist_recepcion_user_id')) {
                $table->dropConstrainedForeignId('checklist_recepcion_user_id');
            }
            if (Schema::hasColumn('validacion_documentos', 'checklist_recepcion_at')) {
                $table->dropColumn('checklist_recepcion_at');
            }
            if (Schema::hasColumn('validacion_documentos', 'checklist_recepcion_completado')) {
                $table->dropColumn('checklist_recepcion_completado');
            }
        });
    }
};

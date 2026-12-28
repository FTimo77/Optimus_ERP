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

        Schema::table('validacion_documentos', static function (Blueprint $table): void {
            if (! Schema::hasColumn('validacion_documentos', 'checklist_docs_fisicos_enviado')) {
                $table->boolean('checklist_docs_fisicos_enviado')->default(false);
            }
            if (! Schema::hasColumn('validacion_documentos', 'checklist_docs_fisicos_enviado_at')) {
                $table->timestamp('checklist_docs_fisicos_enviado_at')->nullable();
            }
            if (! Schema::hasColumn('validacion_documentos', 'checklist_docs_fisicos_enviado_user_id')) {
                $table->unsignedBigInteger('checklist_docs_fisicos_enviado_user_id')->nullable();
                if (Schema::hasTable('users')) {
                    $table->foreign('checklist_docs_fisicos_enviado_user_id', 'vd_docs_fisicos_user_fk')
                        ->references('id')
                        ->on('users')
                        ->nullOnDelete();
                }
            }
            if (! Schema::hasColumn('validacion_documentos', 'checklist_docs_fisicos_datos')) {
                $table->json('checklist_docs_fisicos_datos')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('validacion_documentos')) {
            return;
        }

        Schema::table('validacion_documentos', static function (Blueprint $table): void {
            if (Schema::hasColumn('validacion_documentos', 'checklist_docs_fisicos_enviado_user_id')) {
                try {
                    $table->dropForeign('vd_docs_fisicos_user_fk');
                } catch (Throwable) {
                    // Ignorar si no existe en SQLite
                }
            }

            $cols = array_values(array_filter([
                'checklist_docs_fisicos_datos',
                'checklist_docs_fisicos_enviado_user_id',
                'checklist_docs_fisicos_enviado_at',
                'checklist_docs_fisicos_enviado',
            ], static fn (string $c): bool => Schema::hasColumn('validacion_documentos', $c)));

            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};

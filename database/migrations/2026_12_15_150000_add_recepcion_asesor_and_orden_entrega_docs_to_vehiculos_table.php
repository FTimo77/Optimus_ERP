<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehiculos', function (Blueprint $table) {
            if (! Schema::hasColumn('vehiculos', 'llaves_recibidas_asesor')) {
                $table->unsignedTinyInteger('llaves_recibidas_asesor')
                    ->default(0)
                    ->after('ya_en_concesionario');
            }

            if (! Schema::hasColumn('vehiculos', 'documentos_recibidos_asesor')) {
                $table->json('documentos_recibidos_asesor')
                    ->nullable()
                    ->after('llaves_recibidas_asesor');
            }

            if (! Schema::hasColumn('vehiculos', 'checklist_recepcion_asesor_user_id')) {
                $table->foreignId('checklist_recepcion_asesor_user_id')
                    ->nullable()
                    ->after('documentos_recibidos_asesor')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('vehiculos', 'checklist_recepcion_asesor_at')) {
                $table->timestamp('checklist_recepcion_asesor_at')
                    ->nullable()
                    ->after('checklist_recepcion_asesor_user_id');
            }

            if (! Schema::hasColumn('vehiculos', 'orden_entrega_docs_generada')) {
                $table->boolean('orden_entrega_docs_generada')
                    ->default(false)
                    ->after('checklist_recepcion_asesor_at');
            }

            if (! Schema::hasColumn('vehiculos', 'orden_entrega_docs_at')) {
                $table->timestamp('orden_entrega_docs_at')
                    ->nullable()
                    ->after('orden_entrega_docs_generada');
            }

            if (! Schema::hasColumn('vehiculos', 'orden_entrega_docs_recibido_por')) {
                $table->foreignId('orden_entrega_docs_recibido_por')
                    ->nullable()
                    ->after('orden_entrega_docs_at')
                    ->constrained('users')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('vehiculos', function (Blueprint $table) {
            if (Schema::hasColumn('vehiculos', 'orden_entrega_docs_recibido_por')) {
                $table->dropConstrainedForeignId('orden_entrega_docs_recibido_por');
            }
            if (Schema::hasColumn('vehiculos', 'orden_entrega_docs_at')) {
                $table->dropColumn('orden_entrega_docs_at');
            }
            if (Schema::hasColumn('vehiculos', 'orden_entrega_docs_generada')) {
                $table->dropColumn('orden_entrega_docs_generada');
            }
            if (Schema::hasColumn('vehiculos', 'checklist_recepcion_asesor_at')) {
                $table->dropColumn('checklist_recepcion_asesor_at');
            }
            if (Schema::hasColumn('vehiculos', 'checklist_recepcion_asesor_user_id')) {
                $table->dropConstrainedForeignId('checklist_recepcion_asesor_user_id');
            }
            if (Schema::hasColumn('vehiculos', 'documentos_recibidos_asesor')) {
                $table->dropColumn('documentos_recibidos_asesor');
            }
            if (Schema::hasColumn('vehiculos', 'llaves_recibidas_asesor')) {
                $table->dropColumn('llaves_recibidas_asesor');
            }
        });
    }
};

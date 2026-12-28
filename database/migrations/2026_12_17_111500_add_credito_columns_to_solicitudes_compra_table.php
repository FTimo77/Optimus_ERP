<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('solicitudes_compra_alistamiento')) {
            return;
        }

        Schema::table('solicitudes_compra_alistamiento', static function (Blueprint $table): void {
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'es_credito')) {
                $table->boolean('es_credito')->default(false)->index();
            }
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'docs_credito_pendientes')) {
                $table->boolean('docs_credito_pendientes')->default(false)->index();
            }
            if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'docs_credito_regularizado_at')) {
                $table->timestamp('docs_credito_regularizado_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('solicitudes_compra_alistamiento')) {
            return;
        }

        $cols = array_values(array_filter([
            'docs_credito_regularizado_at',
            'docs_credito_pendientes',
            'es_credito',
        ], static fn (string $c): bool => Schema::hasColumn('solicitudes_compra_alistamiento', $c)));

        if ($cols !== []) {
            Schema::table('solicitudes_compra_alistamiento', static function (Blueprint $table) use ($cols): void {
                $table->dropColumn($cols);
            });
        }
    }
};

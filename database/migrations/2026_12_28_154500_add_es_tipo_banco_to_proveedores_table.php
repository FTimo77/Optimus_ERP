<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('proveedores') || Schema::hasColumn('proveedores', 'es_tipo_banco')) {
            return;
        }

        Schema::table('proveedores', static function (Blueprint $table): void {
            $table->boolean('es_tipo_banco')->default(false)->after('tipo');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('proveedores') || ! Schema::hasColumn('proveedores', 'es_tipo_banco')) {
            return;
        }

        Schema::table('proveedores', static function (Blueprint $table): void {
            $table->dropColumn('es_tipo_banco');
        });
    }
};

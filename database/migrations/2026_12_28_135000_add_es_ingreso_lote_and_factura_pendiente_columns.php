<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('validacion_documentos')) {
            Schema::table('validacion_documentos', static function (Blueprint $table): void {
                if (! Schema::hasColumn('validacion_documentos', 'es_ingreso_lote')) {
                    $table->boolean('es_ingreso_lote')->default(true)->after('categoria_ingreso');
                }
                if (! Schema::hasColumn('validacion_documentos', 'factura_pendiente')) {
                    $table->boolean('factura_pendiente')->default(false)->after('es_ingreso_lote');
                }
            });
        }

        if (Schema::hasTable('vehiculos')) {
            Schema::table('vehiculos', static function (Blueprint $table): void {
                if (! Schema::hasColumn('vehiculos', 'es_ingreso_lote')) {
                    $table->boolean('es_ingreso_lote')->default(true)->after('metodo_ingreso');
                }
                if (! Schema::hasColumn('vehiculos', 'factura_pendiente')) {
                    $table->boolean('factura_pendiente')->default(false)->after('facturado');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('validacion_documentos')) {
            Schema::table('validacion_documentos', static function (Blueprint $table): void {
                $cols = [];
                if (Schema::hasColumn('validacion_documentos', 'factura_pendiente')) {
                    $cols[] = 'factura_pendiente';
                }
                if (Schema::hasColumn('validacion_documentos', 'es_ingreso_lote')) {
                    $cols[] = 'es_ingreso_lote';
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('vehiculos')) {
            Schema::table('vehiculos', static function (Blueprint $table): void {
                $cols = [];
                if (Schema::hasColumn('vehiculos', 'factura_pendiente')) {
                    $cols[] = 'factura_pendiente';
                }
                if (Schema::hasColumn('vehiculos', 'es_ingreso_lote')) {
                    $cols[] = 'es_ingreso_lote';
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};

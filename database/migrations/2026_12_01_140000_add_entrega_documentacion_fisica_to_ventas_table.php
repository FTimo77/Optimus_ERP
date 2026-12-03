<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ventas') && ! Schema::hasColumn('ventas', 'entrega_documentacion_fisica')) {
            Schema::table('ventas', static function (Blueprint $table): void {
                $table->json('entrega_documentacion_fisica')->nullable()->after('ruta_constancia_generada');
            });
        }

        if (Schema::hasTable('estado_vehiculos')) {
            $existe = DB::table('estado_vehiculos')
                ->where('nombre', 'Pendiente entrega documentación física')
                ->exists();

            if (! $existe) {
                $datos = [
                    'nombre' => 'Pendiente entrega documentación física',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                if (Schema::hasColumn('estado_vehiculos', 'activo')) {
                    $datos['activo'] = true;
                }

                DB::table('estado_vehiculos')->insert($datos);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ventas') && Schema::hasColumn('ventas', 'entrega_documentacion_fisica')) {
            Schema::table('ventas', static function (Blueprint $table): void {
                $table->dropColumn('entrega_documentacion_fisica');
            });
        }
    }
};

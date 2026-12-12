<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('proveedores_alistamiento')) {
            Schema::table('proveedores_alistamiento', function (Blueprint $table): void {
                if (! Schema::hasColumn('proveedores_alistamiento', 'tarifa_esponja_base')) {
                    $table->decimal('tarifa_esponja_base', 10, 2)->nullable()->after('tarifa_base');
                }
            });
        }

        if (Schema::hasTable('proveedor_alistamiento_tarifas')) {
            Schema::table('proveedor_alistamiento_tarifas', function (Blueprint $table): void {
                if (! Schema::hasColumn('proveedor_alistamiento_tarifas', 'precio_esponja')) {
                    $table->decimal('precio_esponja', 10, 2)->nullable()->after('precio_unitario');
                }
            });
        }

        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                if (! Schema::hasColumn('alistamientos_vehiculos', 'piezas_esponja')) {
                    $table->unsignedInteger('piezas_esponja')->default(0)->after('tipo_trabajo_placa');
                }
            });
        }

        if (Schema::hasTable('solicitudes_compra_alistamiento')) {
            Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'piezas_esponja')) {
                    $table->unsignedInteger('piezas_esponja')->default(0)->after('cantidad_piezas');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('solicitudes_compra_alistamiento')) {
            Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                if (Schema::hasColumn('solicitudes_compra_alistamiento', 'piezas_esponja')) {
                    $table->dropColumn('piezas_esponja');
                }
            });
        }

        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                if (Schema::hasColumn('alistamientos_vehiculos', 'piezas_esponja')) {
                    $table->dropColumn('piezas_esponja');
                }
            });
        }

        if (Schema::hasTable('proveedor_alistamiento_tarifas')) {
            Schema::table('proveedor_alistamiento_tarifas', function (Blueprint $table): void {
                if (Schema::hasColumn('proveedor_alistamiento_tarifas', 'precio_esponja')) {
                    $table->dropColumn('precio_esponja');
                }
            });
        }

        if (Schema::hasTable('proveedores_alistamiento')) {
            Schema::table('proveedores_alistamiento', function (Blueprint $table): void {
                if (Schema::hasColumn('proveedores_alistamiento', 'tarifa_esponja_base')) {
                    $table->dropColumn('tarifa_esponja_base');
                }
            });
        }
    }
};

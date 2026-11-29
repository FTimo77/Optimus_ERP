<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tablas catálogo existentes a las que se añade la columna `activo`
     * para habilitar/deshabilitar registros sin romper llaves foráneas.
     *
     * @var list<string>
     */
    private const TABLAS_CATALOGO_ACTIVO = [
        'tipo_contrato',
        'tipo_cliente',
        'patios',
        'marca_vehiculos',
        'clase_vehiculos',
        'color_vehiculos',
        'tipo_combustibles',
        'transmisiones',
        'paises',
        'estado_vehiculos',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('fuente_venta')) {
            Schema::create('fuente_venta', function (Blueprint $table): void {
                $table->id('id_fuente_venta');
                $table->string('nombre', 120)->unique();
                $table->string('descripcion', 255)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        if (Schema::hasTable('ventas') && ! Schema::hasColumn('ventas', 'id_fuente_venta')) {
            Schema::table('ventas', function (Blueprint $table): void {
                $table->unsignedBigInteger('id_fuente_venta')->nullable()->after('id_metodo_pago');
                $table->foreign('id_fuente_venta')
                    ->references('id_fuente_venta')
                    ->on('fuente_venta')
                    ->nullOnDelete();
            });
        }

        foreach (self::TABLAS_CATALOGO_ACTIVO as $tabla) {
            if (Schema::hasTable($tabla) && ! Schema::hasColumn($tabla, 'activo')) {
                Schema::table($tabla, function (Blueprint $table): void {
                    $table->boolean('activo')->default(true);
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ventas') && Schema::hasColumn('ventas', 'id_fuente_venta')) {
            Schema::table('ventas', function (Blueprint $table): void {
                $table->dropForeign(['id_fuente_venta']);
                $table->dropColumn('id_fuente_venta');
            });
        }

        Schema::dropIfExists('fuente_venta');

        foreach (self::TABLAS_CATALOGO_ACTIVO as $tabla) {
            if (Schema::hasTable($tabla) && Schema::hasColumn($tabla, 'activo')) {
                Schema::table($tabla, function (Blueprint $table): void {
                    $table->dropColumn('activo');
                });
            }
        }
    }
};

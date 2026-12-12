<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('proveedores_alistamiento')) {
            Schema::create('proveedores_alistamiento', function (Blueprint $table): void {
                $table->id();
                $table->string('rubro', 40); // tapiceria | volantes | placas | plasticos | lavanderia | pintura | pulido | limpieza_interiores
                $table->string('nombre', 150);
                $table->string('ruc_ci', 30)->nullable();
                $table->string('telefono', 40)->nullable();
                $table->string('direccion', 255)->nullable();
                $table->string('modalidad_cobro', 20)->default('por_orden'); // por_orden | por_pieza
                $table->decimal('tarifa_base', 10, 2)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();

                $table->unique(['rubro', 'nombre'], 'prov_alistamiento_rubro_nombre_unico');
                $table->index(['rubro', 'activo'], 'idx_prov_alistamiento_rubro_activo');
            });
        }

        if (! Schema::hasTable('proveedor_alistamiento_tarifas')) {
            Schema::create('proveedor_alistamiento_tarifas', function (Blueprint $table): void {
                $table->id();
                $table->string('proveedor_tipo', 40); // tapiceria | volantes | placas | plasticos | lavanderia | pintura | pulido | limpieza_interiores
                $table->unsignedBigInteger('proveedor_id');
                $table->unsignedBigInteger('id_clase')->nullable();
                $table->string('modalidad_cobro', 20)->default('por_orden'); // por_orden | por_pieza
                $table->decimal('precio_unitario', 10, 2);
                $table->string('descripcion_item', 180)->nullable();
                $table->timestamps();

                if (Schema::hasTable('clase_vehiculos')) {
                    $table->foreign('id_clase', 'fk_pat_clase_vehiculo')
                        ->references('id_clase')
                        ->on('clase_vehiculos')
                        ->nullOnDelete();
                }

                $table->index(['proveedor_tipo', 'proveedor_id'], 'idx_pat_tipo_prov');
                $table->index(['proveedor_tipo', 'proveedor_id', 'id_clase'], 'idx_pat_lookup');
            });
        }

        if (Schema::hasTable('solicitudes_compra_alistamiento')) {
            Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'proveedor_alistamiento_id')) {
                    $table->unsignedBigInteger('proveedor_alistamiento_id')->nullable()->after('proveedor_id');
                    $table->foreign('proveedor_alistamiento_id', 'fk_sol_compra_prov_alist')
                        ->references('id')
                        ->on('proveedores_alistamiento')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'proveedor_alistamiento_nombre')) {
                    $table->string('proveedor_alistamiento_nombre', 150)->nullable()->after('proveedor_alistamiento_id');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'cantidad_piezas')) {
                    $table->unsignedInteger('cantidad_piezas')->nullable()->after('proveedor_alistamiento_nombre');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'modalidad_cobro')) {
                    $table->string('modalidad_cobro', 20)->nullable()->after('cantidad_piezas');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('solicitudes_compra_alistamiento')) {
            Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                if (Schema::hasColumn('solicitudes_compra_alistamiento', 'modalidad_cobro')) {
                    $table->dropColumn('modalidad_cobro');
                }
                if (Schema::hasColumn('solicitudes_compra_alistamiento', 'cantidad_piezas')) {
                    $table->dropColumn('cantidad_piezas');
                }
                if (Schema::hasColumn('solicitudes_compra_alistamiento', 'proveedor_alistamiento_nombre')) {
                    $table->dropColumn('proveedor_alistamiento_nombre');
                }
                if (Schema::hasColumn('solicitudes_compra_alistamiento', 'proveedor_alistamiento_id')) {
                    $table->dropForeign('fk_sol_compra_prov_alist');
                    $table->dropColumn('proveedor_alistamiento_id');
                }
            });
        }

        Schema::dropIfExists('proveedor_alistamiento_tarifas');
        Schema::dropIfExists('proveedores_alistamiento');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('catalogo_repuestos_alistamiento')) {
            Schema::create('catalogo_repuestos_alistamiento', function (Blueprint $table): void {
                $table->id();
                $table->string('nombre', 120);
                $table->string('categoria', 20)->default('repuesto')->index();
                $table->boolean('requiere_estado_llanta')->default(false);
                $table->boolean('activo')->default(true)->index();
                $table->timestamps();

                $table->unique(['nombre', 'categoria'], 'catalogo_repuestos_nombre_cat_unique');
            });
        }

        if (! Schema::hasTable('alistamiento_tapiceria_piezas')) {
            Schema::create('alistamiento_tapiceria_piezas', function (Blueprint $table): void {
                $table->id();
                $table->string('clave', 50)->unique();
                $table->string('nombre', 100);
                $table->unsignedBigInteger('proveedor_id')->nullable()->index();
                $table->decimal('tarifa_unitaria_proveedor', 10, 2)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();

                $table->foreign('proveedor_id')
                    ->references('id_proveedor')
                    ->on('proveedores')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasTable('alistamiento_servicios_fijos')) {
            Schema::create('alistamiento_servicios_fijos', function (Blueprint $table): void {
                $table->id();
                $table->string('clave', 50)->unique();
                $table->string('nombre', 120);
                $table->unsignedBigInteger('proveedor_id')->nullable()->index();
                $table->decimal('valor_fijo', 10, 2)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();

                $table->foreign('proveedor_id')
                    ->references('id_proveedor')
                    ->on('proveedores')
                    ->nullOnDelete();
            });
        }

        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                if (! Schema::hasColumn('alistamientos_vehiculos', 'inspeccion_etapa1')) {
                    $table->json('inspeccion_etapa1')->nullable()->after('checklist_completo');
                }
                if (! Schema::hasColumn('alistamientos_vehiculos', 'etapa1_guardada_en')) {
                    $table->timestamp('etapa1_guardada_en')->nullable()->after('inspeccion_etapa1');
                }
            });
        }

        if (Schema::hasTable('solicitudes_compra_alistamiento')) {
            Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'origen')) {
                    $table->string('origen', 60)->default('Conductor - Recepción')->after('solicitante_user_id')->index();
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'categoria_item')) {
                    $table->string('categoria_item', 50)->nullable()->after('origen')->index();
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'tipo_orden')) {
                    $table->string('tipo_orden', 40)->nullable()->after('categoria_item');
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'proveedor_id')) {
                    $table->unsignedBigInteger('proveedor_id')->nullable()->after('tipo_orden')->index();
                    $table->foreign('proveedor_id')
                        ->references('id_proveedor')
                        ->on('proveedores')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('solicitudes_compra_alistamiento', 'monto_estimado')) {
                    $table->decimal('monto_estimado', 10, 2)->nullable()->after('proveedor_id');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('solicitudes_compra_alistamiento')) {
            Schema::table('solicitudes_compra_alistamiento', function (Blueprint $table): void {
                if (Schema::hasColumn('solicitudes_compra_alistamiento', 'proveedor_id')) {
                    $table->dropForeign(['proveedor_id']);
                }
                foreach (['origen', 'categoria_item', 'tipo_orden', 'proveedor_id', 'monto_estimado'] as $col) {
                    if (Schema::hasColumn('solicitudes_compra_alistamiento', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                foreach (['inspeccion_etapa1', 'etapa1_guardada_en'] as $col) {
                    if (Schema::hasColumn('alistamientos_vehiculos', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::dropIfExists('alistamiento_servicios_fijos');
        Schema::dropIfExists('alistamiento_tapiceria_piezas');
        Schema::dropIfExists('catalogo_repuestos_alistamiento');
    }
};

<?php

use App\Models\AlistamientoInternoActividad;
use App\Models\Patio;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('patios')) {
            Patio::firstOrCreate(['nombre' => 'Bodega 1']);
            Patio::firstOrCreate(['nombre' => 'Bodega 2']);
        }

        if (! Schema::hasTable('alistamiento_interno_actividades')) {
            Schema::create('alistamiento_interno_actividades', function (Blueprint $table): void {
                $table->id();
                $table->string('modulo', 20);
                $table->string('area', 50)->nullable();
                $table->unsignedTinyInteger('nivel')->nullable();
                $table->string('nombre', 150);
                $table->text('descripcion')->nullable();
                $table->unsignedInteger('minutos_estandar')->default(30);
                $table->boolean('es_opcional')->default(false);
                $table->boolean('activo')->default(true);
                $table->timestamps();

                $table->index(['modulo', 'activo'], 'idx_alist_int_act_modulo_activo');
                $table->index(['modulo', 'area', 'nivel'], 'idx_alist_int_act_area_nivel');
            });
        }

        AlistamientoInternoActividad::asegurarCatalogoPorDefecto();

        if (! Schema::hasTable('alistamiento_interno_ordenes')) {
            Schema::create('alistamiento_interno_ordenes', function (Blueprint $table): void {
                $table->id();
                $table->string('id_vehiculo', 20);
                $table->string('modulo', 20);
                $table->string('estado', 20)->default('pendiente');
                $table->date('fecha_planificada')->nullable();
                $table->unsignedInteger('minutos_estimados')->default(0);
                $table->json('detalle_orden_trabajo')->nullable();
                $table->boolean('requiere_lijado')->default(false);
                $table->boolean('requiere_pintura')->default(false);
                $table->json('piezas_pintura')->nullable();
                $table->text('observaciones')->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('completado_at')->nullable();
                $table->timestamps();

                $table->foreign('id_vehiculo')
                    ->references('id_vehiculo')
                    ->on('vehiculos')
                    ->cascadeOnUpdate()
                    ->cascadeOnDelete();

                $table->index(['id_vehiculo', 'modulo'], 'idx_alist_int_ord_vehiculo_modulo');
                $table->index(['modulo', 'estado'], 'idx_alist_int_ord_modulo_estado');
                $table->index(['modulo', 'fecha_planificada'], 'idx_alist_int_ord_modulo_fecha');
            });
        }

        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                if (! Schema::hasColumn('alistamientos_vehiculos', 'requiere_lijado_externo')) {
                    $table->boolean('requiere_lijado_externo')->default(false)->after('inspeccion_etapa1');
                }
                if (! Schema::hasColumn('alistamientos_vehiculos', 'orden_trabajo_interno')) {
                    $table->json('orden_trabajo_interno')->nullable()->after('requiere_lijado_externo');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                if (Schema::hasColumn('alistamientos_vehiculos', 'orden_trabajo_interno')) {
                    $table->dropColumn('orden_trabajo_interno');
                }
                if (Schema::hasColumn('alistamientos_vehiculos', 'requiere_lijado_externo')) {
                    $table->dropColumn('requiere_lijado_externo');
                }
            });
        }

        Schema::dropIfExists('alistamiento_interno_ordenes');
        Schema::dropIfExists('alistamiento_interno_actividades');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('proveedores_pulido')) {
            Schema::create('proveedores_pulido', function (Blueprint $table): void {
                $table->id();
                $table->string('nombre', 150)->unique();
                $table->string('ruc_ci', 30)->nullable();
                $table->string('telefono', 40)->nullable();
                $table->string('direccion', 255)->nullable();
                $table->decimal('tarifa_referencial', 10, 2)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('proveedores_limpieza_interiores')) {
            Schema::create('proveedores_limpieza_interiores', function (Blueprint $table): void {
                $table->id();
                $table->string('nombre', 150)->unique();
                $table->string('ruc_ci', 30)->nullable();
                $table->string('telefono', 40)->nullable();
                $table->string('direccion', 255)->nullable();
                $table->decimal('tarifa_referencial', 10, 2)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        if (Schema::hasTable('alistamiento_preparacion_servicios')) {
            Schema::table('alistamiento_preparacion_servicios', function (Blueprint $table): void {
                if (! Schema::hasColumn('alistamiento_preparacion_servicios', 'proveedor_pulido_id')) {
                    $table->unsignedBigInteger('proveedor_pulido_id')->nullable()->after('proveedor_pintura_id');
                    $table->foreign('proveedor_pulido_id', 'fk_al_prep_pulido')
                        ->references('id')
                        ->on('proveedores_pulido')
                        ->nullOnDelete();
                }

                if (! Schema::hasColumn('alistamiento_preparacion_servicios', 'proveedor_limpieza_interiores_id')) {
                    $table->unsignedBigInteger('proveedor_limpieza_interiores_id')->nullable()->after('proveedor_pulido_id');
                    $table->foreign('proveedor_limpieza_interiores_id', 'fk_al_prep_limpieza_int')
                        ->references('id')
                        ->on('proveedores_limpieza_interiores')
                        ->nullOnDelete();
                }
            });
        }

        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                if (! Schema::hasColumn('alistamientos_vehiculos', 'nivel_combustible')) {
                    $table->string('nivel_combustible', 20)->nullable()->after('etapa1_guardada_en');
                }

                if (! Schema::hasColumn('alistamientos_vehiculos', 'alerta_combustible_enviada')) {
                    $table->boolean('alerta_combustible_enviada')->default(false)->after('nivel_combustible');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('alistamientos_vehiculos')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                if (Schema::hasColumn('alistamientos_vehiculos', 'alerta_combustible_enviada')) {
                    $table->dropColumn('alerta_combustible_enviada');
                }
                if (Schema::hasColumn('alistamientos_vehiculos', 'nivel_combustible')) {
                    $table->dropColumn('nivel_combustible');
                }
            });
        }

        if (Schema::hasTable('alistamiento_preparacion_servicios')) {
            Schema::table('alistamiento_preparacion_servicios', function (Blueprint $table): void {
                if (Schema::hasColumn('alistamiento_preparacion_servicios', 'proveedor_limpieza_interiores_id')) {
                    $table->dropForeign('fk_al_prep_limpieza_int');
                    $table->dropColumn('proveedor_limpieza_interiores_id');
                }
                if (Schema::hasColumn('alistamiento_preparacion_servicios', 'proveedor_pulido_id')) {
                    $table->dropForeign('fk_al_prep_pulido');
                    $table->dropColumn('proveedor_pulido_id');
                }
            });
        }

        Schema::dropIfExists('proveedores_limpieza_interiores');
        Schema::dropIfExists('proveedores_pulido');
    }
};

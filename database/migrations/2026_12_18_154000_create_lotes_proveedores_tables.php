<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lotes_proveedores')) {
            Schema::create('lotes_proveedores', static function (Blueprint $table): void {
                $table->id();
                $table->string('numero_lote', 60)->unique('lp_numero_lote_uq');
                $table->unsignedBigInteger('id_proveedor');
                $table->date('fecha_lote');
                $table->decimal('monto_total', 12, 2)->default(0);
                $table->decimal('monto_pagado', 12, 2)->default(0);
                $table->decimal('saldo_pendiente', 12, 2)->default(0);
                $table->string('estado', 30)->default('pendiente')->index('lp_estado_idx');
                $table->timestamps();

                $table->unique(['id_proveedor', 'fecha_lote'], 'lp_proveedor_fecha_uq');
                $table->foreign('id_proveedor', 'lp_proveedor_fk')
                    ->references('id_proveedor')
                    ->on('proveedores')
                    ->restrictOnDelete();
            });
        }

        if (Schema::hasTable('vehiculos')) {
            if (! Schema::hasColumn('vehiculos', 'id_lote_proveedor')) {
                Schema::table('vehiculos', static function (Blueprint $table): void {
                    $table->unsignedBigInteger('id_lote_proveedor')->nullable()->after('id_proveedor');
                    $table->index('id_lote_proveedor', 'veh_lote_prov_idx');
                    $table->foreign('id_lote_proveedor', 'veh_lote_prov_fk')
                        ->references('id')
                        ->on('lotes_proveedores')
                        ->nullOnDelete();
                });
            }

            if (! Schema::hasColumn('vehiculos', 'estado_pago_proveedor')) {
                Schema::table('vehiculos', static function (Blueprint $table): void {
                    $table->string('estado_pago_proveedor', 30)->nullable()->after('id_lote_proveedor');
                });
            }
        }

        if (Schema::hasTable('validacion_documentos')) {
            if (! Schema::hasColumn('validacion_documentos', 'id_lote_proveedor')) {
                Schema::table('validacion_documentos', static function (Blueprint $table): void {
                    $table->unsignedBigInteger('id_lote_proveedor')->nullable()->after('categoria_ingreso');
                    $table->index('id_lote_proveedor', 'vd_lote_prov_idx');
                    $table->foreign('id_lote_proveedor', 'vd_lote_prov_fk')
                        ->references('id')
                        ->on('lotes_proveedores')
                        ->nullOnDelete();
                });
            }

            if (! Schema::hasColumn('validacion_documentos', 'ruta_factura')) {
                Schema::table('validacion_documentos', static function (Blueprint $table): void {
                    $table->string('ruta_factura')->nullable()->after('ruta_comprobante_pago');
                });
            }
        }

        if (! Schema::hasTable('lote_pagos_proveedores')) {
            Schema::create('lote_pagos_proveedores', static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('id_lote_proveedor');
                $table->string('id_vehiculo', 20)->nullable()->index('lpp_vehiculo_idx');
                $table->string('modalidad', 30);
                $table->integer('numero_cuota')->nullable();
                $table->decimal('monto', 12, 2);
                $table->date('fecha_vencimiento')->nullable();
                $table->date('fecha_pago')->nullable();
                $table->time('hora_pago')->nullable();
                $table->string('nombre_pagador')->nullable();
                $table->string('numero_comprobante')->nullable();
                $table->string('ruta_comprobante')->nullable();
                $table->string('estado', 30)->default('pendiente')->index('lpp_estado_idx');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->json('datos_ocr_json')->nullable();
                $table->timestamps();

                $table->foreign('id_lote_proveedor', 'lpp_lote_fk')
                    ->references('id')
                    ->on('lotes_proveedores')
                    ->cascadeOnDelete();
                $table->foreign('id_vehiculo', 'lpp_vehiculo_fk')
                    ->references('id_vehiculo')
                    ->on('vehiculos')
                    ->nullOnDelete();
                $table->foreign('user_id', 'lpp_user_fk')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lote_pagos_proveedores');

        if (Schema::hasTable('validacion_documentos')) {
            if (Schema::hasColumn('validacion_documentos', 'ruta_factura')) {
                Schema::table('validacion_documentos', static function (Blueprint $table): void {
                    $table->dropColumn('ruta_factura');
                });
            }
            if (Schema::hasColumn('validacion_documentos', 'id_lote_proveedor')) {
                Schema::table('validacion_documentos', static function (Blueprint $table): void {
                    $table->dropForeign('vd_lote_prov_fk');
                    $table->dropIndex('vd_lote_prov_idx');
                    $table->dropColumn('id_lote_proveedor');
                });
            }
        }

        if (Schema::hasTable('vehiculos')) {
            if (Schema::hasColumn('vehiculos', 'estado_pago_proveedor')) {
                Schema::table('vehiculos', static function (Blueprint $table): void {
                    $table->dropColumn('estado_pago_proveedor');
                });
            }
            if (Schema::hasColumn('vehiculos', 'id_lote_proveedor')) {
                Schema::table('vehiculos', static function (Blueprint $table): void {
                    $table->dropForeign('veh_lote_prov_fk');
                    $table->dropIndex('veh_lote_prov_idx');
                    $table->dropColumn('id_lote_proveedor');
                });
            }
        }

        Schema::dropIfExists('lotes_proveedores');
    }
};

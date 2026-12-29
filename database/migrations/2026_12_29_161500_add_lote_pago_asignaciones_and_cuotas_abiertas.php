<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lote_pagos_proveedores')) {
            Schema::table('lote_pagos_proveedores', function (Blueprint $table): void {
                if (Schema::hasColumn('lote_pagos_proveedores', 'fecha_vencimiento')) {
                    $table->date('fecha_vencimiento')->nullable()->change();
                }

                if (! Schema::hasColumn('lote_pagos_proveedores', 'es_cuota_abierta')) {
                    $table->boolean('es_cuota_abierta')->default(false)->after('fecha_vencimiento');
                }

                if (Schema::hasColumn('lote_pagos_proveedores', 'estado')) {
                    $table->string('estado', 30)->default('pendiente')->change();
                }
            });
        }

        if (Schema::hasTable('vehiculos')) {
            Schema::table('vehiculos', function (Blueprint $table): void {
                if (! Schema::hasColumn('vehiculos', 'monto_pagado_proveedor')) {
                    $table->decimal('monto_pagado_proveedor', 12, 2)->default(0)->after('costo_adquisicion');
                }

                if (! Schema::hasColumn('vehiculos', 'saldo_pendiente_proveedor')) {
                    $table->decimal('saldo_pendiente_proveedor', 12, 2)->default(0)->after('monto_pagado_proveedor');
                }

                if (! Schema::hasColumn('vehiculos', 'estado_pago_proveedor')) {
                    $table->string('estado_pago_proveedor', 30)->nullable()->default('pendiente')->after('saldo_pendiente_proveedor');
                } else {
                    $table->string('estado_pago_proveedor', 30)->nullable()->default('pendiente')->change();
                }
            });
        }

        if (! Schema::hasTable('lote_pago_asignaciones')) {
            Schema::create('lote_pago_asignaciones', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('lote_pago_id');
                $table->string('vehiculo_id', 20);
                $table->decimal('monto', 12, 2);
                $table->timestamps();

                $table->index(['lote_pago_id', 'vehiculo_id'], 'lpa_pago_veh_idx');
                $table->index('vehiculo_id', 'lpa_vehiculo_idx');

                if (Schema::hasTable('lote_pagos_proveedores')) {
                    $table->foreign('lote_pago_id', 'lpa_lote_pago_fk')
                        ->references('id')
                        ->on('lote_pagos_proveedores')
                        ->cascadeOnDelete();
                }

                if (Schema::hasTable('vehiculos')) {
                    $table->foreign('vehiculo_id', 'lpa_vehiculo_fk')
                        ->references('id_vehiculo')
                        ->on('vehiculos')
                        ->cascadeOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('lote_pago_asignaciones')) {
            Schema::dropIfExists('lote_pago_asignaciones');
        }

        if (Schema::hasTable('lote_pagos_proveedores') && Schema::hasColumn('lote_pagos_proveedores', 'es_cuota_abierta')) {
            Schema::table('lote_pagos_proveedores', function (Blueprint $table): void {
                $table->dropColumn('es_cuota_abierta');
            });
        }

        if (Schema::hasTable('vehiculos')) {
            $cols = array_values(array_filter([
                Schema::hasColumn('vehiculos', 'monto_pagado_proveedor') ? 'monto_pagado_proveedor' : null,
                Schema::hasColumn('vehiculos', 'saldo_pendiente_proveedor') ? 'saldo_pendiente_proveedor' : null,
            ]));

            if ($cols !== []) {
                Schema::table('vehiculos', function (Blueprint $table) use ($cols): void {
                    $table->dropColumn($cols);
                });
            }
        }
    }
};

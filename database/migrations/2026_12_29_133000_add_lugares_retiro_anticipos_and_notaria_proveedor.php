<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('proveedores')) {
            if (! Schema::hasColumn('proveedores', 'lugares_retiro')) {
                Schema::table('proveedores', function (Blueprint $table): void {
                    $table->json('lugares_retiro')->nullable()->after('ciudad');
                });
            }

            if (Schema::hasColumn('proveedores', 'telefono')) {
                Schema::table('proveedores', function (Blueprint $table): void {
                    $table->string('telefono', 30)->nullable()->change();
                });
            }
        }

        if (Schema::hasTable('notarias') && ! Schema::hasColumn('notarias', 'proveedor_id')) {
            Schema::table('notarias', function (Blueprint $table): void {
                $table->unsignedBigInteger('proveedor_id')->nullable()->after('id');

                if (Schema::getConnection()->getDriverName() !== 'sqlite' && Schema::hasTable('proveedores')) {
                    $table->foreign('proveedor_id')
                        ->references('id_proveedor')
                        ->on('proveedores')
                        ->nullOnDelete();
                }
            });
        }

        if (! Schema::hasTable('proveedor_anticipos_favor')) {
            Schema::create('proveedor_anticipos_favor', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('proveedor_id');
                $table->decimal('monto', 12, 2)->default(0);
                $table->decimal('saldo_disponible', 12, 2)->default(0);
                $table->string('descripcion', 255)->nullable();
                $table->string('ruta_comprobante', 255)->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamps();

                $table->index(['proveedor_id', 'saldo_disponible']);

                if (Schema::hasTable('proveedores')) {
                    $table->foreign('proveedor_id')
                        ->references('id_proveedor')
                        ->on('proveedores')
                        ->cascadeOnDelete();
                }

                if (Schema::hasTable('users')) {
                    $table->foreign('user_id')
                        ->references('id')
                        ->on('users')
                        ->nullOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('proveedor_anticipos_favor')) {
            Schema::dropIfExists('proveedor_anticipos_favor');
        }

        if (Schema::hasTable('notarias') && Schema::hasColumn('notarias', 'proveedor_id')) {
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                try {
                    Schema::table('notarias', function (Blueprint $table): void {
                        $table->dropForeign(['proveedor_id']);
                    });
                } catch (\Throwable) {
                    // Ignorar si la llave foránea no existe
                }
            }

            Schema::table('notarias', function (Blueprint $table): void {
                $table->dropColumn('proveedor_id');
            });
        }

        if (Schema::hasTable('proveedores') && Schema::hasColumn('proveedores', 'lugares_retiro')) {
            Schema::table('proveedores', function (Blueprint $table): void {
                $table->dropColumn('lugares_retiro');
            });
        }
    }
};

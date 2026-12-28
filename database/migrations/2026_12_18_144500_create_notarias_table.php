<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notarias')) {
            Schema::create('notarias', static function (Blueprint $table): void {
                $table->id();
                $table->string('nombre', 150)->unique('notarias_nombre_uq');
                $table->string('numero_notaria', 50)->nullable();
                $table->string('ciudad', 100)->nullable();
                $table->string('ruc', 20)->nullable();
                $table->string('direccion', 255)->nullable();
                $table->string('telefono', 40)->nullable();
                $table->string('correo', 120)->nullable();
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        if (Schema::hasTable('proveedores') && Schema::hasColumn('proveedores', 'notaria_id')) {
            $driver = DB::getDriverName();
            if ($driver === 'mysql') {
                $fkExiste = DB::table('information_schema.TABLE_CONSTRAINTS')
                    ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
                    ->where('TABLE_NAME', 'proveedores')
                    ->where('CONSTRAINT_NAME', 'prov_notaria_fk')
                    ->where('CONSTRAINT_TYPE', 'FOREIGN KEY')
                    ->exists();
                if ($fkExiste) {
                    Schema::table('proveedores', static function (Blueprint $table): void {
                        $table->dropForeign('prov_notaria_fk');
                    });
                }
            } else {
                // SQLite en tests: los valores previos si no existen en notarias se limpian abajo.
            }

            $idsNotarias = DB::table('notarias')->pluck('id')->all();
            if ($idsNotarias === []) {
                DB::table('proveedores')->whereNotNull('notaria_id')->update(['notaria_id' => null]);
            } else {
                DB::table('proveedores')
                    ->whereNotNull('notaria_id')
                    ->whereNotIn('notaria_id', $idsNotarias)
                    ->update(['notaria_id' => null]);
            }

            if ($driver === 'mysql') {
                Schema::table('proveedores', static function (Blueprint $table): void {
                    $table->foreign('notaria_id', 'prov_notaria_cat_fk')
                        ->references('id')
                        ->on('notarias')
                        ->nullOnDelete();
                });
            }
        }

        if (Schema::hasTable('ordenes_pago_proveedores') && ! Schema::hasColumn('ordenes_pago_proveedores', 'notaria_id')) {
            Schema::table('ordenes_pago_proveedores', static function (Blueprint $table): void {
                $table->unsignedBigInteger('notaria_id')->nullable()->after('proveedor_id');
                $table->index('notaria_id', 'opp_notaria_idx');
                $table->foreign('notaria_id', 'opp_notaria_fk')
                    ->references('id')
                    ->on('notarias')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ordenes_pago_proveedores') && Schema::hasColumn('ordenes_pago_proveedores', 'notaria_id')) {
            Schema::table('ordenes_pago_proveedores', static function (Blueprint $table): void {
                $table->dropForeign('opp_notaria_fk');
                $table->dropIndex('opp_notaria_idx');
                $table->dropColumn('notaria_id');
            });
        }

        if (Schema::hasTable('proveedores') && Schema::hasColumn('proveedores', 'notaria_id') && DB::getDriverName() === 'mysql') {
            $fkCatExiste = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', 'proveedores')
                ->where('CONSTRAINT_NAME', 'prov_notaria_cat_fk')
                ->where('CONSTRAINT_TYPE', 'FOREIGN KEY')
                ->exists();
            if ($fkCatExiste) {
                Schema::table('proveedores', static function (Blueprint $table): void {
                    $table->dropForeign('prov_notaria_cat_fk');
                });
            }
        }

        Schema::dropIfExists('notarias');
    }
};

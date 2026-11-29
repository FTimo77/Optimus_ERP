<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proveedores', function (Blueprint $table): void {
            if (! Schema::hasColumn('proveedores', 'tipo')) {
                $table->string('tipo', 50)->default('Vehiculo')->after('id_proveedor');
            }
            if (! Schema::hasColumn('proveedores', 'ruc_cedula')) {
                $table->string('ruc_cedula', 20)->nullable()->unique()->after('tipo');
            }
            if (! Schema::hasColumn('proveedores', 'representante_legal')) {
                $table->string('representante_legal', 150)->nullable()->after('nombre');
            }
            if (! Schema::hasColumn('proveedores', 'telefono')) {
                $table->string('telefono', 30)->nullable()->after('representante_legal');
            }
            if (! Schema::hasColumn('proveedores', 'email')) {
                $table->string('email', 120)->nullable()->after('telefono');
            }
            if (! Schema::hasColumn('proveedores', 'ciudad')) {
                $table->string('ciudad', 100)->nullable()->after('direccion');
            }
            if (! Schema::hasColumn('proveedores', 'ruta_cedula_ruc')) {
                $table->string('ruta_cedula_ruc', 255)->nullable()->after('ciudad');
            }
            if (! Schema::hasColumn('proveedores', 'ruta_nombramiento_contrato')) {
                $table->string('ruta_nombramiento_contrato', 255)->nullable()->after('ruta_cedula_ruc');
            }
            if (! Schema::hasColumn('proveedores', 'ruta_certificado_bancario')) {
                $table->string('ruta_certificado_bancario', 255)->nullable()->after('ruta_nombramiento_contrato');
            }
        });

        // Hacer compatibles y opcionales las columnas heredadas de proveedores
        Schema::table('proveedores', function (Blueprint $table): void {
            if (Schema::hasColumn('proveedores', 'nombre')) {
                $table->string('nombre', 150)->change();
            }
            if (Schema::hasColumn('proveedores', 'cedula')) {
                $table->string('cedula', 20)->nullable()->change();
            }
            if (Schema::hasColumn('proveedores', 'correo')) {
                $table->string('correo', 120)->nullable()->change();
            }
            if (Schema::hasColumn('proveedores', 'direccion')) {
                $table->string('direccion', 255)->nullable()->change();
            }
            if (Schema::hasColumn('proveedores', 'ruta_cedula')) {
                $table->string('ruta_cedula', 255)->nullable()->change();
            }
        });

        // Sincronizar registros existentes de proveedores si los hubiera
        if (Schema::hasColumn('proveedores', 'cedula') && Schema::hasColumn('proveedores', 'ruc_cedula')) {
            DB::table('proveedores')
                ->whereNull('ruc_cedula')
                ->whereNotNull('cedula')
                ->update(['ruc_cedula' => DB::raw('cedula')]);
        }
        if (Schema::hasColumn('proveedores', 'correo') && Schema::hasColumn('proveedores', 'email')) {
            DB::table('proveedores')
                ->whereNull('email')
                ->whereNotNull('correo')
                ->update(['email' => DB::raw('correo')]);
        }
        if (Schema::hasColumn('proveedores', 'ruta_cedula') && Schema::hasColumn('proveedores', 'ruta_cedula_ruc')) {
            DB::table('proveedores')
                ->whereNull('ruta_cedula_ruc')
                ->whereNotNull('ruta_cedula')
                ->update(['ruta_cedula_ruc' => DB::raw('ruta_cedula')]);
        }

        Schema::table('vehiculos', function (Blueprint $table): void {
            if (! Schema::hasColumn('vehiculos', 'id_proveedor')) {
                $table->unsignedBigInteger('id_proveedor')->nullable()->after('id_estado');
                $table->foreign('id_proveedor')->references('id_proveedor')->on('proveedores')->nullOnDelete();
            }
            if (! Schema::hasColumn('vehiculos', 'lugar_retiro')) {
                $table->string('lugar_retiro', 255)->nullable()->after('lugar_revision');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vehiculos', function (Blueprint $table): void {
            if (Schema::hasColumn('vehiculos', 'lugar_retiro')) {
                $table->dropColumn('lugar_retiro');
            }
        });

        Schema::table('proveedores', function (Blueprint $table): void {
            $columnas = array_values(array_filter([
                'tipo',
                'ruc_cedula',
                'representante_legal',
                'telefono',
                'email',
                'ciudad',
                'ruta_cedula_ruc',
                'ruta_nombramiento_contrato',
                'ruta_certificado_bancario',
            ], static fn (string $col): bool => Schema::hasColumn('proveedores', $col)));

            if ($columnas !== []) {
                if (in_array('ruc_cedula', $columnas, true)) {
                    $table->dropUnique(['ruc_cedula']);
                }
                $table->dropColumn($columnas);
            }
        });
    }
};

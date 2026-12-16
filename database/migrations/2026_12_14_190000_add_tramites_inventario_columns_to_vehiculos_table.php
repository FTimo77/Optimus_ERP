<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vehiculos')) {
            return;
        }

        Schema::table('vehiculos', function (Blueprint $table): void {
            if (! Schema::hasColumn('vehiculos', 'solicitar_matricula')) {
                $table->boolean('solicitar_matricula')->default(false);
            }
            if (! Schema::hasColumn('vehiculos', 'matricula_tramite_saldada')) {
                $table->boolean('matricula_tramite_saldada')->default(false);
            }
            if (! Schema::hasColumn('vehiculos', 'monto_tramite_matricula')) {
                $table->decimal('monto_tramite_matricula', 10, 2)->nullable();
            }
            if (! Schema::hasColumn('vehiculos', 'ruta_comprobante_tramite_matricula')) {
                $table->string('ruta_comprobante_tramite_matricula', 255)->nullable();
            }
            if (! Schema::hasColumn('vehiculos', 'matricula_actualizada_at')) {
                $table->timestamp('matricula_actualizada_at')->nullable();
            }
            if (! Schema::hasColumn('vehiculos', 'ruta_matricula_actualizada')) {
                $table->string('ruta_matricula_actualizada', 255)->nullable();
            }
            if (! Schema::hasColumn('vehiculos', 'solicitar_transferencia')) {
                $table->boolean('solicitar_transferencia')->default(false);
            }
            if (! Schema::hasColumn('vehiculos', 'transferencia_tramite_saldada')) {
                $table->boolean('transferencia_tramite_saldada')->default(false);
            }
            if (! Schema::hasColumn('vehiculos', 'monto_tramite_transferencia')) {
                $table->decimal('monto_tramite_transferencia', 10, 2)->nullable();
            }
            if (! Schema::hasColumn('vehiculos', 'ruta_comprobante_tramite_transferencia')) {
                $table->string('ruta_comprobante_tramite_transferencia', 255)->nullable();
            }
            if (! Schema::hasColumn('vehiculos', 'transferencia_empresa_verificada')) {
                $table->boolean('transferencia_empresa_verificada')->default(false);
            }
            if (! Schema::hasColumn('vehiculos', 'transferencia_empresa_verificada_at')) {
                $table->timestamp('transferencia_empresa_verificada_at')->nullable();
            }
            if (! Schema::hasColumn('vehiculos', 'propietario_empresa_confirmado')) {
                $table->string('propietario_empresa_confirmado', 180)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('vehiculos')) {
            return;
        }

        Schema::table('vehiculos', function (Blueprint $table): void {
            $cols = array_filter(
                [
                    'solicitar_matricula',
                    'matricula_tramite_saldada',
                    'monto_tramite_matricula',
                    'ruta_comprobante_tramite_matricula',
                    'matricula_actualizada_at',
                    'ruta_matricula_actualizada',
                    'solicitar_transferencia',
                    'transferencia_tramite_saldada',
                    'monto_tramite_transferencia',
                    'ruta_comprobante_tramite_transferencia',
                    'transferencia_empresa_verificada',
                    'transferencia_empresa_verificada_at',
                    'propietario_empresa_confirmado',
                ],
                static fn (string $c): bool => Schema::hasColumn('vehiculos', $c),
            );
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};

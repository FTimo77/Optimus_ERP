<?php

use App\Models\AlistamientoInternoActividad;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('alistamientos_vehiculos') && ! Schema::hasColumn('alistamientos_vehiculos', 'tipo_pulido_externo')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                $table->string('tipo_pulido_externo', 30)->default('pulir')->after('orden_trabajo_interno');
            });
        }

        if (Schema::hasTable('alistamiento_interno_ordenes') && ! Schema::hasColumn('alistamiento_interno_ordenes', 'tipo_pulido_externo')) {
            Schema::table('alistamiento_interno_ordenes', function (Blueprint $table): void {
                $table->string('tipo_pulido_externo', 30)->default('pulir')->after('requiere_lijado');
            });
        }

        if (Schema::hasTable('alistamiento_interno_actividades')) {
            $actividadesExternas = [
                [
                    'nombre' => 'Lijado',
                    'descripcion' => 'Lijado previo de superficie exterior (opcional según inspección de Etapa 1).',
                    'minutos_estandar' => 45,
                    'es_opcional' => true,
                    'activo' => true,
                ],
                [
                    'nombre' => 'Pulido',
                    'descripcion' => 'Pulido completo de carrocería (180 min vehículo / 240 min camioneta).',
                    'minutos_estandar' => 180,
                    'es_opcional' => false,
                    'activo' => true,
                ],
                [
                    'nombre' => 'Pasar máquina',
                    'descripcion' => 'Pulido sencillo / pasar máquina (definido en Etapa 4 cuando no requiere pulido completo).',
                    'minutos_estandar' => 30,
                    'es_opcional' => true,
                    'activo' => true,
                ],
                [
                    'nombre' => 'Lavado',
                    'descripcion' => 'Lavado exterior completo de carrocería, guardabarros y rines.',
                    'minutos_estandar' => 30,
                    'es_opcional' => false,
                    'activo' => true,
                ],
                [
                    'nombre' => 'Encerado',
                    'descripcion' => 'Aplicación de cera protectora y acabado final exterior.',
                    'minutos_estandar' => 30,
                    'es_opcional' => false,
                    'activo' => true,
                ],
            ];

            foreach ($actividadesExternas as $item) {
                AlistamientoInternoActividad::query()->updateOrCreate(
                    [
                        'modulo' => AlistamientoInternoActividad::MODULO_EXTERNO,
                        'nombre' => $item['nombre'],
                    ],
                    [
                        'area' => null,
                        'nivel' => null,
                        'descripcion' => $item['descripcion'],
                        'minutos_estandar' => $item['minutos_estandar'],
                        'es_opcional' => $item['es_opcional'],
                        'activo' => $item['activo'],
                    ],
                );
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('alistamiento_interno_ordenes') && Schema::hasColumn('alistamiento_interno_ordenes', 'tipo_pulido_externo')) {
            Schema::table('alistamiento_interno_ordenes', function (Blueprint $table): void {
                $table->dropColumn('tipo_pulido_externo');
            });
        }

        if (Schema::hasTable('alistamientos_vehiculos') && Schema::hasColumn('alistamientos_vehiculos', 'tipo_pulido_externo')) {
            Schema::table('alistamientos_vehiculos', function (Blueprint $table): void {
                $table->dropColumn('tipo_pulido_externo');
            });
        }
    }
};

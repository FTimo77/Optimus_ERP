<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<string, list<array{columns: list<string>, name: string}>>
     */
    private array $indices = [
        'vehiculos' => [
            ['columns' => ['id_estado'], 'name' => 'idx_vehiculos_id_estado'],
            ['columns' => ['id_patio'], 'name' => 'idx_vehiculos_id_patio'],
            ['columns' => ['id_marca'], 'name' => 'idx_vehiculos_id_marca'],
            ['columns' => ['metodo_ingreso'], 'name' => 'idx_vehiculos_metodo_ingreso'],
            ['columns' => ['llaves_en_posesion'], 'name' => 'idx_vehiculos_llaves_en_posesion'],
            ['columns' => ['created_at'], 'name' => 'idx_vehiculos_created_at'],
        ],
        'documentos_vehiculos' => [
            ['columns' => ['id_vehiculo'], 'name' => 'idx_doc_veh_id_vehiculo'],
        ],
        'imagen_vehiculos' => [
            ['columns' => ['id_vehiculo', 'es_principal'], 'name' => 'idx_img_veh_placa_principal'],
        ],
        'movimientos_vehiculos' => [
            ['columns' => ['id_vehiculo'], 'name' => 'idx_mov_veh_id_vehiculo'],
            ['columns' => ['fecha_movimiento'], 'name' => 'idx_mov_veh_fecha'],
        ],
        'creditos' => [
            ['columns' => ['id_vehiculo', 'estado'], 'name' => 'idx_creditos_veh_estado'],
        ],
        'cuotas_credito' => [
            ['columns' => ['id_credito', 'estado'], 'name' => 'idx_cuotas_cred_estado'],
        ],
        'multas_vehiculos' => [
            ['columns' => ['id_vehiculo', 'estado'], 'name' => 'idx_multas_veh_estado'],
        ],
        'custodia_documentos_vehiculos' => [
            ['columns' => ['id_vehiculo', 'estado'], 'name' => 'idx_custodia_veh_estado'],
        ],
        'validacion_documentos' => [
            ['columns' => ['placa', 'estado_revision'], 'name' => 'idx_val_doc_placa_estado'],
        ],
    ];

    public function up(): void
    {
        foreach ($this->indices as $tabla => $definiciones) {
            if (! Schema::hasTable($tabla)) {
                continue;
            }

            $existentes = collect(Schema::getIndexes($tabla));
            $nombresExistentes = $existentes->pluck('name')->all();
            $columnasExistentes = $existentes
                ->map(static fn (array $idx): string => implode(',', $idx['columns'] ?? []))
                ->all();

            foreach ($definiciones as $def) {
                $todasColumnasExisten = collect($def['columns'])
                    ->every(static fn (string $col): bool => Schema::hasColumn($tabla, $col));

                if (! $todasColumnasExisten) {
                    continue;
                }

                $firmaColumnas = implode(',', $def['columns']);
                if (
                    in_array($def['name'], $nombresExistentes, true)
                    || in_array($firmaColumnas, $columnasExistentes, true)
                ) {
                    continue;
                }

                Schema::table($tabla, static function (Blueprint $table) use ($def): void {
                    $table->index($def['columns'], $def['name']);
                });
            }
        }
    }

    public function down(): void
    {
        foreach ($this->indices as $tabla => $definiciones) {
            if (! Schema::hasTable($tabla)) {
                continue;
            }

            $nombresExistentes = collect(Schema::getIndexes($tabla))->pluck('name')->all();

            foreach ($definiciones as $def) {
                if (! in_array($def['name'], $nombresExistentes, true)) {
                    continue;
                }

                Schema::table($tabla, static function (Blueprint $table) use ($def): void {
                    $table->dropIndex($def['name']);
                });
            }
        }
    }
};

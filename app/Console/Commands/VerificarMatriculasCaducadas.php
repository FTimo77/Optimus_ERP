<?php

namespace App\Console\Commands;

use App\Models\Movimientos_vehiculo;
use App\Models\Tipo_movimiento;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\Inventario\InventarioConsultaService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class VerificarMatriculasCaducadas extends Command
{
    protected $signature = 'inventario:verificar-matriculas-caducadas';

    protected $description = 'Verifica vehículos activos en inventario cuya matrícula anual caducó según el último dígito de placa y registra constancia auditable en Kardex.';

    public function handle(InventarioConsultaService $inventarioService): int
    {
        $anioActual = (int) now()->year;
        $estadosVendido = array_map(
            static fn (string $s): string => mb_strtolower(trim($s), 'UTF-8'),
            config('alertas_inventario.estados_vendido', ['Vendido', 'Entregado']),
        );

        $vehiculos = Vehiculo::query()
            ->with('estado:id_estado,nombre')
            ->get();

        $usuarioSistemaId = User::query()
            ->whereHas('roles', static fn ($q) => $q->where('name', 'Administrador'))
            ->value('id') ?? User::query()->value('id');

        $totalCaducados = 0;
        $nuevasNotificaciones = 0;

        foreach ($vehiculos as $vehiculo) {
            $estadoNombre = mb_strtolower(trim((string) ($vehiculo->estado?->nombre ?? '')), 'UTF-8');
            if (in_array($estadoNombre, $estadosVendido, true)) {
                continue;
            }

            $info = $inventarioService->evaluarMatriculaCaducada($vehiculo);
            if (! $info['caducada']) {
                continue;
            }

            $totalCaducados++;

            if ((int) ($vehiculo->matricula_caducada_notificada_anio ?? 0) >= $anioActual) {
                continue;
            }

            DB::transaction(function () use ($vehiculo, $anioActual, $info, $usuarioSistemaId): void {
                $vehiculo->update([
                    'matricula_caducada_notificada_anio' => $anioActual,
                ]);

                if ($usuarioSistemaId !== null) {
                    $tipoMovimiento = Tipo_movimiento::firstOrCreate([
                        'nombre' => 'Alerta Matrícula Caducada',
                    ]);

                    Movimientos_vehiculo::create([
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                        'id_usuario' => $usuarioSistemaId,
                        'descripcion' => sprintf(
                            'Revisión mensual automática (%s): %s.',
                            now()->format('d/m/Y'),
                            (string) $info['mensaje'],
                        ),
                        'fecha_movimiento' => now(),
                    ]);
                }
            });

            $nuevasNotificaciones++;
        }

        $this->info("Verificación mensual completada ({$anioActual}): {$totalCaducados} vehículo(s) con matrícula caducada, {$nuevasNotificaciones} nueva(s) constancia(s) registrada(s) en Kardex.");

        return self::SUCCESS;
    }
}

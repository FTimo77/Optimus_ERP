<?php

namespace App\Services\Inventario;

use App\Models\Clase_Vehiculo;
use App\Models\Color_vehiculo;
use App\Models\Documentos_vehiculo;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Servicio;
use App\Models\Tipo_movimiento;
use App\Models\TipoVehiculo;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\VehiculoIngreso\GeminiMatriculaOcrService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class CompletarFichaMatriculaNuevoService
{
    /**
     * Tablas hijas con columna `id_vehiculo` que deben actualizarse al reemplazar la placa temporal.
     *
     * @var list<string>
     */
    private const TABLAS_CON_ID_VEHICULO = [
        'imagen_vehiculos',
        'documentos_vehiculos',
        'inspeccion_logs',
        'movimientos_vehiculos',
        'ventas',
        'transacciones_cajas',
        'multas_vehiculos',
        'custodia_documentos_vehiculos',
        'custodia_herramientas_vehiculos',
        'creditos',
        'pagos_vehiculos',
        'alistamientos_vehiculos',
        'solicitudes_compra_alistamiento',
        'bodega_solicitudes_recepcion',
        'bodega_elementos',
        'bodega_kardex',
        'registro_pagos',
        'costos_vehiculos',
        'alistamiento_preparacion_servicios',
    ];

    public function __construct(
        private readonly GeminiMatriculaOcrService $geminiOcrService,
    ) {}

    /**
     * Determina si una placa corresponde a un código temporal asignado a un vehículo Nuevo.
     */
    public static function esPlacaTemporal(?string $placa): bool
    {
        $limpia = strtoupper(trim((string) ($placa ?? '')));
        if ($limpia === '') {
            return true;
        }

        if (
            str_starts_with($limpia, 'NVO')
            || str_starts_with($limpia, 'NUEVO')
            || str_starts_with($limpia, 'PEND')
        ) {
            return true;
        }

        return preg_match('/^[A-Z]{3}\d{3,4}$/', $limpia) !== 1;
    }

    /**
     * Indica de forma discreta si un vehículo categoría `nuevos` aún tiene matrícula o ficha técnica pendiente.
     */
    public static function tieneFichaPendiente(Vehiculo $vehiculo, bool $tieneMatriculaCargada): bool
    {
        if (strtolower(trim((string) ($vehiculo->metodo_ingreso ?? ''))) !== 'nuevos') {
            return false;
        }

        if (! $tieneMatriculaCargada || self::esPlacaTemporal($vehiculo->id_vehiculo)) {
            return true;
        }

        return self::esValorPendiente($vehiculo->chasis)
            || self::esValorPendiente($vehiculo->motor)
            || self::esValorPendiente($vehiculo->cilindraje);
    }

    /**
     * Sube la matrícula en almacenamiento privado `local`, ejecuta Gemini Vision OCR si está activo,
     * completa los campos técnicos faltantes sin sobrescribir los existentes y reemplaza la placa temporal en cascada.
     *
     * @return array{
     *     placa_anterior: string,
     *     placa_final: string,
     *     placa_actualizada: bool,
     *     campos_completados: list<string>,
     *     ocr_aplicado: bool,
     *     ocr_warning: ?string,
     *     mensaje: string
     * }
     */
    public function procesarMatriculaNuevo(
        Vehiculo $vehiculo,
        UploadedFile $archivo,
        User $usuario,
        bool $autocompletarConIa = true,
    ): array {
        abort_unless(
            strtolower(trim((string) ($vehiculo->metodo_ingreso ?? ''))) === 'nuevos',
            403,
            'El escaneo de autocompletado de matrícula aplica exclusivamente para vehículos ingresados bajo categoría «Nuevos».',
        );

        $placaAnterior = $vehiculo->id_vehiculo;
        $datosOcr = null;
        $placaOcr = null;
        $ocrAplicado = false;
        $ocrWarning = null;

        if ($autocompletarConIa) {
            $resultadoOcr = $this->geminiOcrService->extraerDatosMatricula($archivo);
            if ($resultadoOcr['ok']) {
                $ocrAplicado = true;
                $placaOcr = $resultadoOcr['placa'];
                $datosOcr = $resultadoOcr['datos'];
            } else {
                $payloadError = $resultadoOcr['response']->getData(true);
                $ocrWarning = is_array($payloadError) && is_string($payloadError['message'] ?? null)
                    ? $payloadError['message']
                    : 'No se pudo leer automáticamente la matrícula con IA; el archivo se guardó correctamente en privado.';
            }
        }

        // Almacenamiento estrictamente privado en disco 'local' (nunca en public)
        $carpetaDestino = 'documentos/matriculas/'.($placaOcr ?: $placaAnterior);
        $rutaNueva = $archivo->store($carpetaDestino, 'local');
        if (! is_string($rutaNueva)) {
            throw new RuntimeException('No se pudo almacenar la matrícula en el disco privado.');
        }

        $rutaAnterior = null;
        $placaFinal = $placaAnterior;
        $placaActualizada = false;
        $camposCompletados = [];

        try {
            DB::transaction(function () use (
                $vehiculo,
                $usuario,
                $placaAnterior,
                $rutaNueva,
                $ocrAplicado,
                $placaOcr,
                $datosOcr,
                &$rutaAnterior,
                &$placaFinal,
                &$placaActualizada,
                &$camposCompletados,
                &$ocrWarning,
            ): void {
                $vehiculoBloqueado = Vehiculo::query()
                    ->with(['marca:id_marca,nombre', 'clase:id_clase,nombre', 'pais:id_pais,nombre', 'color:id_color,nombre'])
                    ->whereKey($vehiculo->id_vehiculo)
                    ->lockForUpdate()
                    ->firstOrFail();

                $updatesVehiculo = [];

                if ($ocrAplicado && is_array($datosOcr)) {
                    [$updatesVehiculo, $camposCompletados] = $this->construirActualizacionesFaltantes(
                        $vehiculoBloqueado,
                        $datosOcr,
                    );

                    // Evaluar reemplazo seguro de placa temporal -> placa definitiva
                    if (
                        is_string($placaOcr)
                        && preg_match('/^[A-Z]{3}\d{3,4}$/', $placaOcr) === 1
                        && ! self::esPlacaTemporal($placaOcr)
                        && self::esPlacaTemporal($placaAnterior)
                        && $placaOcr !== $placaAnterior
                    ) {
                        $yaExisteOtraPlaca = Vehiculo::query()->whereKey($placaOcr)->exists();
                        if ($yaExisteOtraPlaca) {
                            $ocrWarning = "La placa detectada ({$placaOcr}) ya pertenece a otro vehículo en inventario; se completaron los demás datos técnicos sin cambiar la placa.";
                        } else {
                            $placaFinal = $placaOcr;
                            $placaActualizada = true;
                        }
                    }
                }

                if ($placaActualizada) {
                    $this->reemplazarPlacaEnCascada($vehiculoBloqueado, $placaFinal, $updatesVehiculo);
                } elseif ($updatesVehiculo !== []) {
                    $vehiculoBloqueado->update($updatesVehiculo);
                }

                $docExistente = Documentos_vehiculo::query()
                    ->where('id_vehiculo', $placaFinal)
                    ->lockForUpdate()
                    ->first();

                if ($docExistente !== null) {
                    $rutaAnterior = $docExistente->ruta_matricula;
                    $docExistente->update(['ruta_matricula' => $rutaNueva]);
                } else {
                    Documentos_vehiculo::create([
                        'id_vehiculo' => $placaFinal,
                        'id_tipo_contrato' => $vehiculoBloqueado->id_tipo_contrato,
                        'ruta_matricula' => $rutaNueva,
                    ]);
                }

                $tipoMov = Tipo_movimiento::firstOrCreate(['nombre' => 'Matrícula Vehículo Nuevo Escaneada']);
                $detalleCampos = $camposCompletados !== []
                    ? ' · Campos completados: '.implode(', ', $camposCompletados)
                    : '';

                $descripcionKardex = $placaActualizada
                    ? "Matrícula cargada y escaneada por {$usuario->name}: placa actualizada de {$placaAnterior} a {$placaFinal} y ficha técnica completada automáticamente{$detalleCampos}."
                    : "Matrícula de vehículo Nuevo cargada por {$usuario->name}{$detalleCampos}.";

                Movimientos_vehiculo::create([
                    'id_vehiculo' => $placaFinal,
                    'id_tipo_movimiento' => $tipoMov->id_tipo_movimiento,
                    'id_usuario' => $usuario->id,
                    'descripcion' => $descripcionKardex,
                    'fecha_movimiento' => now(),
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($rutaNueva);
            throw $exception;
        }

        if (is_string($rutaAnterior) && $rutaAnterior !== '' && $rutaAnterior !== $rutaNueva) {
            if (Storage::disk('local')->exists($rutaAnterior)) {
                Storage::disk('local')->delete($rutaAnterior);
            }
        }

        $partesMensaje = ['Matrícula guardada en almacenamiento privado'];
        if ($placaActualizada) {
            $partesMensaje[] = "placa actualizada de {$placaAnterior} a {$placaFinal}";
        }
        if ($camposCompletados !== []) {
            $partesMensaje[] = 'campos completados: '.implode(', ', $camposCompletados);
        }
        $mensaje = implode(' · ', $partesMensaje).'.';
        if ($ocrWarning !== null) {
            $mensaje .= " ({$ocrWarning})";
        }

        return [
            'placa_anterior' => $placaAnterior,
            'placa_final' => $placaFinal,
            'placa_actualizada' => $placaActualizada,
            'campos_completados' => $camposCompletados,
            'ocr_aplicado' => $ocrAplicado,
            'ocr_warning' => $ocrWarning,
            'mensaje' => $mensaje,
        ];
    }

    /**
     * Construye únicamente los campos técnicos faltantes sin sobrescribir los ya ingresados por el usuario.
     *
     * @param  array<string, mixed>  $datosOcr
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function construirActualizacionesFaltantes(Vehiculo $vehiculo, array $datosOcr): array
    {
        $updates = [];
        $completados = [];

        $chasis = $this->limpiarMayus($datosOcr['chasis'] ?? null);
        if ($chasis !== null && self::esValorPendiente($vehiculo->chasis)) {
            $updates['chasis'] = $chasis;
            $completados[] = 'Chasis';
        }

        $motor = $this->limpiarMayus($datosOcr['motor'] ?? null);
        if ($motor !== null && self::esValorPendiente($vehiculo->motor)) {
            $updates['motor'] = $motor;
            $completados[] = 'Motor';
        }

        $cilindraje = $this->limpiarTexto($datosOcr['cilindraje'] ?? null);
        if ($cilindraje !== null && self::esValorPendiente($vehiculo->cilindraje)) {
            $updates['cilindraje'] = $cilindraje;
            $completados[] = 'Cilindraje';
        }

        $modelo = $this->limpiarMayus($datosOcr['modelo'] ?? null);
        if ($modelo !== null && self::esValorPendiente($vehiculo->modelo)) {
            $updates['modelo'] = $modelo;
            $completados[] = 'Modelo';
        }

        $anioRaw = filter_var($datosOcr['anio'] ?? null, FILTER_VALIDATE_INT);
        if (
            $anioRaw !== false
            && $anioRaw >= 1980
            && $anioRaw <= ((int) date('Y') + 1)
            && empty($vehiculo->anio)
        ) {
            $updates['anio'] = (int) $anioRaw;
            $completados[] = 'Año';
        }

        $claseNombre = $this->limpiarMayus($datosOcr['clase'] ?? null);
        if ($claseNombre !== null && self::esValorPendiente($vehiculo->clase?->nombre)) {
            $updates['id_clase'] = Clase_Vehiculo::firstOrCreate(['nombre' => $claseNombre])->id_clase;
            $completados[] = 'Clase';
        }

        $paisNombre = $this->limpiarMayus($datosOcr['pais'] ?? null);
        if ($paisNombre !== null && self::esValorPendiente($vehiculo->pais?->nombre)) {
            $updates['id_pais'] = Pais::firstOrCreate(['nombre' => $paisNombre])->id_pais;
            $completados[] = 'País';
        }

        $marcaNombre = $this->limpiarMayus($datosOcr['marca'] ?? null);
        if ($marcaNombre !== null && self::esValorPendiente($vehiculo->marca?->nombre)) {
            $updates['id_marca'] = Marca_vehiculo::firstOrCreate(['nombre' => $marcaNombre])->id_marca;
            $completados[] = 'Marca';
        }

        $colorNombre = $this->limpiarMayus($datosOcr['color'] ?? null);
        if ($colorNombre !== null && self::esValorPendiente($vehiculo->color?->nombre)) {
            $updates['id_color'] = Color_vehiculo::firstOrCreate(['nombre' => $colorNombre])->id_color;
            $completados[] = 'Color';
        }

        $tipoVehiculoNombre = $this->limpiarMayus($datosOcr['tipo_vehiculo'] ?? null);
        if ($tipoVehiculoNombre !== null && $vehiculo->id_tipo_vehiculo === null) {
            $updates['id_tipo_vehiculo'] = TipoVehiculo::firstOrCreate(['nombre' => $tipoVehiculoNombre])->id_tipo_vehiculo;
            $completados[] = 'Tipo de vehículo';
        }

        $servicioNombre = $this->limpiarMayus($datosOcr['servicio'] ?? null);
        if ($servicioNombre !== null && $vehiculo->id_servicio === null) {
            $updates['id_servicio'] = Servicio::firstOrCreate(['nombre' => $servicioNombre])->id_servicio;
            $completados[] = 'Servicio';
        }

        return [$updates, $completados];
    }

    /**
     * Reemplaza de forma segura y atómica la placa temporal (`id_vehiculo`) por la definitiva
     * en `vehiculos` y todas las tablas hijas sin violar llaves foráneas en MySQL ni SQLite.
     *
     * @param  array<string, mixed>  $updatesVehiculo
     */
    private function reemplazarPlacaEnCascada(
        Vehiculo $vehiculoAnterior,
        string $nuevaPlaca,
        array $updatesVehiculo,
    ): void {
        $placaAnterior = $vehiculoAnterior->id_vehiculo;
        $atributosNuevos = array_merge($vehiculoAnterior->getAttributes(), $updatesVehiculo, [
            'id_vehiculo' => $nuevaPlaca,
            'updated_at' => now(),
        ]);

        // 1. Insertar fila nueva en vehiculos para que todas las FKs apunten a un padre válido
        DB::table('vehiculos')->insert($atributosNuevos);

        // 2. Reasignar todas las tablas hijas que referencian `id_vehiculo`
        foreach (self::TABLAS_CON_ID_VEHICULO as $tabla) {
            if (Schema::hasTable($tabla) && Schema::hasColumn($tabla, 'id_vehiculo')) {
                DB::table($tabla)
                    ->where('id_vehiculo', $placaAnterior)
                    ->update(['id_vehiculo' => $nuevaPlaca]);
            }
        }

        // 3. Actualizar referencias textuales de placa en tablas complementarias
        if (Schema::hasTable('validacion_documentos') && Schema::hasColumn('validacion_documentos', 'placa')) {
            DB::table('validacion_documentos')
                ->where('placa', $placaAnterior)
                ->update(['placa' => $nuevaPlaca]);
        }

        if (Schema::hasTable('alistamientos_vehiculos') && Schema::hasColumn('alistamientos_vehiculos', 'placa_referencia')) {
            DB::table('alistamientos_vehiculos')
                ->where('placa_referencia', $placaAnterior)
                ->update(['placa_referencia' => $nuevaPlaca]);
        }

        if (Schema::hasTable('solicitudes_compra_alistamiento') && Schema::hasColumn('solicitudes_compra_alistamiento', 'placa_referencia')) {
            DB::table('solicitudes_compra_alistamiento')
                ->where('placa_referencia', $placaAnterior)
                ->update(['placa_referencia' => $nuevaPlaca]);
        }

        // 4. Eliminar el registro padre anterior (ya sin referencias hijas)
        DB::table('vehiculos')->where('id_vehiculo', $placaAnterior)->delete();
    }

    private static function esValorPendiente(mixed $valor): bool
    {
        if ($valor === null) {
            return true;
        }
        $norm = strtoupper(trim((string) $valor));

        return $norm === '' || in_array($norm, ['PENDIENTE', 'POR DEFINIR', 'N/D', 'S/N'], true);
    }

    private function limpiarTexto(mixed $valor): ?string
    {
        if (! is_string($valor) && ! is_numeric($valor)) {
            return null;
        }
        $limpio = trim((string) $valor);

        return $limpio === '' ? null : $limpio;
    }

    private function limpiarMayus(mixed $valor): ?string
    {
        $limpio = $this->limpiarTexto($valor);

        return $limpio === null ? null : mb_strtoupper($limpio, 'UTF-8');
    }
}

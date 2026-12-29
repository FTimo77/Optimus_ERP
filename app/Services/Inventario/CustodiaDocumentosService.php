<?php

namespace App\Services\Inventario;

use App\Models\CustodiaDocumentoVehiculo;
use App\Models\Documentos_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Patio;
use App\Models\Tipo_movimiento;
use App\Models\User;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class CustodiaDocumentosService
{
    /**
     * @param  list<string>  $items
     */
    public function solicitarEntrega(
        Vehiculo $vehiculo,
        array $items,
        int $patioDestinoId,
        ?int $usuarioRecepcionId,
        ?string $observacion,
        User $usuarioEntrega,
        bool $esAutosolicitud = false,
    ): void {
        $itemsUnicos = array_values(array_unique($items));
        $observacionLimpia = trim((string) ($observacion ?? ''));
        $receptorFinalId = $esAutosolicitud ? $usuarioEntrega->id : $usuarioRecepcionId;

        DB::transaction(function () use (
            $vehiculo,
            $itemsUnicos,
            $patioDestinoId,
            $receptorFinalId,
            $observacionLimpia,
            $usuarioEntrega,
            $esAutosolicitud,
        ): void {
            $patioDestinoNombre = Patio::query()->find($patioDestinoId)?->nombre ?? 'Patio destino';
            $ahora = now();

            foreach ($itemsUnicos as $item) {
                $pendiente = CustodiaDocumentoVehiculo::query()
                    ->where('id_vehiculo', $vehiculo->id_vehiculo)
                    ->where('item', $item)
                    ->where('estado', 'pendiente_recepcion')
                    ->lockForUpdate()
                    ->exists();

                if ($pendiente) {
                    $nombreItem = CustodiaDocumentoVehiculo::ITEMS[$item] ?? $item;
                    throw ValidationException::withMessages([
                        'items' => "El ítem \"{$nombreItem}\" ya tiene una solicitud de entrega pendiente de recepción.",
                    ]);
                }

                $patioActualPrevio = CustodiaDocumentoVehiculo::query()
                    ->where('id_vehiculo', $vehiculo->id_vehiculo)
                    ->where('item', $item)
                    ->orderByDesc('id_custodia')
                    ->value('patio_actual_id') ?? $vehiculo->id_patio;

                $observacionFinal = $observacionLimpia;
                if ($observacionFinal === '' && $item === 'llaves' && (int) ($vehiculo->llaves_recibidas_asesor ?? 0) > 0) {
                    $observacionFinal = sprintf('Entrega de %d llave(s) del vehículo', (int) $vehiculo->llaves_recibidas_asesor);
                }

                CustodiaDocumentoVehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'item' => $item,
                    'estado' => $esAutosolicitud ? 'recibido' : 'pendiente_recepcion',
                    'usuario_entrega_id' => $usuarioEntrega->id,
                    'usuario_recepcion_id' => $receptorFinalId,
                    'patio_destino_id' => $patioDestinoId,
                    'patio_actual_id' => $esAutosolicitud ? $patioDestinoId : $patioActualPrevio,
                    'observacion' => $observacionFinal === ''
                        ? ($esAutosolicitud ? 'Autosolicitud recibida directamente por el mismo usuario' : null)
                        : $observacionFinal,
                    'solicitado_en' => $ahora,
                    'recibido_en' => $esAutosolicitud ? $ahora : null,
                ]);
            }

            if ($esAutosolicitud) {
                $pendientesRestantes = CustodiaDocumentoVehiculo::query()
                    ->where('id_vehiculo', $vehiculo->id_vehiculo)
                    ->where('estado', 'pendiente_recepcion')
                    ->exists();

                if (! $pendientesRestantes || in_array('llaves', $itemsUnicos, true)) {
                    $vehiculoActual = Vehiculo::query()
                        ->where('id_vehiculo', $vehiculo->id_vehiculo)
                        ->lockForUpdate()
                        ->first();

                    if ($vehiculoActual !== null && (int) $vehiculoActual->id_patio !== $patioDestinoId) {
                        $vehiculoActual->update(['id_patio' => $patioDestinoId]);
                    }
                }

                $etiquetasItems = array_map(
                    static fn (string $clave): string => CustodiaDocumentoVehiculo::ITEMS[$clave] ?? $clave,
                    $itemsUnicos,
                );

                $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Autosolicitud de Custodia']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                    'id_usuario' => $usuarioEntrega->id,
                    'descripcion' => sprintf(
                        'Autosolicitud de custodia recibida por el mismo usuario (%s) en %s · Ítems: %s.%s',
                        $usuarioEntrega->name,
                        $patioDestinoNombre,
                        implode(', ', $etiquetasItems),
                        $observacionLimpia !== '' ? " Observación: {$observacionLimpia}" : '',
                    ),
                    'fecha_movimiento' => $ahora,
                ]);
            }
        });
    }

    public function confirmarRecepcion(
        Vehiculo $vehiculo,
        CustodiaDocumentoVehiculo $custodia,
        User $usuarioReceptor,
    ): void {
        abort_unless($custodia->id_vehiculo === $vehiculo->id_vehiculo, 404);

        $esAdminOAdministrativo = $usuarioReceptor->hasAnyRole([
            'Administrador',
            'Administracion',
            'Administración',
            'Administrativo',
        ]);

        if ($custodia->usuario_recepcion_id === null) {
            abort_unless(
                $esAdminOAdministrativo
                    || $usuarioReceptor->hasAnyRole(['Jefe de Patio', 'Vendedor', 'Alistamiento', 'Jefe de Alistamiento']),
                403,
                'No tienes permiso para confirmar recepciones sin destinatario asignado.',
            );
        } elseif ((int) $custodia->usuario_recepcion_id !== (int) $usuarioReceptor->id && ! $esAdminOAdministrativo) {
            abort(403, 'Solo el usuario destinatario o Administración puede confirmar esta recepción.');
        }

        DB::transaction(function () use ($custodia, $usuarioReceptor): void {
            $custodiaBloqueada = CustodiaDocumentoVehiculo::query()
                ->whereKey($custodia->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // Protección idempotente contra doble clic: si ya fue recibida, no lanzar 409 falso
            if ($custodiaBloqueada->estado === 'recibido') {
                return;
            }

            if ($custodiaBloqueada->estado !== 'pendiente_recepcion') {
                throw ValidationException::withMessages([
                    'custodia' => 'Esta solicitud ya no se encuentra pendiente de recepción.',
                ]);
            }

            if ($custodiaBloqueada->patio_destino_id === null) {
                throw ValidationException::withMessages([
                    'custodia' => 'La solicitud no tiene un patio destino definido.',
                ]);
            }

            $custodiaBloqueada->update([
                'estado' => 'recibido',
                'usuario_recepcion_id' => $usuarioReceptor->id,
                'patio_actual_id' => $custodiaBloqueada->patio_destino_id,
                'recibido_en' => now(),
            ]);

            $patioDestino = Patio::query()->find($custodiaBloqueada->patio_destino_id)?->nombre ?? 'Patio destino';
            $nombreItem = CustodiaDocumentoVehiculo::todosLosItems()[$custodiaBloqueada->item] ?? $custodiaBloqueada->item;
            $esMismoUsuario = (int) $custodiaBloqueada->usuario_entrega_id === (int) $usuarioReceptor->id;

            $tipoCustodia = Tipo_movimiento::firstOrCreate(['nombre' => 'Recepción de Custodia']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $custodiaBloqueada->id_vehiculo,
                'id_tipo_movimiento' => $tipoCustodia->id_tipo_movimiento,
                'id_usuario' => $usuarioReceptor->id,
                'descripcion' => sprintf(
                    'Custodia de "%s" confirmada como recibida por %s%s en %s.',
                    $nombreItem,
                    $usuarioReceptor->name,
                    $esMismoUsuario ? ' (autosolicitud)' : '',
                    $patioDestino,
                ),
                'fecha_movimiento' => now(),
            ]);

            $pendientesRestantes = CustodiaDocumentoVehiculo::query()
                ->where('id_vehiculo', $custodiaBloqueada->id_vehiculo)
                ->where('estado', 'pendiente_recepcion')
                ->exists();

            if (! $pendientesRestantes || $custodiaBloqueada->item === 'llaves') {
                $vehiculoActual = Vehiculo::query()
                    ->where('id_vehiculo', $custodiaBloqueada->id_vehiculo)
                    ->lockForUpdate()
                    ->first();

                if ($vehiculoActual !== null && (int) $vehiculoActual->id_patio !== (int) $custodiaBloqueada->patio_destino_id) {
                    $patioOrigen = Patio::query()->find($vehiculoActual->id_patio)?->nombre ?? 'Sin asignar';

                    $vehiculoActual->update([
                        'id_patio' => $custodiaBloqueada->patio_destino_id,
                    ]);

                    $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Recepción en Patio']);
                    Movimientos_vehiculo::create([
                        'id_vehiculo' => $vehiculoActual->id_vehiculo,
                        'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                        'id_usuario' => $usuarioReceptor->id,
                        'descripcion' => "Recepción confirmada por {$usuarioReceptor->name}: vehículo ubicado en {$patioDestino} (origen: {$patioOrigen}).",
                        'fecha_movimiento' => now(),
                    ]);
                }
            }
        });
    }

    /**
     * @param  list<string>  $items
     */
    public function solicitarTransferenciaPatio(
        Vehiculo $vehiculo,
        array $items,
        int $patioDestinoId,
        int $usuarioRecepcionId,
        ?string $observacion,
        User $usuarioEntrega,
    ): void {
        if ($vehiculo->id_patio !== null && (int) $vehiculo->id_patio === $patioDestinoId) {
            throw ValidationException::withMessages([
                'patio_destino_id' => 'El patio de destino debe ser diferente al patio actual del vehículo.',
            ]);
        }

        $itemsUnicos = array_values(array_unique($items));
        $observacionLimpia = trim((string) ($observacion ?? ''));

        DB::transaction(function () use (
            $vehiculo,
            $itemsUnicos,
            $patioDestinoId,
            $usuarioRecepcionId,
            $observacionLimpia,
            $usuarioEntrega,
        ): void {
            $vehiculo->loadMissing('patio');
            $patioOrigenNombre = $vehiculo->patio?->nombre ?? 'Sin asignar';
            $patioDestinoNombre = Patio::query()->findOrFail($patioDestinoId)->nombre;
            $usuarioReceptor = User::query()->findOrFail($usuarioRecepcionId);

            foreach ($itemsUnicos as $item) {
                $pendiente = CustodiaDocumentoVehiculo::query()
                    ->where('id_vehiculo', $vehiculo->id_vehiculo)
                    ->where('item', $item)
                    ->where('estado', 'pendiente_recepcion')
                    ->lockForUpdate()
                    ->exists();

                if ($pendiente) {
                    $nombreItem = CustodiaDocumentoVehiculo::ITEMS[$item] ?? $item;
                    throw ValidationException::withMessages([
                        'items' => "El ítem \"{$nombreItem}\" ya tiene una solicitud pendiente de recepción.",
                    ]);
                }

                $patioActualPrevio = CustodiaDocumentoVehiculo::query()
                    ->where('id_vehiculo', $vehiculo->id_vehiculo)
                    ->where('item', $item)
                    ->orderByDesc('id_custodia')
                    ->value('patio_actual_id') ?? $vehiculo->id_patio;

                CustodiaDocumentoVehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'item' => $item,
                    'estado' => 'pendiente_recepcion',
                    'usuario_entrega_id' => $usuarioEntrega->id,
                    'usuario_recepcion_id' => $usuarioReceptor->id,
                    'patio_destino_id' => $patioDestinoId,
                    'patio_actual_id' => $patioActualPrevio,
                    'observacion' => $observacionLimpia === '' ? "Transferencia {$patioOrigenNombre} → {$patioDestinoNombre}" : $observacionLimpia,
                    'solicitado_en' => now(),
                ]);
            }

            $etiquetasItems = array_map(
                static fn (string $clave): string => CustodiaDocumentoVehiculo::ITEMS[$clave] ?? $clave,
                $itemsUnicos,
            );

            $descripcion = sprintf(
                'Transferencia de patio solicitada: %s → %s · Envía: %s · Receptor: %s · Checklist: %s.',
                $patioOrigenNombre,
                $patioDestinoNombre,
                $usuarioEntrega->name,
                $usuarioReceptor->name,
                implode(', ', $etiquetasItems),
            );

            if ($observacionLimpia !== '') {
                $descripcion .= " Observación: {$observacionLimpia}";
            }

            $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Transferencia de Patio']);
            Movimientos_vehiculo::create([
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                'id_usuario' => $usuarioEntrega->id,
                'descripcion' => $descripcion,
                'fecha_movimiento' => now(),
            ]);
        });
    }

    public function subirContratoPrivado(Vehiculo $vehiculo, UploadedFile $archivo): void
    {
        $this->subirContratosPrivados($vehiculo, $archivo, null);
    }

    public function subirContratosPrivados(
        Vehiculo $vehiculo,
        ?UploadedFile $archivo1,
        ?UploadedFile $archivo2 = null,
    ): void {
        if ($archivo1 === null && $archivo2 === null) {
            throw ValidationException::withMessages([
                'contrato' => 'Debes seleccionar al menos un documento de contrato para subir.',
            ]);
        }

        $rutasNuevas = [];
        $rutaContrato1 = null;
        $rutaContrato2 = null;

        try {
            // Almacenamiento privado y seguro en disco local (nunca en public)
            if ($archivo1 !== null) {
                $ruta = $archivo1->store("documentos/contratos/{$vehiculo->id_vehiculo}", config('filesystems.default', 'r2'));
                if ($ruta === false) {
                    throw new RuntimeException('No se pudo almacenar el contrato 1 en el disco privado.');
                }
                $rutaContrato1 = $ruta;
                $rutasNuevas[] = $ruta;
            }

            if ($archivo2 !== null) {
                $ruta = $archivo2->store("documentos/contratos/{$vehiculo->id_vehiculo}", config('filesystems.default', 'r2'));
                if ($ruta === false) {
                    throw new RuntimeException('No se pudo almacenar el contrato 2 en el disco privado.');
                }
                $rutaContrato2 = $ruta;
                $rutasNuevas[] = $ruta;
            }

            $rutasAnteriores = [];

            DB::transaction(function () use ($vehiculo, $rutaContrato1, $rutaContrato2, &$rutasAnteriores): void {
                $docExistente = Documentos_vehiculo::query()
                    ->where('id_vehiculo', $vehiculo->id_vehiculo)
                    ->lockForUpdate()
                    ->first();

                if ($docExistente !== null) {
                    $atributos = [
                        'id_tipo_contrato' => $vehiculo->id_tipo_contrato ?? $docExistente->id_tipo_contrato,
                    ];

                    if ($rutaContrato1 !== null) {
                        if ($docExistente->ruta_contrato !== null && $docExistente->ruta_contrato !== $rutaContrato1) {
                            $rutasAnteriores[] = $docExistente->ruta_contrato;
                        }
                        $atributos['ruta_contrato'] = $rutaContrato1;
                    }

                    if ($rutaContrato2 !== null) {
                        if ($docExistente->ruta_contrato_2 !== null && $docExistente->ruta_contrato_2 !== $rutaContrato2) {
                            $rutasAnteriores[] = $docExistente->ruta_contrato_2;
                        }
                        $atributos['ruta_contrato_2'] = $rutaContrato2;
                    }

                    $docExistente->update($atributos);
                } else {
                    Documentos_vehiculo::create([
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'id_tipo_contrato' => $vehiculo->id_tipo_contrato,
                        'ruta_contrato' => $rutaContrato1,
                        'ruta_contrato_2' => $rutaContrato2,
                    ]);
                }
            });

            foreach ($rutasAnteriores as $rutaAnterior) {
                if (Storage::disk(config('filesystems.default', 'r2'))->exists($rutaAnterior)) {
                    Storage::disk(config('filesystems.default', 'r2'))->delete($rutaAnterior);
                }
            }
        } catch (Throwable $exception) {
            if ($rutasNuevas !== []) {
                Storage::disk(config('filesystems.default', 'r2'))->delete($rutasNuevas);
            }
            throw $exception;
        }
    }

    public function descargarContrato(Vehiculo $vehiculo, int $numero = 1): StreamedResponse
    {
        $documento = Documentos_vehiculo::query()
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->first();

        $ruta = $numero === 2 ? $documento?->ruta_contrato_2 : $documento?->ruta_contrato;

        if ($numero === 1 && is_string($ruta) && trim($ruta) !== '') {
            $validacion = ValidacionDocumento::query()
                ->where('placa', $vehiculo->id_vehiculo)
                ->orderByDesc('id')
                ->first(['ruta_contrato_generado']);

            $rutaTrim = trim($ruta);
            $esConstanciaDuplicada = (is_string($documento?->ruta_constancia) && trim($documento->ruta_constancia) === $rutaTrim)
                || (is_string($validacion?->ruta_contrato_generado) && trim($validacion->ruta_contrato_generado) === $rutaTrim);

            if ($esConstanciaDuplicada) {
                abort(404);
            }
        }

        abort_unless(
            is_string($ruta)
                && trim($ruta) !== ''
                && Storage::disk(config('filesystems.default', 'r2'))->exists($ruta),
            404,
        );

        $extension = pathinfo($ruta, PATHINFO_EXTENSION);
        $sufijo = $numero === 2 ? '_2' : '';
        $nombreDescarga = $extension !== ''
            ? "Contrato{$sufijo}_{$vehiculo->id_vehiculo}.{$extension}"
            : "Contrato{$sufijo}_{$vehiculo->id_vehiculo}";

        return Storage::disk(config('filesystems.default', 'r2'))->download(
            $ruta,
            $nombreDescarga,
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }

    public function subirDocumentoVehiculoNuevo(Vehiculo $vehiculo, string $tipo, UploadedFile $archivo): void
    {
        $mapaColumnas = [
            'matricula' => 'ruta_matricula',
            'revision' => 'ruta_revision',
            'factura' => 'ruta_factura',
        ];

        if (! isset($mapaColumnas[$tipo])) {
            throw ValidationException::withMessages([
                'tipo' => 'Tipo de documento no permitido.',
            ]);
        }

        $esNuevo = strtolower(trim((string) ($vehiculo->metodo_ingreso ?? ''))) === 'nuevos';
        if ($tipo === 'factura' && ! $esNuevo) {
            throw ValidationException::withMessages([
                'archivo' => 'La carga directa de factura aplica únicamente para vehículos ingresados en la categoría «Nuevos».',
            ]);
        }

        $columna = $mapaColumnas[$tipo];

        // Almacenamiento privado y seguro exclusivamente en disco local (nunca en public)
        $rutaNueva = $archivo->store("documentos/vehiculos/{$vehiculo->id_vehiculo}/{$tipo}", config('filesystems.default', 'r2'));
        if ($rutaNueva === false) {
            throw new RuntimeException('No se pudo almacenar el documento en el disco privado.');
        }

        $rutaAnterior = null;

        try {
            DB::transaction(function () use ($vehiculo, $columna, $rutaNueva, &$rutaAnterior): void {
                $docExistente = Documentos_vehiculo::query()
                    ->where('id_vehiculo', $vehiculo->id_vehiculo)
                    ->lockForUpdate()
                    ->first();

                if ($docExistente !== null) {
                    $rutaAnterior = $docExistente->{$columna};
                    $docExistente->update([
                        $columna => $rutaNueva,
                    ]);
                } else {
                    Documentos_vehiculo::create([
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'id_tipo_contrato' => $vehiculo->id_tipo_contrato,
                        $columna => $rutaNueva,
                    ]);
                }
            });
        } catch (Throwable $exception) {
            Storage::disk(config('filesystems.default', 'r2'))->delete($rutaNueva);
            throw $exception;
        }

        if (is_string($rutaAnterior)
            && $rutaAnterior !== ''
            && $rutaAnterior !== $rutaNueva
            && Storage::disk(config('filesystems.default', 'r2'))->exists($rutaAnterior)) {
            Storage::disk(config('filesystems.default', 'r2'))->delete($rutaAnterior);
        }
    }

    public function servirDocumentoExpediente(
        Vehiculo $vehiculo,
        string $tipo,
        bool $inline,
        bool $puedeVerFinancieros,
    ): StreamedResponse {
        if ($tipo === 'comprobante_pago') {
            abort_unless($puedeVerFinancieros, 403, 'No tienes permiso para acceder a comprobantes de pago.');
        }

        $documento = Documentos_vehiculo::query()
            ->where('id_vehiculo', $vehiculo->id_vehiculo)
            ->first();

        $validacion = ValidacionDocumento::query()
            ->where('placa', $vehiculo->id_vehiculo)
            ->orderByDesc('id')
            ->first();

        $rutaContratoRaw = $documento?->ruta_contrato;
        $esContratoDuplicadoConConstancia = is_string($rutaContratoRaw)
            && trim($rutaContratoRaw) !== ''
            && (
                (is_string($documento?->ruta_constancia) && trim($documento->ruta_constancia) === trim($rutaContratoRaw))
                || (is_string($validacion?->ruta_contrato_generado) && trim($validacion->ruta_contrato_generado) === trim($rutaContratoRaw))
            );
        $rutaContratoLegal = $esContratoDuplicadoConConstancia ? null : $rutaContratoRaw;

        $mapaRutas = [
            'matricula' => $documento?->ruta_matricula ?? $validacion?->ruta_documento,
            'cuv' => $documento?->ruta_cuv ?? $validacion?->ruta_cuv,
            'revision' => $documento?->ruta_revision,
            'factura' => $documento?->ruta_factura,
            'contrato' => $rutaContratoLegal,
            'contrato_2' => $documento?->ruta_contrato_2,
            'cedula' => $validacion?->ruta_cedula_cliente,
            'constancia' => $documento?->ruta_constancia ?? $validacion?->ruta_contrato_generado,
            'acta_entrega' => $documento?->ruta_acta_entrega,
            'impronta' => $documento?->ruta_impronta,
            'comprobante_pago' => $documento?->ruta_comprobante_pago ?? $validacion?->ruta_comprobante_pago,
        ];

        abort_unless(array_key_exists($tipo, $mapaRutas), 404);

        $ruta = $mapaRutas[$tipo];
        abort_unless(is_string($ruta) && trim($ruta) !== '', 404);

        $diskName = 'local';
        if (! Storage::disk('local')->exists($ruta)) {
            $defaultDisk = (string) config('filesystems.default', 'r2');
            if ($defaultDisk !== 'public' && Storage::disk($defaultDisk)->exists($ruta)) {
                $diskName = $defaultDisk;
            } else {
                abort(404);
            }
        }

        if ($inline) {
            return Storage::disk($diskName)->response($ruta, null, [
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $extension = pathinfo($ruta, PATHINFO_EXTENSION);
        if ($tipo === 'constancia') {
            $nombreDescarga = $extension !== ''
                ? "Constancia_de_compra_{$vehiculo->id_vehiculo}.{$extension}"
                : "Constancia_de_compra_{$vehiculo->id_vehiculo}";
        } elseif ($tipo === 'contrato' || $tipo === 'contrato_2') {
            $sufijo = $tipo === 'contrato_2' ? '_2' : '';
            $nombreDescarga = $extension !== ''
                ? "Contrato{$sufijo}_{$vehiculo->id_vehiculo}.{$extension}"
                : "Contrato{$sufijo}_{$vehiculo->id_vehiculo}";
        } else {
            $nombreDescarga = $extension !== ''
                ? "{$tipo}-{$vehiculo->id_vehiculo}.{$extension}"
                : "{$tipo}-{$vehiculo->id_vehiculo}";
        }

        return Storage::disk($diskName)->download(
            $ruta,
            $nombreDescarga,
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }

    /**
     * Registra directamente en la tabla nativa `custodia_documentos_vehiculos` los ítems
     * (Matrícula, RTV y Llaves con su cantidad) que el Vendedor (Asesor) marcó como recibidos
     * en el Checklist de Recepción de vehículos Particular, dejándolos en estado `en_poder_asesor`
     * para que aparezcan en "C. Entrega - Recepción de Documentos y Llaves por Patio" y pueda
     * disparar la solicitud de entrega hacia Administración desde la misma tabla.
     *
     * @param  array<string, mixed>  $docChecklist
     */
    /**
     * Sincroniza los 4 documentos físicos del Paso 4 (categoría Particular) enviados
     * desde Validación de Documentos hacia la tabla de custodia en Inventario para
     * que Administración confirme su recepción física.
     *
     * @param  array<string, mixed>  $itemsMarcados
     */
    public function sincronizarDocsFisicosParticularHaciaAdmin(
        Vehiculo $vehiculo,
        ?User $usuarioEnvia,
        array $itemsMarcados,
        ?string $observacion,
        CarbonInterface $momento,
    ): void {
        $patioAdmin = Patio::query()
            ->where('nombre', 'like', '%Matriz%')
            ->orWhere('nombre', 'like', '%Administraci%')
            ->first()
            ?? ($vehiculo->id_patio ? Patio::query()->find($vehiculo->id_patio) : null)
            ?? Patio::firstOrCreate(['nombre' => 'Administración / Oficina Matriz']);

        $obsLimpia = $observacion !== null && trim($observacion) !== ''
            ? 'Enviado desde Documentos (Paso 4) · '.trim($observacion)
            : 'Enviado desde Documentos (Paso 4) a Administración';

        foreach (CustodiaDocumentoVehiculo::ITEMS_DOCS_FISICOS_ADMIN as $clave => $etiqueta) {
            if (! (bool) ($itemsMarcados[$clave] ?? false)) {
                continue;
            }

            $ultimo = CustodiaDocumentoVehiculo::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->where('item', $clave)
                ->latest('id_custodia')
                ->lockForUpdate()
                ->first();

            if ($ultimo !== null && $ultimo->estado === 'recibido') {
                continue;
            }

            if ($ultimo !== null && $ultimo->estado === 'pendiente_recepcion') {
                $ultimo->update([
                    'usuario_entrega_id' => $usuarioEnvia?->id ?? $ultimo->usuario_entrega_id,
                    'patio_destino_id' => $ultimo->patio_destino_id ?? $patioAdmin->id_patio,
                    'observacion' => mb_substr($obsLimpia, 0, 500),
                    'solicitado_en' => $momento,
                ]);

                continue;
            }

            CustodiaDocumentoVehiculo::create([
                'id_vehiculo' => $vehiculo->id_vehiculo,
                'item' => $clave,
                'estado' => 'pendiente_recepcion',
                'usuario_entrega_id' => $usuarioEnvia?->id,
                'usuario_recepcion_id' => null,
                'patio_destino_id' => $patioAdmin->id_patio,
                'patio_actual_id' => $vehiculo->id_patio,
                'observacion' => mb_substr($obsLimpia, 0, 500),
                'solicitado_en' => $momento,
            ]);
        }
    }

    public function registrarRecepcionDesdeChecklistVendedor(
        Vehiculo $vehiculo,
        User $vendedor,
        array $docChecklist,
        ?Carbon $fecha = null,
    ): void {
        $momento = $fecha ?? now();
        $obsExtra = trim((string) ($docChecklist['observacion'] ?? ''));
        $docsLista = array_map(
            static fn (mixed $d): string => mb_strtolower(trim((string) $d), 'UTF-8'),
            is_array($vehiculo->documentos_recibidos_asesor) ? $vehiculo->documentos_recibidos_asesor : [],
        );

        $tieneMatricula = (bool) ($docChecklist['tiene_matricula'] ?? false)
            || collect($docsLista)->contains(static fn (string $d): bool => str_contains($d, 'matrícula') || str_contains($d, 'matricula'));
        $tieneRtv = (bool) ($docChecklist['tiene_rtv'] ?? false)
            || collect($docsLista)->contains(static fn (string $d): bool => str_contains($d, 'rtv') || str_contains($d, 'revisión') || str_contains($d, 'revision'));

        $cantidadLlaves = (bool) ($docChecklist['tiene_llaves'] ?? false)
            ? max(1, (int) ($docChecklist['cantidad_llaves_recibidas'] ?? 1))
            : max(0, (int) ($vehiculo->llaves_recibidas_asesor ?? 0));

        $itemsRecibidos = [];
        if ($tieneMatricula) {
            $itemsRecibidos['matricula'] = 'Recibido por el asesor en Checklist de Recepción'
                .($obsExtra !== '' ? " · {$obsExtra}" : '');
        }
        if ($tieneRtv) {
            $itemsRecibidos['rtv'] = 'Recibido por el asesor en Checklist de Recepción'
                .($obsExtra !== '' ? " · {$obsExtra}" : '');
        }
        if ($cantidadLlaves > 0) {
            $itemsRecibidos['llaves'] = sprintf(
                'Recibido por el asesor (%d llave%s)%s',
                $cantidadLlaves,
                $cantidadLlaves === 1 ? '' : 's',
                $obsExtra !== '' ? " · {$obsExtra}" : '',
            );
        }

        if ($itemsRecibidos === []) {
            return;
        }

        $patioActualId = $vehiculo->id_patio ?? $vendedor->id_patio;

        foreach ($itemsRecibidos as $claveItem => $observacion) {
            $ultimoRegistro = CustodiaDocumentoVehiculo::query()
                ->where('id_vehiculo', $vehiculo->id_vehiculo)
                ->where('item', $claveItem)
                ->orderByDesc('id_custodia')
                ->lockForUpdate()
                ->first();

            // No sobrescribir si ya fue enviado a recepción o ya fue recibido por Administración/Patio
            if ($ultimoRegistro !== null && in_array($ultimoRegistro->estado, ['pendiente_recepcion', 'recibido'], true)) {
                continue;
            }

            if ($ultimoRegistro !== null && $ultimoRegistro->estado === 'en_poder_asesor') {
                $ultimoRegistro->update([
                    'usuario_entrega_id' => $vendedor->id,
                    'usuario_recepcion_id' => $vendedor->id,
                    'patio_actual_id' => $patioActualId,
                    'observacion' => mb_substr($observacion, 0, 500),
                    'solicitado_en' => $momento,
                    'recibido_en' => $momento,
                ]);
            } else {
                CustodiaDocumentoVehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'item' => $claveItem,
                    'estado' => 'en_poder_asesor',
                    'usuario_entrega_id' => $vendedor->id,
                    'usuario_recepcion_id' => $vendedor->id,
                    'patio_destino_id' => null,
                    'patio_actual_id' => $patioActualId,
                    'observacion' => mb_substr($observacion, 0, 500),
                    'solicitado_en' => $momento,
                    'recibido_en' => $momento,
                ]);
            }
        }
    }
}

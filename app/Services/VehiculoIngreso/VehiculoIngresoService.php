<?php

namespace App\Services\VehiculoIngreso;

use App\Models\AlistamientoVehiculo;
use App\Models\Clase_Vehiculo;
use App\Models\Cliente;
use App\Models\Color_vehiculo;
use App\Models\Documentos_vehiculo;
use App\Models\Estado_vehiculo;
use App\Models\Imagen_vehiculo;
use App\Models\LoteProveedor;
use App\Models\Marca_vehiculo;
use App\Models\Movimientos_vehiculo;
use App\Models\Pais;
use App\Models\Proveedor;
use App\Models\Servicio;
use App\Models\Tipo_combustible;
use App\Models\Tipo_movimiento;
use App\Models\TipoCliente;
use App\Models\TipoContrato;
use App\Models\TipoVehiculo;
use App\Models\Transmision;
use App\Models\ValidacionDocumento;
use App\Models\Vehiculo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class VehiculoIngresoService
{
    public function registrarIngreso(Request $request): RedirectResponse
    {
        if ($request->input('categoria_ingreso') === 'nuevos') {
            return $this->registrarVehiculoNuevo($request);
        }

        $validacionIdInicial = $request->validate([
            'validacion_id' => ['nullable', 'integer', 'exists:validacion_documentos,id'],
        ])['validacion_id'] ?? null;
        $validacionAuditoria = null;

        if ($validacionIdInicial !== null) {
            $validacionAuditoria = ValidacionDocumento::query()
                ->whereKey($validacionIdInicial)
                ->where('subido_por', $request->user()->id)
                ->where('estado_revision', 'borrador')
                ->firstOrFail();

            $request->merge($this->camposVehiculoDesdeAxis($validacionAuditoria, $request));
        }

        $plate = $request->input('id_vehiculo');

        if (is_string($plate)) {
            $request->merge(['id_vehiculo' => strtoupper(trim($plate))]);
        }

        foreach (['tipo_vehiculo', 'servicio'] as $field) {
            $value = $request->input($field);

            if (is_string($value)) {
                $normalizedValue = mb_strtoupper(trim($value), 'UTF-8');
                $request->merge([$field => $normalizedValue === '' ? null : $normalizedValue]);
            }
        }

        $this->resolverCatalogosRapidosDesdeTexto($request);

        $validated = $request->validate([
            'id_vehiculo' => ['required', 'string', 'max:20', 'unique:vehiculos,id_vehiculo'],
            'categoria_ingreso' => ['nullable', 'string', 'in:particular,empresa'],
            'es_ingreso_lote' => ['nullable', 'boolean'],
            'validacion_id' => ['nullable', 'integer', 'exists:validacion_documentos,id'],
            'comentario_solicitud' => ['nullable', 'string', 'max:2000'],
            'ultima_fecha_revision' => [
                $validacionAuditoria !== null ? 'required' : 'nullable',
                'string',
                'max:100',
                ...($validacionAuditoria !== null ? ['date_format:d-m-Y H:i:s'] : []),
            ],
            'fecha_caducidad_revision' => ['nullable', 'date_format:Y-m-d'],
            'lugar_revision' => ['nullable', 'string', 'max:150'],
            'documento_matricula' => [
                'nullable',
                'file',
                'extensions:pdf,jpg,jpeg,png,webp',
                'mimetypes:application/pdf,application/x-pdf,application/acrobat,applications/vnd.pdf,text/pdf,text/x-pdf,application/octet-stream,image/jpeg,image/png,image/webp',
                'max:20480',
            ],
            'imagenes' => ['nullable', 'array', 'max:10'],
            'imagenes.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'id_marca' => ['required', 'exists:marca_vehiculos,id_marca'],
            'id_clase' => ['required', 'exists:clase_vehiculos,id_clase'],
            'id_pais' => ['required', 'exists:paises,id_pais'],
            'id_color' => ['required', 'exists:color_vehiculos,id_color'],
            'id_tipo_combustible' => ['required', 'exists:tipo_combustibles,id_tipo_combustible'],
            'id_transmision' => ['required', 'exists:transmisiones,id_transmision'],
            'id_patio' => ['nullable', 'exists:patios,id_patio'],
            'id_proveedor' => [
                $request->input('categoria_ingreso') === 'empresa' ? 'required' : 'nullable',
                'exists:proveedores,id_proveedor',
            ],
            'lugar_retiro' => [
                $request->input('categoria_ingreso') === 'empresa' ? 'required' : 'nullable',
                'string',
                'max:255',
            ],
            'usuario_conductor_id' => ['nullable', 'integer', 'exists:users,id'],
            'usuario_alistamiento_id' => ['nullable', 'integer', 'exists:users,id'],
            'cantidad_llaves_confirmadas' => ['nullable', 'integer', 'min:0', 'max:10'],
            'modelo' => ['required', 'string', 'max:100'],
            'anio' => ['required', 'integer', 'min:1980', 'max:'.(date('Y') + 1)],
            'motor' => ['required', 'string', 'max:100', 'unique:vehiculos,motor'],
            'chasis' => ['required', 'string', 'max:100', 'unique:vehiculos,chasis'],
            'cilindraje' => ['required', 'string', 'max:100'],
            'servicio' => ['nullable', 'string', 'max:100'],
            'tipo_vehiculo' => ['nullable', 'string', 'max:100'],
            'kilometraje' => ['nullable', 'integer', 'min:0'],
            'costo_adquisicion' => ['required', 'numeric', 'min:0'],
            'tiene_descuento_multas' => ['nullable', 'boolean'],
            'descuento_multas' => [
                ($request->input('categoria_ingreso') ?? 'particular') === 'particular'
                && $request->boolean('tiene_descuento_multas')
                    ? 'required'
                    : 'nullable',
                'numeric',
                'min:0',
                ...(($request->input('categoria_ingreso') ?? 'particular') === 'particular'
                    && $request->boolean('tiene_descuento_multas')
                    ? ['lte:costo_adquisicion']
                    : []),
            ],
            'forma_pago' => [
                ($request->input('categoria_ingreso') ?? 'particular') === 'particular' ? 'required' : 'nullable',
                'string',
                'in:contado,credito,cuotas_contado,cuotas',
            ],
            'precio_venta' => ['nullable', 'numeric', 'min:0', 'gte:costo_adquisicion'],
            'vendedor_cedula' => ['nullable', 'string', 'max:30'],
            'vendedor_nombre' => ['nullable', 'string', 'max:200'],
            'vendedor_telefono' => ['nullable', 'string', 'max:30'],
            'vendedor_direccion' => ['nullable', 'string', 'max:200'],
            'vendedor_correo' => ['nullable', 'email', 'max:120'],
        ], [
            'descuento_multas.lte' => 'El valor de descuento por multas no puede ser mayor al costo de adquisición del vehículo.',
        ]);

        $categoriaIngreso = $validated['categoria_ingreso'] ?? 'particular';
        if ($categoriaIngreso === 'empresa') {
            $validated['forma_pago'] = null;
        }
        $tieneDescuentoMultas = $categoriaIngreso === 'particular'
            && (bool) ($validated['tiene_descuento_multas'] ?? false);
        $validated['tiene_descuento_multas'] = $tieneDescuentoMultas;
        $validated['descuento_multas'] = $tieneDescuentoMultas
            ? round((float) ($validated['descuento_multas'] ?? 0), 2)
            : 0.00;
        $comentarioSolicitud = trim($validated['comentario_solicitud'] ?? '');
        $documentoMatricula = $validated['documento_matricula'] ?? null;
        unset(
            $validated['categoria_ingreso'],
            $validated['validacion_id'],
            $validated['comentario_solicitud'],
            $validated['documento_matricula'],
        );

        if ($validacionAuditoria === null && $categoriaIngreso === 'empresa') {
            return $this->enviarEmpresaARevision(
                $request,
                $validated,
                $documentoMatricula instanceof UploadedFile ? $documentoMatricula : null,
                $comentarioSolicitud,
            );
        }

        if ($validacionAuditoria === null && $documentoMatricula instanceof UploadedFile) {
            return $this->enviarDocumentoSinAuditoriaARevision(
                $request,
                $validated,
                $documentoMatricula,
                $comentarioSolicitud,
            );
        }

        if ($validacionAuditoria !== null) {
            return $this->enviarAuditoriaARevision(
                $request,
                $validacionAuditoria,
                $validated,
                $comentarioSolicitud,
            );
        }

        $placaNormalizada = strtoupper(preg_replace('/[^A-Z0-9]/', '', $validated['id_vehiculo']) ?? '');
        $auditoriaSinAprobacion = ValidacionDocumento::query()
            ->where('placa', $placaNormalizada)
            ->whereIn('estado_revision', ['borrador', 'pendiente', 'pendiente_comprobante', 'rechazada'])
            ->exists();

        if ($validacionAuditoria === null && $auditoriaSinAprobacion) {
            throw ValidationException::withMessages([
                'id_vehiculo' => 'Esta matrícula ya fue auditada y requiere revisión manual antes de ingresar al inventario.',
            ]);
        }

        $validated['id_estado'] = Estado_vehiculo::firstOrCreate(['nombre' => 'Creado'])->id_estado;
        $validated['metodo_ingreso'] = $categoriaIngreso;

        $images = $validated['imagenes'] ?? [];
        unset($validated['imagenes']);

        $imagePaths = [];

        foreach ($images as $image) {
            $imagePath = $image->store('vehiculos', config('filesystems.default', 'r2'));

            if (! is_string($imagePath)) {
                Storage::disk(config('filesystems.default', 'r2'))->delete($imagePaths);

                throw new RuntimeException('No se pudo guardar la imagen del vehículo.');
            }

            $imagePaths[] = $imagePath;
        }

        try {
            DB::transaction(function () use ($request, $validated, $imagePaths, $validacionAuditoria): void {
                if ($validacionAuditoria !== null) {
                    $validacionBloqueada = ValidacionDocumento::query()
                        ->whereKey($validacionAuditoria->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($validacionBloqueada->subido_por !== $validacionAuditoria->subido_por
                        || $validacionBloqueada->estado_revision !== 'borrador'
                        || $validacionBloqueada->placa !== $validated['id_vehiculo']) {
                        throw ValidationException::withMessages([
                            'validacion_id' => 'La auditoría ya no está disponible para registrar este vehículo.',
                        ]);
                    }
                }

                $tipoVehiculo = $validated['tipo_vehiculo'] ?? null;
                $servicio = $validated['servicio'] ?? null;
                $vendedorCedula = trim((string) ($validated['vendedor_cedula'] ?? ''));
                $vendedorDatos = [
                    'nombre_completo' => $validated['vendedor_nombre'] ?? '',
                    'telefono' => $validated['vendedor_telefono'] ?? '',
                    'direccion' => $validated['vendedor_direccion'] ?? '',
                    'correo' => $validated['vendedor_correo'] ?? '',
                ];
                unset(
                    $validated['tipo_vehiculo'],
                    $validated['servicio'],
                    $validated['forma_pago'],
                    $validated['vendedor_cedula'],
                    $validated['vendedor_nombre'],
                    $validated['vendedor_telefono'],
                    $validated['vendedor_direccion'],
                    $validated['vendedor_correo'],
                );

                $clienteVendedor = null;
                if ($vendedorCedula !== '') {
                    $clienteVendedor = Cliente::sincronizarConRol($vendedorCedula, $vendedorDatos, TipoCliente::VENDEDOR);
                    $validated['id_cliente_vendedor'] = $clienteVendedor->id_cliente;
                }

                $validated['id_tipo_vehiculo'] = $tipoVehiculo === null
                    ? null
                    : TipoVehiculo::firstOrCreate(['nombre' => $tipoVehiculo])->id_tipo_vehiculo;
                $validated['id_servicio'] = $servicio === null
                    ? null
                    : Servicio::firstOrCreate(['nombre' => $servicio])->id_servicio;

                $vehiculo = Vehiculo::create($validated);

                $esIngresoLoteDirecto = $categoriaIngreso !== 'empresa'
                    || (bool) ($validated['es_ingreso_lote'] ?? true);

                if (in_array($categoriaIngreso, ['empresa', 'nuevos'], true) && $esIngresoLoteDirecto && ! empty($vehiculo->id_proveedor)) {
                    LoteProveedor::registrarVehiculoEnLote(
                        (int) $vehiculo->id_proveedor,
                        $vehiculo->created_at ?? now(),
                        $vehiculo,
                        $validacionAuditoria,
                        $request->user(),
                    );
                }

                foreach ($imagePaths as $index => $imagePath) {
                    Imagen_vehiculo::create([
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'ruta_imagen' => $imagePath,
                        'es_principal' => $index === 0,
                    ]);
                }

                if ($validacionAuditoria !== null) {
                    Documentos_vehiculo::create([
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'ruta_matricula' => $validacionAuditoria->ruta_documento,
                    ]);

                    $validacionBloqueada->update(['estado_revision' => 'registrada']);
                }

                $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Ingreso a Inventario']);
                $detalleVendedor = $clienteVendedor !== null
                    ? sprintf(' · Vendedor: %s (CI: %s)', $clienteVendedor->nombre_completo, $clienteVendedor->cedula)
                    : '';
                $proveedor = $vehiculo->id_proveedor !== null
                    ? Proveedor::query()->find($vehiculo->id_proveedor)
                    : null;
                $detalleProveedor = $proveedor !== null
                    ? sprintf(' · Proveedor: %s (%s)', $proveedor->nombre, $proveedor->ruc_cedula ?? $proveedor->cedula ?? 'S/N')
                    : '';
                $detalleRetiro = is_string($vehiculo->lugar_retiro) && trim($vehiculo->lugar_retiro) !== ''
                    ? sprintf(' · Lugar de retiro: %s', trim($vehiculo->lugar_retiro))
                    : '';

                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                    'id_usuario' => $request->user()->id,
                    'descripcion' => sprintf(
                        'Ingreso de vehículo al inventario (%s %s)%s%s%s.',
                        $vehiculo->modelo,
                        (string) $vehiculo->anio,
                        $detalleVendedor,
                        $detalleProveedor,
                        $detalleRetiro,
                    ),
                    'fecha_movimiento' => now(),
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk(config('filesystems.default', 'r2'))->delete($imagePaths);

            throw $exception;
        }

        return redirect()
            ->route('vehiculos.create')
            ->with('success', 'Vehículo ingresado exitosamente al inventario.');
    }

    /**
     * @param  array<string, mixed>  $datosOficiales
     * @return list<string>
     */
    public function camposAxisPendientes(array $datosOficiales): array
    {
        $camposFormulario = [
            'id_vehiculo' => 'placa',
            'id_marca' => 'marca',
            'id_clase' => 'clase',
            'id_pais' => 'pais',
            'id_color' => 'color',
            'modelo' => 'modelo',
            'anio' => 'anio',
            'motor' => 'motor',
            'chasis' => 'chasis',
            'cilindraje' => 'cilindraje',
        ];
        $pendientes = [];

        foreach ($camposFormulario as $campoFormulario => $campoAxis) {
            $valor = $datosOficiales[$campoAxis] ?? null;
            $datoAusente = ! is_string($valor) || trim($valor) === '';

            if ($campoFormulario === 'anio' && ! $datoAusente) {
                $anio = filter_var($valor, FILTER_VALIDATE_INT);
                $datoAusente = $anio === false || $anio < 1980 || $anio > (int) date('Y') + 1;
            }

            if ($datoAusente) {
                $pendientes[] = $campoFormulario;
            }
        }

        return $pendientes;
    }

    /**
     * @return array<string, mixed>
     */
    private function camposVehiculoDesdeAxis(ValidacionDocumento $validacion, Request $request): array
    {
        $datosOficiales = $validacion->datos_oficiales ?? [];
        $camposPendientes = $this->camposAxisPendientes($datosOficiales);
        $placaAxis = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) ($datosOficiales['placa'] ?? '')) ?? '');
        $placaExpediente = strtoupper(preg_replace('/[^A-Z0-9]/', '', $validacion->placa) ?? '');

        if ($placaAxis !== '' && $placaAxis !== $placaExpediente) {
            throw ValidationException::withMessages([
                'validacion_id' => 'La placa devuelta por AxisCloud no coincide con la matrícula auditada.',
            ]);
        }

        if (in_array('id_vehiculo', $camposPendientes, true)) {
            $placaManual = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) $request->input('id_vehiculo')) ?? '');

            if ($placaManual !== '' && $placaManual !== $placaExpediente) {
                throw ValidationException::withMessages([
                    'id_vehiculo' => 'La placa ingresada debe coincidir con la matrícula que se auditó.',
                ]);
            }
        }

        if (! Storage::disk(config('filesystems.default', 'r2'))->exists($validacion->ruta_documento)) {
            throw ValidationException::withMessages([
                'validacion_id' => 'No se encontró el archivo privado de la matrícula auditada. Vuelve a subirlo.',
            ]);
        }

        $valorAxis = fn (string $campoFormulario, string $campoAxis): mixed => in_array($campoFormulario, $camposPendientes, true)
            ? $request->input($campoFormulario)
            : trim((string) $datosOficiales[$campoAxis]);

        return [
            'id_vehiculo' => $valorAxis('id_vehiculo', 'placa'),
            'id_marca' => in_array('id_marca', $camposPendientes, true)
                ? $request->input('id_marca')
                : Marca_vehiculo::firstOrCreate(['nombre' => ucwords(mb_strtolower(trim($datosOficiales['marca']), 'UTF-8'))])->id_marca,
            'id_clase' => in_array('id_clase', $camposPendientes, true)
                ? $request->input('id_clase')
                : Clase_Vehiculo::firstOrCreate(['nombre' => ucwords(mb_strtolower(trim($datosOficiales['clase']), 'UTF-8'))])->id_clase,
            'id_pais' => in_array('id_pais', $camposPendientes, true)
                ? $request->input('id_pais')
                : Pais::firstOrCreate(['nombre' => ucwords(mb_strtolower(trim($datosOficiales['pais']), 'UTF-8'))])->id_pais,
            'id_color' => in_array('id_color', $camposPendientes, true)
                ? $request->input('id_color')
                : Color_vehiculo::firstOrCreate(['nombre' => ucwords(mb_strtolower(trim($datosOficiales['color']), 'UTF-8'))])->id_color,
            'modelo' => $valorAxis('modelo', 'modelo'),
            'anio' => in_array('anio', $camposPendientes, true)
                ? $request->input('anio')
                : (int) $datosOficiales['anio'],
            'motor' => $valorAxis('motor', 'motor'),
            'chasis' => $valorAxis('chasis', 'chasis'),
            'cilindraje' => $valorAxis('cilindraje', 'cilindraje'),
            'tipo_vehiculo' => trim((string) ($datosOficiales['tipo_vehiculo'] ?? '')) ?: null,
            'servicio' => trim((string) ($datosOficiales['servicio'] ?? '')) ?: null,
            'fecha_caducidad_revision' => AxisCloudService::normalizarFechaMysql(
                $datosOficiales['fecha_caducidad_revision']
                    ?? $datosOficiales['fecha_ultima_revision_hasta']
                    ?? null,
            ) ?? $request->input('fecha_caducidad_revision'),
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function enviarAuditoriaARevision(
        Request $request,
        ValidacionDocumento $validacion,
        array $validated,
        string $comentarioSolicitud,
    ): RedirectResponse {
        $placa = strtoupper(preg_replace('/[^A-Z0-9]/', '', $validated['id_vehiculo']) ?? '');

        if ($placa !== $validacion->placa) {
            throw ValidationException::withMessages([
                'id_vehiculo' => 'La placa de los datos de ingreso debe coincidir con la matrícula auditada.',
            ]);
        }

        if (Vehiculo::query()->whereKey($placa)->exists()) {
            throw ValidationException::withMessages([
                'id_vehiculo' => 'La placa ya existe en el inventario.',
            ]);
        }

        $imagenes = $validated['imagenes'] ?? [];
        unset($validated['imagenes']);
        $validated['id_vehiculo'] = $placa;
        $rutasImagenesTemporales = [];

        try {
            foreach ($imagenes as $imagen) {
                $rutaImagen = $imagen->store("validacion-documentos/{$validacion->id}/imagenes", config('filesystems.default', 'r2'));

                if (! is_string($rutaImagen)) {
                    throw new RuntimeException('No se pudo guardar una imagen del vehículo para revisión.');
                }

                $rutasImagenesTemporales[] = $rutaImagen;
            }

            $datosIngreso = [...$validated, 'imagenes' => $rutasImagenesTemporales];

            DB::transaction(function () use ($request, $validacion, $datosIngreso, $comentarioSolicitud): void {
                $validacionBloqueada = ValidacionDocumento::query()
                    ->whereKey($validacion->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($validacionBloqueada->subido_por !== $request->user()->id
                    || $validacionBloqueada->estado_revision !== 'borrador'
                    || $validacionBloqueada->placa !== $datosIngreso['id_vehiculo']) {
                    throw ValidationException::withMessages([
                        'validacion_id' => 'La auditoría ya no está disponible para enviar a revisión.',
                    ]);
                }

                $esIngresoLoteAuditoria = ($validacionBloqueada->categoria_ingreso ?? '') !== 'empresa'
                    || (bool) ($datosIngreso['es_ingreso_lote'] ?? true);

                $validacionBloqueada->update([
                    'estado_revision' => 'pendiente',
                    'es_ingreso_lote' => $esIngresoLoteAuditoria,
                    'forma_pago' => $validacionBloqueada->categoria_ingreso === 'empresa'
                        ? null
                        : ($datosIngreso['forma_pago'] ?? $validacionBloqueada->forma_pago),
                    'datos_ingreso' => $datosIngreso,
                    'comentario_solicitud' => $comentarioSolicitud === '' ? null : $comentarioSolicitud,
                ]);

                if (
                    in_array($validacionBloqueada->categoria_ingreso ?? '', ['empresa', 'nuevos'], true)
                    && $esIngresoLoteAuditoria
                    && ! empty($datosIngreso['id_proveedor'])
                ) {
                    LoteProveedor::registrarVehiculoEnLote(
                        (int) $datosIngreso['id_proveedor'],
                        $validacionBloqueada->created_at ?? now(),
                        null,
                        $validacionBloqueada,
                        $request->user(),
                    );
                }
            });
        } catch (Throwable $exception) {
            if ($rutasImagenesTemporales !== []
                && ! Storage::disk(config('filesystems.default', 'r2'))->delete($rutasImagenesTemporales)) {
                Log::warning('Could not remove temporary vehicle images after audited submission failed.', [
                    'validacion_id' => $validacion->id,
                    'file_paths' => $rutasImagenesTemporales,
                ]);
            }

            throw $exception;
        }

        return to_route('vehiculos.create')
            ->with('success', 'Auditoría enviada a revisión manual. El vehículo se incorporará al inventario solo si se aprueba.');
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function enviarDocumentoSinAuditoriaARevision(
        Request $request,
        array $validated,
        UploadedFile $documentoMatricula,
        string $comentarioSolicitud,
    ): RedirectResponse {
        $placa = strtoupper(preg_replace('/[^A-Z0-9]/', '', $validated['id_vehiculo']) ?? '');

        if (! preg_match('/^[A-Z0-9]{6,10}$/D', $placa)) {
            throw ValidationException::withMessages([
                'id_vehiculo' => 'Ingresa una placa válida para enviar el documento a revisión manual.',
            ]);
        }

        if (Vehiculo::query()->whereKey($placa)->exists()) {
            throw ValidationException::withMessages([
                'id_vehiculo' => 'La placa ya existe en el inventario.',
            ]);
        }

        $rutaDocumento = $documentoMatricula->store('validacion-documentos', config('filesystems.default', 'r2'));
        if (! is_string($rutaDocumento)) {
            throw ValidationException::withMessages([
                'documento_matricula' => 'No se pudo guardar la matrícula para revisión manual. Inténtalo nuevamente.',
            ]);
        }

        $rutasArchivosTemporales = [$rutaDocumento];
        try {
            $imagenes = $validated['imagenes'] ?? [];
            unset($validated['imagenes']);
            $validated['id_vehiculo'] = $placa;
            $rutasImagenesTemporales = [];

            foreach ($imagenes as $imagen) {
                $rutaImagen = $imagen->store("validacion-documentos/manual/{$placa}/imagenes", config('filesystems.default', 'r2'));

                if (! is_string($rutaImagen)) {
                    throw ValidationException::withMessages([
                        'imagenes' => 'No se pudo guardar una imagen del vehículo para revisión manual.',
                    ]);
                }

                $rutasImagenesTemporales[] = $rutaImagen;
                $rutasArchivosTemporales[] = $rutaImagen;
            }

            $datosIngreso = [...$validated, 'imagenes' => $rutasImagenesTemporales];
            $validacion = DB::transaction(fn (): ValidacionDocumento => ValidacionDocumento::create([
                'placa' => $placa,
                'ruta_documento' => $rutaDocumento,
                'mime_type' => $documentoMatricula->getMimeType() ?? 'application/octet-stream',
                'datos_documento' => ['placa' => $placa],
                'datos_oficiales' => [],
                'comparacion' => [[
                    'campo' => 'Auditoría automática',
                    'clave' => 'ocr',
                    'documento' => 'No procesado',
                    'sistema_web' => 'No consultado',
                    'coincide' => false,
                    'estado' => 'no_verificable',
                    'nota' => 'El servicio de reconocimiento no pudo procesar la matrícula. Verifica los datos con el documento adjunto.',
                    'critico' => false,
                ]],
                'alertas_criticas' => 0,
                'estado_revision' => 'pendiente',
                'forma_pago' => $datosIngreso['forma_pago'] ?? null,
                'subido_por' => $request->user()->id,
                'datos_ingreso' => $datosIngreso,
                'comentario_solicitud' => $comentarioSolicitud === '' ? null : $comentarioSolicitud,
            ]));
        } catch (Throwable $exception) {
            if (! Storage::disk(config('filesystems.default', 'r2'))->delete($rutasArchivosTemporales)) {
                Log::warning('Could not remove temporary files after a failed manual document submission.', [
                    'plate' => $placa,
                    'file_paths' => $rutasArchivosTemporales,
                ]);
            }

            throw $exception;
        }

        return to_route('vehiculos.create')
            ->with('success', 'Documento enviado a revisión manual sin auditoría automática.');
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function enviarEmpresaARevision(
        Request $request,
        array $validated,
        ?UploadedFile $documentoMatricula,
        string $comentarioSolicitud,
    ): RedirectResponse {
        $placa = strtoupper(preg_replace('/[^A-Z0-9]/', '', $validated['id_vehiculo']) ?? '');

        if (! preg_match('/^[A-Z0-9]{6,10}$/D', $placa)) {
            throw ValidationException::withMessages([
                'id_vehiculo' => 'Ingresa una placa válida para enviar el vehículo a revisión manual.',
            ]);
        }

        if (Vehiculo::query()->whereKey($placa)->exists()) {
            throw ValidationException::withMessages([
                'id_vehiculo' => 'La placa ya existe en el inventario.',
            ]);
        }

        $existePendiente = ValidacionDocumento::query()
            ->where('placa', $placa)
            ->whereIn('estado_revision', ['borrador', 'pendiente', 'pendiente_comprobante', 'rechazada'])
            ->exists();

        if ($existePendiente) {
            throw ValidationException::withMessages([
                'id_vehiculo' => 'Esta placa ya tiene un expediente en revisión.',
            ]);
        }

        $rutaDocumento = null;
        $mimeType = null;
        $rutasArchivosTemporales = [];

        if ($documentoMatricula !== null) {
            $rutaGuardada = $documentoMatricula->store('validacion-documentos', config('filesystems.default', 'r2'));
            if (! is_string($rutaGuardada)) {
                throw ValidationException::withMessages([
                    'documento_matricula' => 'No se pudo guardar la matrícula para revisión manual. Inténtalo nuevamente.',
                ]);
            }

            $rutaDocumento = $rutaGuardada;
            $mimeType = $documentoMatricula->getMimeType() ?? 'application/octet-stream';
            $rutasArchivosTemporales[] = $rutaGuardada;
        }

        $imagenes = $validated['imagenes'] ?? [];
        unset($validated['imagenes']);
        $validated['id_vehiculo'] = $placa;

        try {
            $validacion = DB::transaction(function () use (
                $request,
                $placa,
                $rutaDocumento,
                $mimeType,
                $validated,
                $imagenes,
                $comentarioSolicitud,
                &$rutasArchivosTemporales,
            ): ValidacionDocumento {
                $nombreMarca = isset($validated['id_marca'])
                    ? DB::table('marca_vehiculos')->where('id_marca', $validated['id_marca'])->value('nombre')
                    : null;

                $tipoContratoCompraVenta = TipoContrato::firstOrCreate(
                    ['nombre' => 'Contrato de compra y venta'],
                    ['requiere_documento' => true, 'cantidad_documentos' => 1],
                );

                $esIngresoLote = array_key_exists('es_ingreso_lote', $validated) && $validated['es_ingreso_lote'] !== null
                    ? (bool) $validated['es_ingreso_lote']
                    : true;

                $validacion = ValidacionDocumento::create([
                    'placa' => $placa,
                    'categoria_ingreso' => 'empresa',
                    'es_ingreso_lote' => $esIngresoLote,
                    'factura_pendiente' => false,
                    'id_tipo_contrato' => $tipoContratoCompraVenta->id_tipo_contrato,
                    'lugar_retiro' => isset($validated['lugar_retiro']) && trim((string) $validated['lugar_retiro']) !== ''
                        ? trim((string) $validated['lugar_retiro'])
                        : null,
                    'usuario_conductor_id' => $validated['usuario_conductor_id'] ?? null,
                    'usuario_alistamiento_id' => $validated['usuario_alistamiento_id'] ?? null,
                    'ruta_documento' => $rutaDocumento,
                    'mime_type' => $mimeType,
                    'datos_documento' => array_filter([
                        'placa' => $placa,
                        'marca' => is_string($nombreMarca) && trim($nombreMarca) !== '' ? trim($nombreMarca) : null,
                        'modelo' => isset($validated['modelo']) && trim((string) $validated['modelo']) !== '' ? trim((string) $validated['modelo']) : null,
                    ], static fn (mixed $v): bool => $v !== null),
                    'datos_oficiales' => [],
                    'comparacion' => [[
                        'campo' => 'Auditoría de matrícula (Empresa)',
                        'clave' => 'ocr',
                        'documento' => 'Pendiente de escaneo',
                        'sistema_web' => 'Pendiente de consulta',
                        'coincide' => false,
                        'estado' => 'no_verificable',
                        'nota' => 'Vehículo ingresado bajo categoría Empresa. Escanea y compara la matrícula desde este expediente.',
                        'critico' => false,
                    ]],
                    'alertas_criticas' => 0,
                    'estado_revision' => 'pendiente',
                    'forma_pago' => null,
                    'subido_por' => $request->user()->id,
                    'datos_ingreso' => [...$validated, 'imagenes' => []],
                    'comentario_solicitud' => $comentarioSolicitud === '' ? null : $comentarioSolicitud,
                ]);

                $estadoInicial = Estado_vehiculo::firstOrCreate(['nombre' => 'En Alistamiento']);
                $tipoVehiculoNombre = isset($validated['tipo_vehiculo']) && is_string($validated['tipo_vehiculo']) && trim($validated['tipo_vehiculo']) !== ''
                    ? trim($validated['tipo_vehiculo'])
                    : null;
                $servicioNombre = isset($validated['servicio']) && is_string($validated['servicio']) && trim($validated['servicio']) !== ''
                    ? trim($validated['servicio'])
                    : null;

                $idTipoVehiculo = $tipoVehiculoNombre === null
                    ? null
                    : TipoVehiculo::firstOrCreate(['nombre' => $tipoVehiculoNombre])->id_tipo_vehiculo;
                $idServicio = $servicioNombre === null
                    ? null
                    : Servicio::firstOrCreate(['nombre' => $servicioNombre])->id_servicio;

                $vehiculo = Vehiculo::create([
                    'id_vehiculo' => $placa,
                    'id_marca' => $validated['id_marca'],
                    'id_clase' => $validated['id_clase'],
                    'id_pais' => $validated['id_pais'],
                    'id_color' => $validated['id_color'],
                    'id_tipo_combustible' => $validated['id_tipo_combustible'],
                    'id_transmision' => $validated['id_transmision'],
                    'id_tipo_vehiculo' => $idTipoVehiculo,
                    'id_servicio' => $idServicio,
                    'id_tipo_contrato' => $tipoContratoCompraVenta->id_tipo_contrato,
                    'metodo_ingreso' => 'empresa',
                    'es_ingreso_lote' => $esIngresoLote,
                    'id_patio' => $validated['id_patio'] ?? null,
                    'id_estado' => $estadoInicial->id_estado,
                    'id_proveedor' => $validated['id_proveedor'] ?? null,
                    'estado_pago_proveedor' => LoteProveedor::ESTADO_PENDIENTE,
                    'modelo' => $validated['modelo'],
                    'anio' => (int) $validated['anio'],
                    'motor' => $validated['motor'],
                    'chasis' => $validated['chasis'],
                    'cilindraje' => $validated['cilindraje'],
                    'kilometraje' => $validated['kilometraje'] ?? null,
                    'costo_adquisicion' => $validated['costo_adquisicion'],
                    'tiene_descuento_multas' => false,
                    'descuento_multas' => 0.00,
                    'precio_venta' => $validated['precio_venta'] ?? null,
                    'fecha_caducidad_revision' => $validated['fecha_caducidad_revision'] ?? null,
                    'lugar_revision' => $validated['lugar_revision'] ?? null,
                    'lugar_retiro' => $validacion->lugar_retiro,
                    'usuario_conductor_id' => $validated['usuario_conductor_id'] ?? null,
                    'usuario_alistamiento_id' => $validated['usuario_alistamiento_id'] ?? null,
                    'cantidad_llaves_confirmadas' => (int) ($validated['cantidad_llaves_confirmadas'] ?? 0),
                    'llaves_en_posesion' => false,
                    'cantidad_llaves_fisicas' => 0,
                    'facturado' => false,
                    'factura_pendiente' => false,
                    'fecha_facturacion' => null,
                ]);

                foreach ($imagenes as $index => $imagen) {
                    $rutaImagen = $imagen->store('vehiculos', config('filesystems.default', 'r2'));

                    if (! is_string($rutaImagen)) {
                        throw ValidationException::withMessages([
                            'imagenes' => 'No se pudo guardar una imagen del vehículo.',
                        ]);
                    }

                    $rutasArchivosTemporales[] = $rutaImagen;

                    Imagen_vehiculo::create([
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'ruta_imagen' => $rutaImagen,
                        'es_principal' => $index === 0,
                    ]);
                }

                if ($rutaDocumento !== null) {
                    Documentos_vehiculo::create([
                        'id_vehiculo' => $vehiculo->id_vehiculo,
                        'ruta_matricula' => $rutaDocumento,
                    ]);
                }

                // Orden inicial en Alistamiento vinculada directamente al id_vehiculo real (bloqueada hasta "Confirmar Listo para Retirar")
                AlistamientoVehiculo::create([
                    'validacion_documento_id' => $validacion->id,
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'placa_referencia' => $placa,
                    'conductor_user_id' => null,
                    'user_id' => null,
                    'lugar_retiro' => $validacion->lugar_retiro,
                    'estado' => 'pendiente_validacion_documental',
                    'fecha_inicio' => now(),
                ]);

                if ($esIngresoLote && ! empty($validated['id_proveedor'])) {
                    LoteProveedor::registrarVehiculoEnLote(
                        (int) $validated['id_proveedor'],
                        $validacion->created_at ?? now(),
                        $vehiculo,
                        $validacion,
                        $request->user(),
                    );
                }

                $proveedor = $vehiculo->id_proveedor !== null
                    ? Proveedor::query()->find($vehiculo->id_proveedor)
                    : null;
                $detalleProveedor = $proveedor !== null
                    ? sprintf(' · Proveedor: %s (%s)', $proveedor->nombre, $proveedor->ruc_cedula ?? $proveedor->cedula ?? 'S/N')
                    : '';
                $detalleRetiro = is_string($vehiculo->lugar_retiro) && trim($vehiculo->lugar_retiro) !== ''
                    ? sprintf(' · Lugar de retiro: %s', trim($vehiculo->lugar_retiro))
                    : '';

                $tipoMovimiento = Tipo_movimiento::firstOrCreate(['nombre' => 'Ingreso de Vehículo (Empresa)']);
                Movimientos_vehiculo::create([
                    'id_vehiculo' => $vehiculo->id_vehiculo,
                    'id_tipo_movimiento' => $tipoMovimiento->id_tipo_movimiento,
                    'id_usuario' => $request->user()->id,
                    'descripcion' => sprintf(
                        'Ingreso de vehículo categoría Empresa registrado en tabla maestra (pendiente de facturación) (%s %s)%s%s.',
                        $vehiculo->modelo,
                        (string) $vehiculo->anio,
                        $detalleProveedor,
                        $detalleRetiro,
                    ),
                    'fecha_movimiento' => now(),
                ]);

                return $validacion;
            });
        } catch (Throwable $exception) {
            if ($rutasArchivosTemporales !== [] && ! Storage::disk(config('filesystems.default', 'r2'))->delete($rutasArchivosTemporales)) {
                Log::warning('Could not remove temporary files after a failed company vehicle submission.', [
                    'plate' => $placa,
                    'file_paths' => $rutasArchivosTemporales,
                ]);
            }

            throw $exception;
        }

        return to_route('vehiculos.create')
            ->with('success', 'Vehículo de categoría Empresa enviado a revisión manual.');
    }

    private function registrarVehiculoNuevo(Request $request): RedirectResponse
    {
        $placaNormalizada = $this->normalizarPlacaOpcional($request->input('id_vehiculo'));
        $request->merge([
            'id_vehiculo' => $placaNormalizada,
            'marca_nombre' => is_string($request->input('marca_nombre'))
                ? trim($request->input('marca_nombre'))
                : null,
            'color_nombre' => is_string($request->input('color_nombre'))
                ? trim($request->input('color_nombre'))
                : null,
            'modelo' => is_string($request->input('modelo'))
                ? trim($request->input('modelo'))
                : null,
        ]);

        foreach (['tipo_vehiculo', 'servicio'] as $field) {
            $value = $request->input($field);

            if (is_string($value)) {
                $normalizedValue = mb_strtoupper(trim($value), 'UTF-8');
                $request->merge([$field => $normalizedValue === '' ? null : $normalizedValue]);
            }
        }

        $this->resolverCatalogosRapidosDesdeTexto($request);

        $validated = $request->validate([
            'id_vehiculo' => ['nullable', 'string', 'max:10', 'unique:vehiculos,id_vehiculo'],
            'marca_nombre' => ['required', 'string', 'max:100'],
            'modelo' => ['required', 'string', 'max:100'],
            'anio' => ['required', 'integer', 'min:1980', 'max:'.((int) date('Y') + 1)],
            'color_nombre' => ['required', 'string', 'max:100'],
            'imagenes' => ['nullable', 'array', 'max:10'],
            'imagenes.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'id_clase' => ['nullable', 'integer', 'exists:clase_vehiculos,id_clase'],
            'id_pais' => ['nullable', 'integer', 'exists:paises,id_pais'],
            'motor' => ['nullable', 'string', 'max:100'],
            'chasis' => ['nullable', 'string', 'max:100'],
            'cilindraje' => ['nullable', 'string', 'max:100'],
            'servicio' => ['nullable', 'string', 'max:100'],
            'tipo_vehiculo' => ['nullable', 'string', 'max:100'],
            'fecha_caducidad_revision' => ['nullable', 'date_format:Y-m-d'],
            'id_proveedor' => ['required', 'integer', 'exists:proveedores,id_proveedor'],
            'lugar_retiro' => ['required', 'string', 'max:255'],
            'usuario_conductor_id' => ['nullable', 'integer', 'exists:users,id'],
            'usuario_alistamiento_id' => ['nullable', 'integer', 'exists:users,id'],
        ], [
            'id_proveedor.required' => 'Debes seleccionar el proveedor para vehículos en categoría Nuevos.',
            'lugar_retiro.required' => 'Debes indicar el lugar de retiro para vehículos en categoría Nuevos.',
        ]);

        $images = $validated['imagenes'] ?? [];
        $imagePaths = [];

        foreach ($images as $image) {
            $imagePath = $image->store('vehiculos', config('filesystems.default', 'r2'));

            if (! is_string($imagePath)) {
                Storage::disk(config('filesystems.default', 'r2'))->delete($imagePaths);

                throw new RuntimeException('No se pudo guardar la imagen del vehículo.');
            }

            $imagePaths[] = $imagePath;
        }

        try {
            $placaFinal = DB::transaction(function () use ($validated, $imagePaths, $request): string {
                $placaFinal = $validated['id_vehiculo'] ?? $this->generarPlacaTemporalUnica();
                $marca = $this->resolverMarcaPorNombre($validated['marca_nombre']);
                $color = $this->resolverColorPorNombre($validated['color_nombre']);

                $idClase = $validated['id_clase']
                    ?? Clase_Vehiculo::firstOrCreate(['nombre' => 'POR DEFINIR'])->id_clase;
                $idPais = $validated['id_pais']
                    ?? Pais::firstOrCreate(['nombre' => 'POR DEFINIR'])->id_pais;
                $idCombustible = Tipo_combustible::firstOrCreate(['nombre' => 'POR DEFINIR'])->id_tipo_combustible;
                $idTransmision = Transmision::firstOrCreate(['nombre' => 'POR DEFINIR'])->id_transmision;
                $tipoContratoPropietario = TipoContrato::firstOrCreate(
                    ['nombre' => 'Propietario Optimus'],
                    ['requiere_documento' => false, 'cantidad_documentos' => 0],
                );

                $tipoVehiculo = $validated['tipo_vehiculo'] ?? null;
                $servicio = $validated['servicio'] ?? null;

                $idTipoVehiculo = $tipoVehiculo === null
                    ? null
                    : TipoVehiculo::firstOrCreate(['nombre' => $tipoVehiculo])->id_tipo_vehiculo;
                $idServicio = $servicio === null
                    ? null
                    : Servicio::firstOrCreate(['nombre' => $servicio])->id_servicio;

                $motor = isset($validated['motor']) && trim($validated['motor']) !== ''
                    ? strtoupper(trim($validated['motor']))
                    : 'PENDIENTE';
                $chasis = isset($validated['chasis']) && trim($validated['chasis']) !== ''
                    ? strtoupper(trim($validated['chasis']))
                    : 'PENDIENTE';
                $cilindraje = isset($validated['cilindraje']) && trim($validated['cilindraje']) !== ''
                    ? trim($validated['cilindraje'])
                    : 'POR DEFINIR';

                $lugarRetiro = trim((string) $validated['lugar_retiro']);
                $idProveedor = (int) $validated['id_proveedor'];
                $usuarioConductorId = $validated['usuario_conductor_id'] ?? null;
                $modeloNormalizado = mb_strtoupper($validated['modelo'], 'UTF-8');

                $datosIngreso = [
                    'id_vehiculo' => $placaFinal,
                    'id_proveedor' => $idProveedor,
                    'id_marca' => $marca->id_marca,
                    'marca_nombre' => $marca->nombre,
                    'id_clase' => $idClase,
                    'id_pais' => $idPais,
                    'id_color' => $color->id_color,
                    'color_nombre' => $color->nombre,
                    'id_tipo_combustible' => $idCombustible,
                    'id_transmision' => $idTransmision,
                    'id_tipo_vehiculo' => $idTipoVehiculo,
                    'tipo_vehiculo' => $tipoVehiculo,
                    'id_servicio' => $idServicio,
                    'servicio' => $servicio,
                    'modelo' => $modeloNormalizado,
                    'anio' => (int) $validated['anio'],
                    'motor' => $motor,
                    'chasis' => $chasis,
                    'cilindraje' => $cilindraje,
                    'kilometraje' => 0,
                    'costo_adquisicion' => 0,
                    'fecha_caducidad_revision' => $validated['fecha_caducidad_revision'] ?? null,
                    'lugar_retiro' => $lugarRetiro,
                    'usuario_conductor_id' => $usuarioConductorId,
                    'imagenes' => $imagePaths,
                ];

                // Enviar expediente de categoría Nuevos a Validación Documental y crear registro informativo en Alistamiento
                $validacionNueva = ValidacionDocumento::create([
                    'placa' => $placaFinal,
                    'categoria_ingreso' => 'nuevos',
                    'id_tipo_contrato' => $tipoContratoPropietario->id_tipo_contrato,
                    'lugar_retiro' => $lugarRetiro,
                    'datos_documento' => [
                        'placa' => $placaFinal,
                        'marca' => $marca->nombre,
                        'modelo' => $modeloNormalizado,
                    ],
                    'datos_oficiales' => [],
                    'comparacion' => [[
                        'campo' => 'Ingreso categoría Nuevos',
                        'clave' => 'nuevos',
                        'documento' => 'Vehículo nuevo registrado',
                        'sistema_web' => 'Pendiente de revisión administrativa',
                        'coincide' => false,
                        'estado' => 'informativo',
                        'nota' => 'Vehículo ingresado bajo categoría Nuevos. Administración puede marcarlo como "Listo para retirar" para enviarlo a Alistamiento.',
                        'critico' => false,
                    ]],
                    'alertas_criticas' => 0,
                    'estado_revision' => 'pendiente',
                    'subido_por' => $request->user()->id,
                    'datos_ingreso' => $datosIngreso,
                ]);

                AlistamientoVehiculo::create([
                    'validacion_documento_id' => $validacionNueva->id,
                    'id_vehiculo' => null,
                    'placa_referencia' => $placaFinal,
                    'conductor_user_id' => null,
                    'user_id' => null,
                    'lugar_retiro' => $lugarRetiro,
                    'estado' => 'pendiente_validacion_documental',
                    'fecha_inicio' => now(),
                ]);

                if (! empty($datosIngreso['id_proveedor'])) {
                    LoteProveedor::registrarVehiculoEnLote(
                        (int) $datosIngreso['id_proveedor'],
                        $validacionNueva->created_at ?? now(),
                        null,
                        $validacionNueva,
                        $request->user(),
                    );
                }

                return $placaFinal;
            });
        } catch (Throwable $exception) {
            if ($imagePaths !== []) {
                Storage::disk(config('filesystems.default', 'r2'))->delete($imagePaths);
            }

            throw $exception;
        }

        return to_route('vehiculos.create')
            ->with('success', "Vehículo nuevo ({$placaFinal}) enviado a Validación de Documentos.");
    }

    private function normalizarPlacaOpcional(mixed $placa): ?string
    {
        if (! is_string($placa)) {
            return null;
        }

        $limpia = strtoupper(preg_replace('/[^A-Z0-9]/', '', trim($placa)) ?? '');
        if ($limpia === '') {
            return null;
        }

        if (preg_match('/^([A-Z]{3})(\d{3})$/', $limpia, $matches) === 1) {
            return $matches[1].'0'.$matches[2];
        }

        return $limpia;
    }

    private function generarPlacaTemporalUnica(): string
    {
        for ($intento = 0; $intento < 50; $intento++) {
            $candidata = 'NVO'.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            if (
                ! Vehiculo::query()->where('id_vehiculo', $candidata)->exists()
                && ! ValidacionDocumento::query()->where('placa', $candidata)->exists()
            ) {
                return $candidata;
            }
        }

        do {
            $candidata = 'NVO'.strtoupper(bin2hex(random_bytes(2)));
        } while (
            Vehiculo::query()->where('id_vehiculo', $candidata)->exists()
            || ValidacionDocumento::query()->where('placa', $candidata)->exists()
        );

        return $candidata;
    }

    private function resolverMarcaPorNombre(string $nombre): Marca_vehiculo
    {
        $normalizado = mb_strtoupper(trim($nombre), 'UTF-8');

        $existente = Marca_vehiculo::query()
            ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($normalizado, 'UTF-8')])
            ->first();

        return $existente ?? Marca_vehiculo::firstOrCreate(['nombre' => $normalizado]);
    }

    private function resolverColorPorNombre(string $nombre): Color_vehiculo
    {
        $normalizado = mb_strtoupper(trim($nombre), 'UTF-8');

        $existente = Color_vehiculo::query()
            ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($normalizado, 'UTF-8')])
            ->first();

        return $existente ?? Color_vehiculo::firstOrCreate(['nombre' => $normalizado]);
    }

    private function resolverCatalogosRapidosDesdeTexto(Request $request): void
    {
        $config = [
            ['id' => 'id_marca', 'texto' => 'nombre_marca_nuevo', 'modelo' => Marca_vehiculo::class],
            ['id' => 'id_clase', 'texto' => 'nombre_clase_nuevo', 'modelo' => Clase_Vehiculo::class],
            ['id' => 'id_color', 'texto' => 'nombre_color_nuevo', 'modelo' => Color_vehiculo::class],
            ['id' => 'id_pais', 'texto' => 'nombre_pais_nuevo', 'modelo' => Pais::class],
        ];

        foreach ($config as $cfg) {
            $idActual = $request->input($cfg['id']);
            $textoNuevo = $request->input($cfg['texto']);

            if (($idActual === null || $idActual === '') && is_string($textoNuevo)) {
                $limpio = preg_replace('/\s+/', ' ', trim($textoNuevo)) ?? trim($textoNuevo);
                if (mb_strlen($limpio, 'UTF-8') < 2) {
                    continue;
                }

                $normalizado = mb_convert_case(mb_strtolower($limpio, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');

                /** @var class-string<Clase_Vehiculo|Color_vehiculo|Pais> $modelo */
                $modelo = $cfg['modelo'];
                $existente = $modelo::query()
                    ->whereRaw('LOWER(nombre) = ?', [mb_strtolower($limpio, 'UTF-8')])
                    ->first();

                $registro = $existente ?? $modelo::firstOrCreate(['nombre' => $normalizado]);
                $request->merge([$cfg['id'] => $registro->getKey()]);
            }
        }
    }
}

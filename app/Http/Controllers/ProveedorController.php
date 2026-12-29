<?php

namespace App\Http\Controllers;

use App\Models\ConfiguracionRetencion;
use App\Models\Notaria;
use App\Models\Proveedor;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ProveedorController extends Controller
{
    private const ROLES_AUTORIZADOS = ['Administrador', 'Administracion', 'Administración', 'Administrativo'];

    private const MAPA_DOCUMENTOS = [
        'cedula_ruc' => [
            'input' => 'documento_cedula_ruc',
            'columna' => 'ruta_cedula_ruc',
            'etiqueta' => 'Cédula / RUC',
        ],
        'nombramiento_contrato' => [
            'input' => 'documento_nombramiento_contrato',
            'columna' => 'ruta_nombramiento_contrato',
            'etiqueta' => 'Nombramiento / Contrato',
        ],
        'certificado_bancario' => [
            'input' => 'documento_certificado_bancario',
            'columna' => 'ruta_certificado_bancario',
            'etiqueta' => 'Certificado Bancario',
        ],
    ];

    public function index(Request $request): Response
    {
        $this->asegurarAcceso($request->user());

        $proveedores = Proveedor::query()
            ->with([
                'notaria:id,nombre,numero_notaria,ciudad',
                'retencionIr:id,codigo_sri,nombre,porcentaje',
                'retencionIva:id,codigo_sri,nombre,porcentaje',
            ])
            ->withCount('vehiculos')
            ->orderBy('nombre')
            ->get()
            ->map(fn (Proveedor $proveedor): array => $this->formatearProveedor($proveedor))
            ->values();

        $notarias = Notaria::query()
            ->where('activo', true)
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'numero_notaria', 'ciudad']);

        $retencionesIr = ConfiguracionRetencion::query()
            ->where('tipo', ConfiguracionRetencion::TIPO_IR)
            ->where('activo', true)
            ->orderBy('porcentaje')
            ->get(['id', 'codigo_sri', 'nombre', 'porcentaje']);

        $retencionesIva = ConfiguracionRetencion::query()
            ->where('tipo', ConfiguracionRetencion::TIPO_IVA)
            ->where('activo', true)
            ->orderBy('porcentaje')
            ->get(['id', 'codigo_sri', 'nombre', 'porcentaje']);

        return Inertia::render('Proveedores/Index', [
            'proveedores' => $proveedores,
            'tipos' => Proveedor::TIPOS,
            'notarias' => $notarias,
            'retencionesIr' => $retencionesIr,
            'retencionesIva' => $retencionesIva,
            'success' => session('success'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->asegurarAcceso($request->user());

        $validated = $this->validarDatos($request);
        $rutasNuevas = [];

        try {
            $carpeta = $this->carpetaProveedor($validated['ruc_cedula']);
            $atributos = $this->construirAtributosBase($validated, $request->boolean('es_tipo_banco'));

            foreach (self::MAPA_DOCUMENTOS as $clave => $config) {
                $archivo = $request->file($config['input']);
                if ($archivo !== null) {
                    $ruta = $archivo->store("proveedores/{$carpeta}/{$clave}", config('filesystems.default', 'r2'));
                    if (! is_string($ruta)) {
                        throw new RuntimeException("No se pudo guardar el documento {$config['etiqueta']} en almacenamiento privado.");
                    }
                    $atributos[$config['columna']] = $ruta;
                    $rutasNuevas[] = $ruta;
                }
            }

            if (isset($atributos['ruta_cedula_ruc'])) {
                $atributos['ruta_cedula'] = $atributos['ruta_cedula_ruc'];
            }

            DB::transaction(static function () use ($atributos): void {
                Proveedor::create($atributos);
            });
        } catch (Throwable $exception) {
            if ($rutasNuevas !== []) {
                Storage::disk(config('filesystems.default', 'r2'))->delete($rutasNuevas);
            }
            throw $exception;
        }

        return back()->with('success', 'Proveedor registrado correctamente.');
    }

    public function update(Request $request, Proveedor $proveedor): RedirectResponse
    {
        $this->asegurarAcceso($request->user());

        $validated = $this->validarDatos($request, $proveedor);
        $rutasNuevas = [];
        $rutasAnteriores = [];

        try {
            $carpeta = $this->carpetaProveedor($validated['ruc_cedula']);
            $atributos = $this->construirAtributosBase($validated, $request->boolean('es_tipo_banco'));

            foreach (self::MAPA_DOCUMENTOS as $clave => $config) {
                $archivo = $request->file($config['input']);
                if ($archivo !== null) {
                    $ruta = $archivo->store("proveedores/{$carpeta}/{$clave}", config('filesystems.default', 'r2'));
                    if (! is_string($ruta)) {
                        throw new RuntimeException("No se pudo actualizar el documento {$config['etiqueta']} en almacenamiento privado.");
                    }
                    $columna = $config['columna'];
                    if (is_string($proveedor->{$columna}) && $proveedor->{$columna} !== '' && $proveedor->{$columna} !== $ruta) {
                        $rutasAnteriores[] = $proveedor->{$columna};
                    }
                    $atributos[$columna] = $ruta;
                    $rutasNuevas[] = $ruta;
                }
            }

            if (isset($atributos['ruta_cedula_ruc'])) {
                $atributos['ruta_cedula'] = $atributos['ruta_cedula_ruc'];
            }

            DB::transaction(static function () use ($proveedor, $atributos): void {
                $bloqueado = Proveedor::query()
                    ->whereKey($proveedor->id_proveedor)
                    ->lockForUpdate()
                    ->firstOrFail();

                $bloqueado->update($atributos);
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

        return back()->with('success', 'Proveedor actualizado correctamente.');
    }

    public function destroy(Request $request, Proveedor $proveedor): RedirectResponse
    {
        $this->asegurarAcceso($request->user());

        if ($proveedor->vehiculos()->exists()) {
            throw ValidationException::withMessages([
                'proveedor' => 'No se puede eliminar este proveedor porque tiene vehículos asociados en el sistema.',
            ]);
        }

        if ($proveedor->ordenesPago()->exists()) {
            throw ValidationException::withMessages([
                'proveedor' => 'No se puede eliminar este proveedor porque tiene órdenes de pago registradas.',
            ]);
        }

        $rutasEliminar = array_values(array_filter([
            $proveedor->ruta_cedula_ruc,
            $proveedor->ruta_nombramiento_contrato,
            $proveedor->ruta_certificado_bancario,
            $proveedor->ruta_cedula,
        ], static fn (mixed $r): bool => is_string($r) && trim($r) !== ''));

        DB::transaction(static function () use ($proveedor): void {
            $bloqueado = Proveedor::query()
                ->whereKey($proveedor->id_proveedor)
                ->lockForUpdate()
                ->firstOrFail();

            $bloqueado->delete();
        });

        foreach (array_unique($rutasEliminar) as $ruta) {
            if (Storage::disk(config('filesystems.default', 'r2'))->exists($ruta)) {
                Storage::disk(config('filesystems.default', 'r2'))->delete($ruta);
            }
        }

        return back()->with('success', 'Proveedor eliminado correctamente.');
    }

    public function descargarDocumento(Request $request, Proveedor $proveedor, string $tipo): StreamedResponse
    {
        $this->asegurarAcceso($request->user());

        abort_unless(isset(self::MAPA_DOCUMENTOS[$tipo]), 404);

        $columna = self::MAPA_DOCUMENTOS[$tipo]['columna'];
        $ruta = $proveedor->{$columna};

        if ($tipo === 'cedula_ruc' && (! is_string($ruta) || trim($ruta) === '')) {
            $ruta = $proveedor->ruta_cedula;
        }

        abort_unless(
            is_string($ruta)
                && trim($ruta) !== ''
                && Storage::disk(config('filesystems.default', 'r2'))->exists($ruta),
            404,
        );

        if ($request->boolean('inline')) {
            return Storage::disk(config('filesystems.default', 'r2'))->response($ruta, null, [
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $extension = pathinfo($ruta, PATHINFO_EXTENSION);
        $identificador = $this->carpetaProveedor($proveedor->ruc_cedula ?? $proveedor->cedula ?? (string) $proveedor->id_proveedor);
        $nombreDescarga = $extension !== ''
            ? "proveedor-{$identificador}-{$tipo}.{$extension}"
            : "proveedor-{$identificador}-{$tipo}";

        return Storage::disk(config('filesystems.default', 'r2'))->download(
            $ruta,
            $nombreDescarga,
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }

    private function asegurarAcceso(?User $user): void
    {
        abort_unless(
            $user !== null && $user->hasAnyRole(self::ROLES_AUTORIZADOS),
            403,
            'No tienes permiso para gestionar proveedores.',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validarDatos(Request $request, ?Proveedor $proveedor = null): array
    {
        $rucCedulaLimpio = preg_replace('/[^0-9A-Za-z]/', '', (string) $request->input('ruc_cedula', '')) ?? '';
        $request->merge([
            'ruc_cedula' => strtoupper($rucCedulaLimpio),
            'nombre' => trim((string) $request->input('nombre', '')),
            'representante_legal' => trim((string) $request->input('representante_legal', '')) ?: null,
            'telefono' => trim((string) $request->input('telefono', '')) ?: null,
            'email' => trim((string) $request->input('email', '')) ?: null,
            'direccion' => trim((string) $request->input('direccion', '')),
            'ciudad' => trim((string) $request->input('ciudad', '')) ?: null,
        ]);

        $reglaUnicoRuc = Rule::unique('proveedores', 'ruc_cedula');
        if ($proveedor !== null) {
            $reglaUnicoRuc->ignore($proveedor->id_proveedor, 'id_proveedor');
        }

        $reglasNotaria = ['nullable', 'integer', 'exists:notarias,id'];

        return $request->validate([
            'tipo' => ['required', 'string', Rule::in(array_keys(Proveedor::TIPOS))],
            'es_tipo_banco' => ['nullable', 'boolean'],
            'notaria_id' => $reglasNotaria,
            'retencion_ir_id' => ['nullable', 'integer', 'exists:configuracion_retenciones,id'],
            'retencion_iva_id' => ['nullable', 'integer', 'exists:configuracion_retenciones,id'],
            'ruc_cedula' => ['required', 'string', 'min:6', 'max:20', $reglaUnicoRuc],
            'nombre' => ['required', 'string', 'max:150'],
            'representante_legal' => ['nullable', 'string', 'max:150'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:120'],
            'direccion' => ['required', 'string', 'max:255'],
            'ciudad' => ['nullable', 'string', 'max:100'],
            'lugares_retiro' => ['nullable', 'array', 'max:50'],
            'lugares_retiro.*' => ['nullable', 'string', 'max:255'],
            'documento_cedula_ruc' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'documento_nombramiento_contrato' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'documento_certificado_bancario' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function construirAtributosBase(array $validated, bool $esTipoBanco = false): array
    {
        $notariaId = isset($validated['notaria_id']) && $validated['notaria_id'] !== ''
            ? (int) $validated['notaria_id']
            : null;
        if ($validated['tipo'] === 'Notaria') {
            $notariaId = null;
        }

        $retencionIrId = isset($validated['retencion_ir_id']) && $validated['retencion_ir_id'] !== ''
            ? (int) $validated['retencion_ir_id']
            : null;
        $retencionIvaId = isset($validated['retencion_iva_id']) && $validated['retencion_iva_id'] !== ''
            ? (int) $validated['retencion_iva_id']
            : null;

        $lugaresRetiro = [];
        foreach ((array) ($validated['lugares_retiro'] ?? []) as $lugarRaw) {
            if (! is_scalar($lugarRaw)) {
                continue;
            }
            $lugarLimpio = trim((string) $lugarRaw);
            if ($lugarLimpio !== '' && ! in_array($lugarLimpio, $lugaresRetiro, true)) {
                $lugaresRetiro[] = $lugarLimpio;
            }
        }

        return [
            'tipo' => $validated['tipo'],
            'es_tipo_banco' => $esTipoBanco,
            'notaria_id' => $notariaId,
            'retencion_ir_id' => $retencionIrId,
            'retencion_iva_id' => $retencionIvaId,
            'ruc_cedula' => $validated['ruc_cedula'],
            'nombre' => $validated['nombre'],
            'representante_legal' => $validated['representante_legal'] ?? null,
            'telefono' => $validated['telefono'] ?? null,
            'email' => $validated['email'] ?? null,
            'direccion' => $validated['direccion'],
            'ciudad' => $validated['ciudad'] ?? null,
            'lugares_retiro' => $lugaresRetiro,
            // Compatibilidad con columnas previas
            'cedula' => $validated['ruc_cedula'],
            'correo' => $validated['email'] ?? null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $tarifas
     */
    private function sincronizarTarifas(Proveedor $proveedor, array $tarifas): void
    {
        $conceptosVigentes = [];

        foreach ($tarifas as $fila) {
            $concepto = trim((string) ($fila['concepto'] ?? ''));
            if ($concepto === '') {
                continue;
            }
            $clave = mb_strtolower($concepto, 'UTF-8');
            $conceptosVigentes[$clave] = [
                'concepto' => $concepto,
                'monto' => round((float) ($fila['monto'] ?? 0), 2),
                'activo' => array_key_exists('activo', $fila) ? (bool) $fila['activo'] : true,
            ];
        }

        $existentes = $proveedor->tarifas()->get()->keyBy(
            static fn (ProveedorTarifa $t): string => mb_strtolower(trim($t->concepto), 'UTF-8'),
        );

        $idsConservar = [];
        foreach ($conceptosVigentes as $clave => $datos) {
            $actual = $existentes->get($clave);
            if ($actual !== null) {
                $actual->update($datos);
                $idsConservar[] = $actual->id;
            } else {
                $nueva = $proveedor->tarifas()->create($datos);
                $idsConservar[] = $nueva->id;
            }
        }

        $proveedor->tarifas()
            ->when($idsConservar !== [], static fn ($q) => $q->whereNotIn('id', $idsConservar))
            ->delete();
    }

    private function carpetaProveedor(string $rucCedula): string
    {
        $limpio = preg_replace('/[^0-9A-Za-z_-]/', '', $rucCedula) ?? '';

        return $limpio !== '' ? $limpio : 'sin-id';
    }

    /**
     * @return array<string, mixed>
     */
    private function formatearProveedor(Proveedor $proveedor): array
    {
        $documentos = [];

        foreach (self::MAPA_DOCUMENTOS as $clave => $config) {
            $ruta = $proveedor->{$config['columna']};
            if ($clave === 'cedula_ruc' && (! is_string($ruta) || trim($ruta) === '')) {
                $ruta = $proveedor->ruta_cedula;
            }

            $disponible = is_string($ruta)
                && trim($ruta) !== ''
                && Storage::disk(config('filesystems.default', 'r2'))->exists($ruta);

            $documentos[$clave] = [
                'clave' => $clave,
                'etiqueta' => $config['etiqueta'],
                'disponible' => $disponible,
                'ver_url' => $disponible
                    ? route('proveedores.documentos.descargar', [$proveedor->id_proveedor, $clave, 'inline' => 1])
                    : null,
                'descargar_url' => $disponible
                    ? route('proveedores.documentos.descargar', [$proveedor->id_proveedor, $clave])
                    : null,
            ];
        }

        return [
            'id_proveedor' => $proveedor->id_proveedor,
            'tipo' => $proveedor->tipo ?? 'Vehiculo',
            'es_tipo_banco' => (bool) ($proveedor->es_tipo_banco ?? false),
            'tipo_etiqueta' => Proveedor::TIPOS[$proveedor->tipo ?? 'Vehiculo'] ?? ($proveedor->tipo ?? 'Vehículo'),
            'notaria_id' => $proveedor->notaria_id !== null ? (int) $proveedor->notaria_id : null,
            'notaria_nombre' => $proveedor->notaria?->nombre,
            'retencion_ir_id' => $proveedor->retencion_ir_id !== null ? (int) $proveedor->retencion_ir_id : null,
            'retencion_ir_etiqueta' => $proveedor->retencionIr
                ? "{$proveedor->retencionIr->porcentaje}% ({$proveedor->retencionIr->codigo_sri})"
                : null,
            'retencion_iva_id' => $proveedor->retencion_iva_id !== null ? (int) $proveedor->retencion_iva_id : null,
            'retencion_iva_etiqueta' => $proveedor->retencionIva
                ? "{$proveedor->retencionIva->porcentaje}% ({$proveedor->retencionIva->codigo_sri})"
                : null,
            'ruc_cedula' => $proveedor->ruc_cedula ?? $proveedor->cedula ?? '',
            'nombre' => $proveedor->nombre,
            'representante_legal' => $proveedor->representante_legal ?? '',
            'telefono' => $proveedor->telefono ?? '',
            'email' => $proveedor->email ?? $proveedor->correo ?? '',
            'direccion' => $proveedor->direccion ?? '',
            'ciudad' => $proveedor->ciudad ?? '',
            'lugares_retiro' => is_array($proveedor->lugares_retiro)
                ? array_values(array_filter(
                    array_map(static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '', $proveedor->lugares_retiro),
                    static fn (string $v): bool => $v !== '',
                ))
                : [],
            'vehiculos_count' => (int) ($proveedor->vehiculos_count ?? 0),
            'documentos' => $documentos,
            'created_at' => $proveedor->created_at?->toIso8601String(),
        ];
    }
}

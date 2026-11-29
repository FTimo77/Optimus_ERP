<?php

namespace App\Http\Controllers;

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
    private const ROLES_AUTORIZADOS = ['Administrador', 'Compras', 'Administracion'];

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
            ->withCount('vehiculos')
            ->orderBy('nombre')
            ->get()
            ->map(fn (Proveedor $proveedor): array => $this->formatearProveedor($proveedor))
            ->values();

        return Inertia::render('Proveedores/Index', [
            'proveedores' => $proveedores,
            'tipos' => Proveedor::TIPOS,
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
            $atributos = $this->construirAtributosBase($validated);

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
            $atributos = $this->construirAtributosBase($validated);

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
            'telefono' => trim((string) $request->input('telefono', '')),
            'email' => trim((string) $request->input('email', '')) ?: null,
            'direccion' => trim((string) $request->input('direccion', '')),
            'ciudad' => trim((string) $request->input('ciudad', '')) ?: null,
        ]);

        $reglaUnicoRuc = Rule::unique('proveedores', 'ruc_cedula');
        if ($proveedor !== null) {
            $reglaUnicoRuc->ignore($proveedor->id_proveedor, 'id_proveedor');
        }

        return $request->validate([
            'tipo' => ['required', 'string', Rule::in(array_keys(Proveedor::TIPOS))],
            'ruc_cedula' => ['required', 'string', 'min:6', 'max:20', $reglaUnicoRuc],
            'nombre' => ['required', 'string', 'max:150'],
            'representante_legal' => ['nullable', 'string', 'max:150'],
            'telefono' => ['required', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:120'],
            'direccion' => ['required', 'string', 'max:255'],
            'ciudad' => ['nullable', 'string', 'max:100'],
            'documento_cedula_ruc' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'documento_nombramiento_contrato' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'documento_certificado_bancario' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function construirAtributosBase(array $validated): array
    {
        return [
            'tipo' => $validated['tipo'],
            'ruc_cedula' => $validated['ruc_cedula'],
            'nombre' => $validated['nombre'],
            'representante_legal' => $validated['representante_legal'] ?? null,
            'telefono' => $validated['telefono'],
            'email' => $validated['email'] ?? null,
            'direccion' => $validated['direccion'],
            'ciudad' => $validated['ciudad'] ?? null,
            // Compatibilidad con columnas previas
            'cedula' => $validated['ruc_cedula'],
            'correo' => $validated['email'] ?? null,
        ];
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
            'tipo_etiqueta' => Proveedor::TIPOS[$proveedor->tipo ?? 'Vehiculo'] ?? ($proveedor->tipo ?? 'Vehículo'),
            'ruc_cedula' => $proveedor->ruc_cedula ?? $proveedor->cedula ?? '',
            'nombre' => $proveedor->nombre,
            'representante_legal' => $proveedor->representante_legal ?? '',
            'telefono' => $proveedor->telefono ?? '',
            'email' => $proveedor->email ?? $proveedor->correo ?? '',
            'direccion' => $proveedor->direccion ?? '',
            'ciudad' => $proveedor->ciudad ?? '',
            'vehiculos_count' => (int) ($proveedor->vehiculos_count ?? 0),
            'documentos' => $documentos,
            'created_at' => $proveedor->created_at?->toIso8601String(),
        ];
    }
}

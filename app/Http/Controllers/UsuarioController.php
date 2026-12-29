<?php

namespace App\Http\Controllers;

use App\Models\Patio;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

class UsuarioController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless(
            $request->user()?->hasRole('Administrador'),
            403,
            'Solo el Administrador puede acceder a la gestión de usuarios y roles.',
        );

        $relaciones = ['roles:id,name', 'patio:id_patio,nombre'];
        if (Schema::hasTable('user_patios')) {
            $relaciones[] = 'patiosACargo:id_patio,nombre,tipo';
        }

        $usuarios = User::query()
            ->with($relaciones)
            ->orderBy('name')
            ->get()
            ->map(static fn (User $usuario): array => [
                'id' => $usuario->id,
                'name' => $usuario->name,
                'email' => $usuario->email,
                'patio_nombre' => $usuario->patio?->nombre,
                'rol_actual' => $usuario->roles->first()?->name ?? '',
                'roles' => $usuario->roles->pluck('name')->values()->all(),
                'es_jefe_patio' => (bool) ($usuario->es_jefe_patio ?? false),
                'patios_a_cargo_ids' => $usuario->relationLoaded('patiosACargo')
                    ? $usuario->patiosACargo->pluck('id_patio')->map(static fn ($id): int => (int) $id)->values()->all()
                    : [],
                'patios_a_cargo_nombres' => $usuario->relationLoaded('patiosACargo')
                    ? $usuario->patiosACargo->pluck('nombre')->values()->all()
                    : [],
                'created_at' => $usuario->created_at?->toIso8601String(),
            ])
            ->values();

        $rolesDisponibles = Role::query()
            ->orderBy('name')
            ->pluck('name')
            ->values()
            ->all();

        $patiosDisponibles = Schema::hasTable('patios')
            ? Patio::query()
                ->when(Schema::hasColumn('patios', 'activo'), static fn ($q) => $q->where('activo', true))
                ->orderBy('nombre')
                ->get(['id_patio', 'nombre', ...(Schema::hasColumn('patios', 'tipo') ? ['tipo'] : [])])
                ->map(static fn (Patio $p): array => [
                    'id_patio' => (int) $p->id_patio,
                    'nombre' => $p->nombre,
                    'tipo' => $p->tipo ?? Patio::TIPO_PATIO,
                ])
                ->values()
                ->all()
            : [];

        return Inertia::render('Usuarios/Index', [
            'usuarios' => $usuarios,
            'rolesDisponibles' => $rolesDisponibles,
            'patiosDisponibles' => $patiosDisponibles,
            'success' => session('success'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(
            $request->user()?->hasRole('Administrador'),
            403,
            'Solo el Administrador puede crear usuarios.',
        );

        $request->merge([
            'name' => trim((string) $request->input('name', '')),
            'email' => mb_strtolower(trim((string) $request->input('email', '')), 'UTF-8'),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed', 'min:8'],
            'role' => ['required', 'string', 'exists:roles,name'],
            'es_jefe_patio' => ['nullable', 'boolean'],
            'patio_ids' => ['nullable', 'array'],
            'patio_ids.*' => ['integer', 'exists:patios,id_patio'],
        ], [
            'name.required' => 'El nombre del usuario es obligatorio.',
            'email.required' => 'El correo electrónico es obligatorio.',
            'email.email' => 'Ingresa un correo electrónico válido.',
            'email.unique' => 'Ya existe un usuario registrado con este correo electrónico.',
            'password.required' => 'La contraseña es obligatoria.',
            'password.confirmed' => 'La confirmación de contraseña no coincide.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
            'role.required' => 'Debes seleccionar un rol para el usuario.',
            'role.exists' => 'El rol seleccionado no es válido.',
        ]);

        $esJefePatio = $validated['role'] === 'Vendedor' && $request->boolean('es_jefe_patio');
        $patioIds = array_values(array_unique(array_map('intval', $validated['patio_ids'] ?? [])));

        if ($esJefePatio && $patioIds === []) {
            throw ValidationException::withMessages([
                'patio_ids' => 'Debes asignar al menos un patio a cargo cuando activas el flag de Jefe de Patio para un Vendedor.',
            ]);
        }

        DB::transaction(function () use ($validated, $esJefePatio, $patioIds): void {
            $rolModelo = Role::query()->where('name', $validated['role'])->firstOrFail();

            $datosUsuario = [
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'role_id' => $rolModelo->id,
            ];

            if (Schema::hasColumn('users', 'es_jefe_patio')) {
                $datosUsuario['es_jefe_patio'] = $esJefePatio;
            }

            if ($esJefePatio && $patioIds !== []) {
                $datosUsuario['id_patio'] = $patioIds[0];
            }

            $user = User::create($datosUsuario);
            $user->syncRoles([$rolModelo->name]);

            if ($esJefePatio && Schema::hasTable('user_patios')) {
                $user->patiosACargo()->sync($patioIds);
            }
        });

        return back()->with('success', 'Usuario creado correctamente.');
    }

    public function actualizarRol(Request $request, User $user): RedirectResponse
    {
        abort_unless(
            $request->user()?->hasRole('Administrador'),
            403,
            'Solo el Administrador puede asignar o modificar roles de usuarios.',
        );

        $validated = $request->validate([
            'role' => ['nullable', 'string', 'exists:roles,name'],
            'es_jefe_patio' => ['nullable', 'boolean'],
            'patios_ids' => ['nullable', 'array'],
            'patios_ids.*' => ['integer', 'exists:patios,id_patio'],
        ]);

        $nuevoRol = isset($validated['role']) && trim($validated['role']) !== ''
            ? trim($validated['role'])
            : null;

        if ($user->id === $request->user()->id && $nuevoRol !== 'Administrador') {
            throw ValidationException::withMessages([
                'role' => 'No puedes quitarte a ti mismo el rol de Administrador.',
            ]);
        }

        $esJefePatioSolicitado = $nuevoRol === 'Vendedor' && $request->boolean('es_jefe_patio');
        $patiosIds = array_values(array_unique(array_map('intval', $validated['patios_ids'] ?? [])));

        if ($esJefePatioSolicitado && $patiosIds === []) {
            throw ValidationException::withMessages([
                'patios_ids' => 'Debes asignar al menos un patio a cargo cuando activas el flag de Jefe de Patio para un Vendedor.',
            ]);
        }

        DB::transaction(function () use ($user, $nuevoRol, $esJefePatioSolicitado, $patiosIds): void {
            $datosUser = [];

            if ($nuevoRol === null) {
                $user->syncRoles([]);
                $datosUser['role_id'] = null;
            } else {
                $rolModelo = Role::query()->where('name', $nuevoRol)->firstOrFail();
                $user->syncRoles([$rolModelo->name]);
                $datosUser['role_id'] = $rolModelo->id;
            }

            if (Schema::hasColumn('users', 'es_jefe_patio')) {
                $datosUser['es_jefe_patio'] = $esJefePatioSolicitado;
            }

            if ($esJefePatioSolicitado && $patiosIds !== [] && $user->id_patio === null) {
                $datosUser['id_patio'] = $patiosIds[0];
            }

            $user->update($datosUser);

            if (Schema::hasTable('user_patios')) {
                $user->patiosACargo()->sync($esJefePatioSolicitado ? $patiosIds : []);
            }
        });

        $mensaje = $nuevoRol === null
            ? "Se removió el rol asignado a {$user->name}."
            : ($esJefePatioSolicitado
                ? "Rol «{$nuevoRol}» con privilegios de Jefe de Patio actualizado correctamente para {$user->name}."
                : "Rol «{$nuevoRol}» asignado correctamente a {$user->name}.");

        return to_route('usuarios.index')->with('success', $mensaje);
    }
}

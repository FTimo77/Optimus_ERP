<?php

namespace App\Http\Controllers;

use App\Models\Patio;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

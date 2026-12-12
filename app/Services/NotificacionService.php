<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\ErpAlertaNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Throwable;

class NotificacionService
{
    /**
     * Envía una notificación a un usuario específico.
     *
     * @param  array<string, mixed>  $datos
     */
    public static function enviarAUsuario(User|int $usuario, array $datos): void
    {
        $destinatario = $usuario instanceof User
            ? $usuario
            : User::query()->find($usuario);

        if ($destinatario === null) {
            return;
        }

        self::despachar(collect([$destinatario]), $datos);
    }

    /**
     * Envía una notificación a todos los usuarios que posean alguno de los roles indicados.
     *
     * @param  string|list<string>  $roles
     * @param  array<string, mixed>  $datos
     */
    public static function enviarARol(string|array $roles, array $datos, ?int $excluirUserId = null): void
    {
        $destinatarios = self::resolverUsuariosPorRoles($roles, $excluirUserId);

        if ($destinatarios->isEmpty()) {
            return;
        }

        self::despachar($destinatarios, $datos);
    }

    /**
     * Envía una notificación a un usuario específico y a los usuarios de uno o más roles,
     * garantizando deduplicación por ID de usuario.
     *
     * @param  string|list<string>  $roles
     * @param  array<string, mixed>  $datos
     */
    public static function enviarAUsuarioYRol(
        User|int|null $usuario,
        string|array $roles,
        array $datos,
        ?int $excluirUserId = null,
    ): void {
        $destinatarios = self::resolverUsuariosPorRoles($roles, $excluirUserId);

        if ($usuario !== null) {
            $userObj = $usuario instanceof User ? $usuario : User::query()->find($usuario);
            if ($userObj !== null && ($excluirUserId === null || (int) $userObj->id !== $excluirUserId)) {
                $destinatarios->push($userObj);
            }
        }

        $unicos = $destinatarios->unique('id')->values();
        if ($unicos->isEmpty()) {
            return;
        }

        self::despachar($unicos, $datos);
    }

    /**
     * @param  string|list<string>  $roles
     * @return Collection<int, User>
     */
    private static function resolverUsuariosPorRoles(string|array $roles, ?int $excluirUserId = null): Collection
    {
        $nombres = is_array($roles) ? $roles : [$roles];
        $nombresLimpios = array_values(array_unique(array_filter(array_map('trim', $nombres))));

        if ($nombresLimpios === []) {
            return collect();
        }

        // Filtrar solo roles que realmente existen en Spatie para evitar RoleDoesNotExist
        $rolesExistentes = Role::query()
            ->whereIn('name', $nombresLimpios)
            ->pluck('name')
            ->all();

        if ($rolesExistentes === []) {
            return collect();
        }

        return User::query()
            ->whereHas('roles', static fn ($q) => $q->whereIn('name', $rolesExistentes))
            ->when($excluirUserId !== null, static fn ($q) => $q->where('id', '!=', $excluirUserId))
            ->get()
            ->unique('id')
            ->values();
    }

    /**
     * @param  Collection<int, User>  $destinatarios
     * @param  array<string, mixed>  $datos
     */
    private static function despachar(Collection $destinatarios, array $datos): void
    {
        try {
            if (! Schema::hasTable('notifications')) {
                return;
            }

            Notification::send($destinatarios, new ErpAlertaNotification($datos));
        } catch (Throwable $exception) {
            Log::warning('No se pudo despachar notificación ERP.', [
                'titulo' => $datos['titulo'] ?? null,
                'categoria' => $datos['categoria'] ?? null,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}

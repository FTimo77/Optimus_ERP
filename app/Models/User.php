<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password', 'id_patio', 'role_id', 'es_jefe_patio', 'recibir_notificaciones_correo'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'es_jefe_patio' => 'boolean',
            'recibir_notificaciones_correo' => 'boolean',
        ];
    }

    public function patio(): BelongsTo
    {
        return $this->belongsTo(Patio::class, 'id_patio', 'id_patio');
    }

    public function patiosACargo(): BelongsToMany
    {
        return $this->belongsToMany(Patio::class, 'user_patios', 'user_id', 'patio_id', 'id', 'id_patio')
            ->withTimestamps();
    }

    public function esJefeDePatio(?int $patioId = null): bool
    {
        if (! $this->es_jefe_patio) {
            return false;
        }

        if ($patioId === null) {
            return true;
        }

        if ($this->relationLoaded('patiosACargo')) {
            return $this->patiosACargo->contains('id_patio', $patioId);
        }

        return $this->patiosACargo()->where('patios.id_patio', $patioId)->exists();
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }
}

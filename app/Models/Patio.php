<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Patio extends Model
{
    public const TIPO_PATIO = 'patio';

    public const TIPO_BODEGA = 'bodega';

    public const TIPO_ALISTAMIENTO = 'alistamiento';

    public const TIPOS = [
        self::TIPO_PATIO,
        self::TIPO_BODEGA,
        self::TIPO_ALISTAMIENTO,
    ];

    protected $primaryKey = 'id_patio';

    protected $fillable = [
        'nombre',
        'tipo',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
        ];
    }

    public function jefesPatio(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_patios', 'patio_id', 'user_id', 'id_patio', 'id')
            ->withTimestamps();
    }
}

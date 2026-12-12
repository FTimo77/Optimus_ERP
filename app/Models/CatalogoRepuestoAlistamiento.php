<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogoRepuestoAlistamiento extends Model
{
    public const CATEGORIA_REPUESTO = 'repuesto';

    public const CATEGORIA_ACCESORIO = 'accesorio';

    public const ESTADOS_LLANTA_REQUERIDA = [
        'desgastada_lisa' => 'Desgastada / Lisa',
        'cortada_golpeada' => 'Cortada / Golpeada',
        'faltante_no_tiene' => 'Faltante / No tiene',
        'caducada' => 'Caducada',
    ];

    protected $table = 'catalogo_repuestos_alistamiento';

    protected $fillable = [
        'nombre',
        'categoria',
        'requiere_estado_llanta',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requiere_estado_llanta' => 'boolean',
            'activo' => 'boolean',
        ];
    }
}

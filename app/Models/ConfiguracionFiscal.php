<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfiguracionFiscal extends Model
{
    public const CLAVE_IVA_GENERAL = 'iva_general';

    protected $table = 'configuracion_fiscal';

    protected $fillable = [
        'clave',
        'nombre',
        'valor',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:4',
            'activo' => 'boolean',
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfiguracionRetencion extends Model
{
    public const TIPO_IR = 'IR';

    public const TIPO_IVA = 'IVA';

    protected $table = 'configuracion_retenciones';

    protected $fillable = [
        'codigo_sri',
        'tipo',
        'nombre',
        'porcentaje',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'porcentaje' => 'decimal:2',
            'activo' => 'boolean',
        ];
    }
}

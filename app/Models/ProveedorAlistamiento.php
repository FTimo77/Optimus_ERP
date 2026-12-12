<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProveedorAlistamiento extends Model
{
    public const RUBROS_ETAPA1 = [
        'tapiceria' => 'Tapicería',
        'volantes' => 'Volantes',
        'placas' => 'Placas',
        'plasticos' => 'Plásticos',
    ];

    public const MODALIDAD_POR_ORDEN = 'por_orden';

    public const MODALIDAD_POR_PIEZA = 'por_pieza';

    public const MODALIDADES = [
        self::MODALIDAD_POR_ORDEN => 'Por orden (valor fijo)',
        self::MODALIDAD_POR_PIEZA => 'Por pieza (cantidad × tarifa)',
    ];

    protected $table = 'proveedores_alistamiento';

    protected $fillable = [
        'rubro',
        'nombre',
        'ruc_ci',
        'telefono',
        'direccion',
        'modalidad_cobro',
        'tarifa_base',
        'tarifa_esponja_base',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tarifa_base' => 'decimal:2',
            'tarifa_esponja_base' => 'decimal:2',
            'activo' => 'boolean',
        ];
    }
}

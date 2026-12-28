<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NotariaTarifa extends Model
{
    protected $table = 'notaria_tarifas';

    protected $fillable = [
        'notaria_id',
        'concepto',
        'monto',
        'activo',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'monto' => 'decimal:2',
            'activo' => 'boolean',
        ];
    }

    public function notaria(): BelongsTo
    {
        return $this->belongsTo(Notaria::class, 'notaria_id', 'id');
    }
}

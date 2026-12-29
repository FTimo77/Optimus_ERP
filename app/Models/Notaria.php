<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

class Notaria extends Model
{
    protected $table = 'notarias';

    protected $fillable = [
        'proveedor_id',
        'nombre',
        'numero_notaria',
        'ciudad',
        'ruc',
        'direccion',
        'telefono',
        'correo',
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

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id', 'id_proveedor');
    }

    public function proveedores(): HasMany
    {
        return $this->hasMany(Proveedor::class, 'notaria_id', 'id');
    }

    public function tarifas(): HasMany
    {
        return $this->hasMany(NotariaTarifa::class, 'notaria_id', 'id');
    }

    public function ordenesPago(): HasMany
    {
        return $this->hasMany(OrdenPagoProveedor::class, 'notaria_id', 'id');
    }

    /**
     * Obtiene o crea el registro independiente en `proveedores` (`tipo = 'Notaria'`)
     * vinculado a esta notaría, garantizando que nunca se mezcle con el proveedor del vehículo.
     */
    public function asegurarProveedorIndependiente(): ?int
    {
        if (! Schema::hasTable('proveedores')) {
            return null;
        }

        if ($this->proveedor_id !== null) {
            $existe = Proveedor::query()
                ->where('id_proveedor', (int) $this->proveedor_id)
                ->exists();
            if ($existe) {
                return (int) $this->proveedor_id;
            }
        }

        $rucLimpio = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', (string) ($this->ruc ?? '')) ?? '');
        $proveedor = null;

        if ($rucLimpio !== '') {
            $proveedor = Proveedor::query()
                ->where('tipo', 'Notaria')
                ->where('ruc_cedula', $rucLimpio)
                ->first();
        }

        if ($proveedor === null && trim((string) $this->nombre) !== '') {
            $proveedor = Proveedor::query()
                ->where('tipo', 'Notaria')
                ->where('nombre', trim((string) $this->nombre))
                ->first();
        }

        if ($proveedor === null) {
            $rucFinal = strlen($rucLimpio) >= 6
                ? substr($rucLimpio, 0, 20)
                : 'NOTARIA'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);

            if (Proveedor::query()->where('ruc_cedula', $rucFinal)->exists()) {
                $sufijo = 'N'.$this->id;
                $rucFinal = substr($rucFinal, 0, max(1, 20 - strlen($sufijo))).$sufijo;
            }

            $atributos = [
                'tipo' => 'Notaria',
                'es_tipo_banco' => false,
                'notaria_id' => null,
                'ruc_cedula' => $rucFinal,
                'nombre' => substr(trim((string) $this->nombre) ?: "Notaría #{$this->id}", 0, 150),
                'telefono' => $this->telefono ? substr(trim((string) $this->telefono), 0, 30) : null,
                'email' => $this->correo ? substr(trim((string) $this->correo), 0, 120) : null,
                'direccion' => $this->direccion ? substr(trim((string) $this->direccion), 0, 255) : 'Sin dirección registrada',
                'ciudad' => $this->ciudad ? substr(trim((string) $this->ciudad), 0, 100) : null,
            ];

            if (Schema::hasColumn('proveedores', 'cedula')) {
                $atributos['cedula'] = $rucFinal;
            }
            if (Schema::hasColumn('proveedores', 'correo')) {
                $atributos['correo'] = $atributos['email'];
            }

            $proveedor = Proveedor::query()->create($atributos);
        }

        $proveedorId = (int) $proveedor->id_proveedor;
        if (Schema::hasColumn('notarias', 'proveedor_id') && (int) ($this->proveedor_id ?? 0) !== $proveedorId) {
            $this->forceFill(['proveedor_id' => $proveedorId])->saveQuietly();
        }

        return $proveedorId;
    }
}

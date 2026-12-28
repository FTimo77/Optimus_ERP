<?php

namespace App\Services\VehiculoIngreso;

use App\Models\Tipo_combustible;
use App\Models\Transmision;
use Illuminate\Support\Str;

class AxisModeloParser
{
    /**
     * Normaliza un texto a mayúsculas ASCII sin tildes para comparaciones de catálogo.
     */
    public static function normalizarClave(string $texto): string
    {
        return mb_strtoupper(trim(Str::ascii($texto)), 'UTF-8');
    }

    /**
     * Extrae cilindraje, tipo de combustible y transmisión desde el string del campo `Modelo`
     * de AxisCloud/SRI únicamente como respaldo (fallback) cuando no fueron entregados
     * explícitamente en las etiquetas oficiales.
     *
     * @return array{
     *     cilindraje: string,
     *     combustible: string,
     *     id_tipo_combustible: int|string,
     *     transmision: string,
     *     id_transmision: int|string,
     * }
     */
    public static function extraerEspecificaciones(
        string $nombreModelo,
        string $cilindrajeActual = '',
        string $combustibleActual = '',
        string $transmisionActual = '',
        bool $resolverCatalogos = true,
    ): array {
        $textoModelo = mb_strtoupper(trim($nombreModelo), 'UTF-8');
        $cilindraje = trim($cilindrajeActual);
        $combustible = trim($combustibleActual);
        $transmision = trim($transmisionActual);

        // 1. Cilindraje (solo si AxisCloud/SRI no lo enviaron explícitamente)
        if ($cilindraje === '' && $textoModelo !== '' && preg_match('/\b([1-6]\.\d)(?:L|LT)?\b/iu', $textoModelo, $m)) {
            $cilindraje = (string) ((int) round(((float) $m[1]) * 1000));
        }

        // 2. Transmisión (solo si AxisCloud/SRI no la enviaron explícitamente)
        if ($transmision === '' && $textoModelo !== '') {
            if (preg_match('/\b(TA|AT|AUT|AUTOMATICA|AUTOMÁTICA|CVT|TIPTRONIC|DSG)\b/u', $textoModelo)) {
                $transmision = 'Automática';
            } elseif (preg_match('/\b(TM|MT|MEC|MANUAL|MECANICA|MECÁNICA)\b/u', $textoModelo)) {
                $transmision = 'Manual';
            }
        }

        // 3. Tipo de Combustible (solo si AxisCloud/SRI no lo enviaron explícitamente)
        if ($combustible === '' && $textoModelo !== '') {
            if (preg_match('/\b(TURBO\s+DIESEL|TURBO\s+DIÉSEL|DIESEL|DIÉSEL|DISEL|TDI|CRDI|D-4D)\b/u', $textoModelo)) {
                $combustible = 'Diésel';
            } elseif (preg_match('/\b(HIBRIDO|HÍBRIDO|HYBRID|HEV|PHEV)\b/u', $textoModelo)) {
                $combustible = 'Híbrido';
            } elseif (preg_match('/\b(ELECTRICO|ELÉCTRICO|ELECTRIC|EV)\b/u', $textoModelo)) {
                $combustible = 'Eléctrico';
            } elseif (preg_match('/\bGLP\b/u', $textoModelo)) {
                $combustible = 'GLP';
            } elseif (preg_match('/\b(GASOLINA|GAS|FLEX)\b/u', $textoModelo)) {
                $combustible = 'Gasolina';
            }
        }

        $idCombustible = '';
        $idTransmision = '';

        if ($resolverCatalogos) {
            if ($combustible !== '') {
                $registroCombustible = self::buscarOCrearCombustible($combustible);
                if ($registroCombustible !== null) {
                    $idCombustible = (int) $registroCombustible->id_tipo_combustible;
                    $combustible = (string) $registroCombustible->nombre;
                }
            }

            if ($transmision !== '') {
                $registroTransmision = self::buscarOCrearTransmision($transmision);
                if ($registroTransmision !== null) {
                    $idTransmision = (int) $registroTransmision->id_transmision;
                    $transmision = (string) $registroTransmision->nombre;
                }
            }
        }

        return [
            'cilindraje' => $cilindraje,
            'combustible' => $combustible,
            'id_tipo_combustible' => $idCombustible,
            'transmision' => $transmision,
            'id_transmision' => $idTransmision,
        ];
    }

    public static function buscarOCrearCombustible(string $nombre): ?Tipo_combustible
    {
        $claveBuscada = self::normalizarClave($nombre);
        if ($claveBuscada === '') {
            return null;
        }

        $existente = Tipo_combustible::query()
            ->get(['id_tipo_combustible', 'nombre'])
            ->first(static fn (Tipo_combustible $item): bool => self::normalizarClave((string) $item->nombre) === $claveBuscada);

        if ($existente !== null) {
            return $existente;
        }

        return Tipo_combustible::firstOrCreate(['nombre' => trim($nombre)]);
    }

    public static function buscarOCrearTransmision(string $nombre): ?Transmision
    {
        $claveBuscada = self::normalizarClave($nombre);
        if ($claveBuscada === '') {
            return null;
        }

        $existente = Transmision::query()
            ->get(['id_transmision', 'nombre'])
            ->first(static fn (Transmision $item): bool => self::normalizarClave((string) $item->nombre) === $claveBuscada);

        if ($existente !== null) {
            return $existente;
        }

        return Transmision::firstOrCreate(['nombre' => trim($nombre)]);
    }
}

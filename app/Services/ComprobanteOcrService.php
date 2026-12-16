<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class ComprobanteOcrService
{
    /**
     * Campos clave obligatorios que deben ser verificados en cada comprobante.
     *
     * @var list<string>
     */
    public const CAMPOS_CLAVE = [
        'fecha_comprobante',
        'nombre_pagador',
        'beneficiario',
        'numero_comprobante',
        'monto',
    ];

    /**
     * Fachada estática reutilizable desde cualquier controlador del ERP.
     *
     * @return array<string, mixed>
     */
    public static function analizar(UploadedFile $archivo, string $moduloOrigen = 'general'): array
    {
        return app(self::class)->analizarArchivo($archivo, $moduloOrigen);
    }

    /**
     * @return array<string, mixed>
     */
    public function analizarArchivo(UploadedFile $archivo, string $moduloOrigen = 'general'): array
    {
        $apiKey = trim((string) config('services.gemini.api_key', ''));
        if ($apiKey === '') {
            return $this->respuestaFallbackManual(
                'El motor OCR no está configurado. Ingresa los datos del comprobante manualmente.',
            );
        }

        try {
            [$bytes, $mimeType] = $this->prepararContenidoParaOcr($archivo);
            $payload = $this->construirPayloadGemini($bytes, $mimeType);
            $respuestaCruda = $this->ejecutarEscaneoGemini($apiKey, $payload);

            if (isset($respuestaCruda['error'])) {
                $msgError = (string) ($respuestaCruda['error']['message'] ?? 'Error al consultar Gemini.');
                Log::warning('ComprobanteOcrService: error retornado por Gemini.', [
                    'modulo' => $moduloOrigen,
                    'error' => $msgError,
                ]);

                return $this->respuestaFallbackManual(
                    'No se pudo leer automáticamente el comprobante. Completa los campos manualmente.',
                );
            }

            $texto = (string) ($respuestaCruda['candidates'][0]['content']['parts'][0]['text'] ?? '');
            $jsonExtraido = $this->extraerJsonDeTexto($texto);

            if ($jsonExtraido === null) {
                return $this->respuestaFallbackManual(
                    'La imagen no permitió extraer un formato legible. Ingresa los datos manualmente.',
                );
            }

            return $this->normalizarResultado($jsonExtraido);
        } catch (Throwable $exception) {
            Log::warning('ComprobanteOcrService: excepción durante lectura OCR.', [
                'modulo' => $moduloOrigen,
                'error' => $exception->getMessage(),
            ]);

            return $this->respuestaFallbackManual(
                'No se pudo analizar la imagen automáticamente. Completa los datos del comprobante manualmente.',
            );
        }
    }

    /**
     * Normaliza la salida de Gemini y aplica la regla determinista de baja legibilidad.
     *
     * @param  array<string, mixed>  $crudo
     * @return array<string, mixed>
     */
    public function normalizarResultado(array $crudo): array
    {
        $fecha = $this->normalizarFecha($crudo['fecha_comprobante'] ?? null);
        $nombrePagador = $this->limpiarTexto($crudo['nombre_pagador'] ?? null);
        $beneficiario = $this->limpiarTexto($crudo['beneficiario'] ?? null);
        $numeroComprobante = $this->limpiarTexto($crudo['numero_comprobante'] ?? null);
        $monto = $this->normalizarMonto($crudo['monto'] ?? null);
        $banco = $this->limpiarTexto($crudo['banco_entidad'] ?? null);

        $datos = [
            'fecha_comprobante' => $fecha,
            'nombre_pagador' => $nombrePagador,
            'beneficiario' => $beneficiario,
            'numero_comprobante' => $numeroComprobante,
            'monto' => $monto,
            'banco_entidad' => $banco,
        ];

        $confianzaCruda = is_array($crudo['confianza'] ?? null) ? $crudo['confianza'] : [];
        $confianza = [];
        $camposDudosos = [];

        if (is_array($crudo['campos_dudosos'] ?? null)) {
            foreach ($crudo['campos_dudosos'] as $campo) {
                if (is_string($campo) && in_array($campo, self::CAMPOS_CLAVE, true)) {
                    $camposDudosos[] = $campo;
                }
            }
        }

        foreach (self::CAMPOS_CLAVE as $campo) {
            $nivel = strtolower(trim((string) ($confianzaCruda[$campo] ?? '')));
            if (! in_array($nivel, ['alta', 'media', 'baja', 'ilegible'], true)) {
                $nivel = $datos[$campo] !== null ? 'media' : 'ilegible';
            }

            // Regla de seguridad: si el valor llegó vacío/nulo, forzar confianza 'ilegible'
            if ($datos[$campo] === null || $datos[$campo] === '') {
                $nivel = 'ilegible';
            }

            $confianza[$campo] = $nivel;

            if (in_array($nivel, ['baja', 'ilegible'], true)) {
                $camposDudosos[] = $campo;
            }
        }

        $camposDudosos = array_values(array_unique($camposDudosos));
        $requiereRevisionManual = $camposDudosos !== [];
        $observacionLegibilidad = $this->limpiarTexto($crudo['observacion_legibilidad'] ?? null) ?? '';

        $mensajeAlerta = $requiereRevisionManual
            ? ($observacionLegibilidad !== ''
                ? "Comprobante con baja legibilidad ({$observacionLegibilidad}). Verifica o completa manualmente los campos resaltados."
                : 'Comprobante parcialmente ilegible o con baja nitidez: por favor ingresa o verifica manualmente los campos marcados en amarillo.')
            : 'Datos leídos automáticamente del comprobante (verifica antes de guardar).';

        return [
            'success' => true,
            'datos' => $datos,
            'confianza' => $confianza,
            'requiere_revision_manual' => $requiereRevisionManual,
            'campos_dudosos' => $camposDudosos,
            'observacion_legibilidad' => $observacionLegibilidad,
            'mensaje_alerta' => $mensajeAlerta,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function respuestaFallbackManual(string $mensaje): array
    {
        return [
            'success' => true,
            'datos' => [
                'fecha_comprobante' => null,
                'nombre_pagador' => null,
                'beneficiario' => null,
                'numero_comprobante' => null,
                'monto' => null,
                'banco_entidad' => null,
            ],
            'confianza' => array_fill_keys(self::CAMPOS_CLAVE, 'ilegible'),
            'requiere_revision_manual' => true,
            'campos_dudosos' => self::CAMPOS_CLAVE,
            'observacion_legibilidad' => $mensaje,
            'mensaje_alerta' => $mensaje,
        ];
    }

    /**
     * Optimiza imágenes con GD (redimensión segura, contraste y nitidez) para mejorar OCR.
     *
     * @return array{0: string, 1: string}
     */
    private function prepararContenidoParaOcr(UploadedFile $archivo): array
    {
        $contenido = file_get_contents($archivo->getRealPath());
        if (! is_string($contenido) || $contenido === '') {
            throw new RuntimeException('No se pudo leer el archivo subido.');
        }

        $mime = (string) ($archivo->getMimeType() ?: 'application/octet-stream');

        if (! str_starts_with($mime, 'image/') || ! function_exists('imagecreatefromstring')) {
            return [$contenido, $mime];
        }

        try {
            $img = @imagecreatefromstring($contenido);
            if ($img === false) {
                return [$contenido, $mime];
            }

            $ancho = imagesx($img);
            $alto = imagesy($img);
            $maxDim = 1800;

            if ($ancho > $maxDim || $alto > $maxDim) {
                $ratio = min($maxDim / max(1, $ancho), $maxDim / max(1, $alto));
                $nuevoAncho = max(1, (int) round($ancho * $ratio));
                $nuevoAlto = max(1, (int) round($alto * $ratio));
                $redimensionada = imagecreatetruecolor($nuevoAncho, $nuevoAlto);
                imagecopyresampled($redimensionada, $img, 0, 0, 0, 0, $nuevoAncho, $nuevoAlto, $ancho, $alto);
                imagedestroy($img);
                $img = $redimensionada;
            }

            // Mejora suave de contraste y nitidez para fotos borrosas o recibos térmicos
            @imagefilter($img, IMG_FILTER_CONTRAST, -12);
            if (function_exists('imageconvolution')) {
                $sharpen = [
                    [0, -1, 0],
                    [-1, 5, -1],
                    [0, -1, 0],
                ];
                @imageconvolution($img, $sharpen, 1, 0);
            }

            ob_start();
            imagejpeg($img, null, 88);
            $optimizado = ob_get_clean();
            imagedestroy($img);

            if (is_string($optimizado) && $optimizado !== '') {
                return [$optimizado, 'image/jpeg'];
            }
        } catch (Throwable) {
            // Si GD falla, devolver contenido original sin interrumpir OCR
        }

        return [$contenido, $mime];
    }

    /**
     * @return array<string, mixed>
     */
    private function construirPayloadGemini(string $bytes, string $mimeType): array
    {
        $prompt = <<<'PROMPT'
Eres un sistema OCR contable especializado en comprobantes bancarios, transferencias, depósitos y recibos de pago de Ecuador (Banco Pichincha, Produbanco, Guayaquil, Pacífico, Internacional, Bolivariano, Cooperativas, DeUna, etc.).

Analiza cuidadosamente el comprobante adjunto y extrae ÚNICAMENTE la información visible, sin inventar ni suponer dígitos ilegibles.

Devuelve estrictamente un objeto JSON válido con esta estructura exacta:
{
  "fecha_comprobante": "YYYY-MM-DD o null",
  "nombre_pagador": "Nombre completo del ordenante/pagador o empresa que realiza el pago, o null",
  "beneficiario": "Nombre completo de la persona natural o empresa beneficiaria/receptora del dinero, o null",
  "numero_comprobante": "Número de comprobante, referencia, documento o secuencial bancario, o null",
  "monto": 123.45,
  "banco_entidad": "Nombre del banco o cooperativa detectada, o null",
  "confianza": {
    "fecha_comprobante": "alta|media|baja|ilegible",
    "nombre_pagador": "alta|media|baja|ilegible",
    "beneficiario": "alta|media|baja|ilegible",
    "numero_comprobante": "alta|media|baja|ilegible",
    "monto": "alta|media|baja|ilegible"
  },
  "campos_dudosos": ["lista de nombres exactos de campos con baja legibilidad o dudosos"],
  "observacion_legibilidad": "Explicación corta en español si la foto está borrosa, cortada, con reflejo o pixelada; cadena vacía si es nítida."
}

Reglas estrictas:
- En 'beneficiario': extrae el nombre completo de la persona natural o empresa que recibe el dinero (ej. 'Beneficiario', 'Cuenta destino / Titular', 'Acreditado a', 'Nombre receptor'). No lo confundas con el ordenante/pagador.
- Si un campo no es claramente legible o está cortado, coloca null en su valor y "baja" o "ilegible" en su confianza.
- Convierte fechas como 09/12/2026 o 9 dic 2026 a formato ISO YYYY-MM-DD.
- En monto devuelve un número decimal con punto (sin símbolo $). Si es ilegible, devuelve null.
PROMPT;

        return [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt],
                        [
                            'inlineData' => [
                                'mimeType' => $mimeType,
                                'data' => base64_encode($bytes),
                            ],
                        ],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.0,
                'responseMimeType' => 'application/json',
            ],
        ];
    }

    /**
     * Invoca el conector estándar `escanear_gemini.cjs` (reemplazable en pruebas unitarias).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function ejecutarEscaneoGemini(string $apiKey, array $payload): array
    {
        $scriptPath = base_path('escanear_gemini.cjs');
        if (! is_file($scriptPath)) {
            throw new RuntimeException('No se encontró escanear_gemini.cjs en la raíz del proyecto.');
        }

        $token = bin2hex(random_bytes(12));
        $archivoEntrada = storage_path("app/gemini_comp_in_{$token}.json");
        $archivoSalida = storage_path("app/gemini_comp_out_{$token}.json");

        try {
            $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);
            if ($jsonPayload === false || file_put_contents($archivoEntrada, $jsonPayload) === false) {
                throw new RuntimeException('No se pudo crear el archivo temporal de entrada para Gemini.');
            }

            $comando = sprintf(
                'node %s %s %s %s 2>&1',
                escapeshellarg($scriptPath),
                escapeshellarg($apiKey),
                escapeshellarg($archivoEntrada),
                escapeshellarg($archivoSalida),
            );

            $salida = [];
            $codigo = 0;
            exec($comando, $salida, $codigo);

            if (! is_file($archivoSalida)) {
                throw new RuntimeException('escanear_gemini.cjs no generó archivo de salida (código '.$codigo.').');
            }

            $contenido = file_get_contents($archivoSalida);
            $decodificado = is_string($contenido) ? json_decode($contenido, true) : null;

            if (! is_array($decodificado)) {
                throw new RuntimeException('La salida de escanear_gemini.cjs no es un JSON válido.');
            }

            return $decodificado;
        } finally {
            @unlink($archivoEntrada);
            @unlink($archivoSalida);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function extraerJsonDeTexto(string $texto): ?array
    {
        $limpio = trim($texto);
        if ($limpio === '') {
            return null;
        }

        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $limpio, $m) === 1) {
            $limpio = $m[1];
        }

        $decodificado = json_decode($limpio, true);
        if (is_array($decodificado)) {
            return $decodificado;
        }

        $inicio = strpos($limpio, '{');
        $fin = strrpos($limpio, '}');
        if ($inicio !== false && $fin !== false && $fin > $inicio) {
            $sub = substr($limpio, $inicio, $fin - $inicio + 1);
            $decodificado = json_decode($sub, true);

            return is_array($decodificado) ? $decodificado : null;
        }

        return null;
    }

    private function normalizarFecha(mixed $valor): ?string
    {
        if (! is_string($valor)) {
            return null;
        }
        $v = trim($valor);
        if ($v === '' || strtolower($v) === 'null') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) === 1) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
        }
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})/', $v, $m) === 1) {
            return checkdate((int) $m[2], (int) $m[1], (int) $m[3]) ? "{$m[3]}-{$m[2]}-{$m[1]}" : null;
        }

        return null;
    }

    private function normalizarMonto(mixed $valor): ?float
    {
        if (is_int($valor) || is_float($valor)) {
            return $valor > 0 ? round((float) $valor, 2) : null;
        }
        if (! is_string($valor)) {
            return null;
        }
        $limpio = preg_replace('/[^0-9.,]/', '', trim($valor)) ?? '';
        if ($limpio === '') {
            return null;
        }
        if (str_contains($limpio, ',') && str_contains($limpio, '.')) {
            $limpio = str_replace(',', '', $limpio);
        } elseif (str_contains($limpio, ',')) {
            $limpio = str_replace(',', '.', $limpio);
        }
        if (! is_numeric($limpio)) {
            return null;
        }
        $num = round((float) $limpio, 2);

        return $num > 0 ? $num : null;
    }

    private function limpiarTexto(mixed $valor): ?string
    {
        if (! is_string($valor)) {
            return null;
        }
        $v = trim($valor);

        return ($v === '' || strtolower($v) === 'null') ? null : $v;
    }
}

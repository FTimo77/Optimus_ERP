<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class FacturaOcrService
{
    /**
     * Campos clave de una factura electrónica ecuatoriana (SRI).
     *
     * @var list<string>
     */
    public const CAMPOS_CLAVE = [
        'numero_factura',
        'clave_acceso_sri',
        'fecha_emision_factura',
        'ruc_emisor',
        'razon_social_emisor',
        'subtotal_0',
        'subtotal_iva',
        'porcentaje_iva',
        'valor_iva',
        'total_factura',
    ];

    /**
     * Fachada estática reutilizable desde cualquier controlador del ERP.
     *
     * @return array<string, mixed>
     */
    public static function analizar(UploadedFile $archivo, string $moduloOrigen = 'contabilidad'): array
    {
        return app(self::class)->analizarArchivo($archivo, $moduloOrigen);
    }

    /**
     * @return array<string, mixed>
     */
    public function analizarArchivo(UploadedFile $archivo, string $moduloOrigen = 'contabilidad'): array
    {
        $apiKey = trim((string) config('services.gemini.api_key', ''));
        if ($apiKey === '') {
            return $this->respuestaFallbackManual(
                'El motor OCR no está configurado. Ingresa los datos de la factura manualmente.',
            );
        }

        try {
            [$bytes, $mimeType] = $this->prepararContenidoParaOcr($archivo);
            $payload = $this->construirPayloadGemini($bytes, $mimeType);
            $respuestaCruda = $this->ejecutarEscaneoGemini($apiKey, $payload);

            if (isset($respuestaCruda['error'])) {
                $msgError = (string) ($respuestaCruda['error']['message'] ?? 'Error al consultar Gemini.');
                Log::warning('FacturaOcrService: error retornado por Gemini.', [
                    'modulo' => $moduloOrigen,
                    'error' => $msgError,
                ]);

                return $this->respuestaFallbackManual(
                    'No se pudo leer automáticamente la factura. Completa los campos manualmente.',
                );
            }

            $texto = (string) ($respuestaCruda['candidates'][0]['content']['parts'][0]['text'] ?? '');
            $jsonExtraido = $this->extraerJsonDeTexto($texto);

            if ($jsonExtraido === null) {
                return $this->respuestaFallbackManual(
                    'El documento no permitió extraer un formato legible. Ingresa los datos de la factura manualmente.',
                );
            }

            return $this->normalizarResultado($jsonExtraido);
        } catch (Throwable $exception) {
            Log::warning('FacturaOcrService: excepción durante lectura OCR.', [
                'modulo' => $moduloOrigen,
                'error' => $exception->getMessage(),
            ]);

            return $this->respuestaFallbackManual(
                'No se pudo analizar la factura automáticamente. Completa los datos manualmente.',
            );
        }
    }

    /**
     * Normaliza la salida de Gemini para facturas electrónicas del SRI Ecuador.
     *
     * @param  array<string, mixed>  $crudo
     * @return array<string, mixed>
     */
    public function normalizarResultado(array $crudo): array
    {
        $numeroFactura = $this->normalizarNumeroFactura($crudo['numero_factura'] ?? null);
        $claveAcceso = $this->normalizarClaveAcceso($crudo['clave_acceso_sri'] ?? null);
        $fechaEmision = $this->normalizarFecha($crudo['fecha_emision_factura'] ?? null);
        $rucEmisor = $this->normalizarRuc($crudo['ruc_emisor'] ?? null);
        $razonSocial = $this->limpiarTexto($crudo['razon_social_emisor'] ?? null);

        $subtotal0 = $this->normalizarMontoNoNegativo($crudo['subtotal_0'] ?? null);
        $subtotalIva = $this->normalizarMontoNoNegativo($crudo['subtotal_iva'] ?? null);
        $porcentajeIva = $this->normalizarPorcentaje($crudo['porcentaje_iva'] ?? null);
        $valorIva = $this->normalizarMontoNoNegativo($crudo['valor_iva'] ?? null);
        $totalFactura = $this->normalizarMontoNoNegativo($crudo['total_factura'] ?? null);

        $datos = [
            'numero_factura' => $numeroFactura,
            'clave_acceso_sri' => $claveAcceso,
            'fecha_emision_factura' => $fechaEmision,
            'ruc_emisor' => $rucEmisor,
            'razon_social_emisor' => $razonSocial,
            'subtotal_0' => $subtotal0,
            'subtotal_iva' => $subtotalIva,
            'porcentaje_iva' => $porcentajeIva,
            'valor_iva' => $valorIva,
            'total_factura' => $totalFactura,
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
                ? "Factura con baja legibilidad ({$observacionLegibilidad}). Verifica o completa manualmente los campos resaltados."
                : 'Algunos campos de la factura no se leyeron con claridad: revisa o completa manualmente los campos marcados.')
            : 'Datos de factura leídos automáticamente (verifica antes de guardar).';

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
            'success' => false,
            'ocr_fallido' => true,
            'datos' => array_fill_keys(self::CAMPOS_CLAVE, null),
            'confianza' => array_fill_keys(self::CAMPOS_CLAVE, 'ilegible'),
            'requiere_revision_manual' => true,
            'campos_dudosos' => self::CAMPOS_CLAVE,
            'observacion_legibilidad' => $mensaje,
            'mensaje_alerta' => $mensaje,
        ];
    }

    /**
     * Prepara PDF o imagen para envío a Gemini. Normaliza MIME para PDFs detectados como octet-stream.
     *
     * @return array{0: string, 1: string}
     */
    private function prepararContenidoParaOcr(UploadedFile $archivo): array
    {
        $contenido = file_get_contents($archivo->getRealPath());
        if (! is_string($contenido) || $contenido === '') {
            throw new RuntimeException('No se pudo leer el archivo de factura subido.');
        }

        $mime = (string) ($archivo->getMimeType() ?: 'application/octet-stream');
        $extension = strtolower((string) $archivo->getClientOriginalExtension());

        if ($extension === 'pdf' || str_starts_with($contenido, '%PDF')) {
            return [$contenido, 'application/pdf'];
        }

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

            @imagefilter($img, IMG_FILTER_CONTRAST, -10);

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
Eres un sistema OCR contable especializado en Facturas Electrónicas (RIDE) y comprobantes de venta autorizados por el SRI de Ecuador.

Analiza cuidadosamente el documento PDF o imagen adjunto y extrae ÚNICAMENTE la información visible, sin inventar ni suponer dígitos ilegibles.

Devuelve estrictamente un objeto JSON válido con esta estructura exacta:
{
  "numero_factura": "001-001-000012345 o null",
  "clave_acceso_sri": "49 dígitos numéricos exactos de la Clave de Acceso / Número de Autorización del SRI, o null",
  "fecha_emision_factura": "YYYY-MM-DD o null",
  "ruc_emisor": "13 dígitos numéricos del RUC del emisor/proveedor, o null",
  "razon_social_emisor": "Razón social o nombre comercial del emisor/proveedor, o null",
  "subtotal_0": 0.00,
  "subtotal_iva": 100.00,
  "porcentaje_iva": 15.00,
  "valor_iva": 15.00,
  "total_factura": 115.00,
  "confianza": {
    "numero_factura": "alta|media|baja|ilegible",
    "clave_acceso_sri": "alta|media|baja|ilegible",
    "fecha_emision_factura": "alta|media|baja|ilegible",
    "ruc_emisor": "alta|media|baja|ilegible",
    "razon_social_emisor": "alta|media|baja|ilegible",
    "subtotal_0": "alta|media|baja|ilegible",
    "subtotal_iva": "alta|media|baja|ilegible",
    "porcentaje_iva": "alta|media|baja|ilegible",
    "valor_iva": "alta|media|baja|ilegible",
    "total_factura": "alta|media|baja|ilegible"
  },
  "campos_dudosos": ["lista de nombres exactos de campos con baja legibilidad o dudosos"],
  "observacion_legibilidad": "Explicación corta en español si el documento está borroso, cortado o incompleto; cadena vacía si es nítido."
}

Reglas estrictas:
- 'numero_factura': formato 3-3-9 (ej. 001-002-000045678).
- 'clave_acceso_sri': extrae exactamente los 49 dígitos sin espacios (suele aparecer bajo "CLAVE DE ACCESO" o "NÚMERO DE AUTORIZACIÓN").
- 'ruc_emisor': corresponde al RUC del emisor (parte superior del RIDE), NO al RUC/cédula del comprador/cliente.
- 'subtotal_0': suma de SUBTOTAL 0% + SUBTOTAL NO OBJETO DE IVA + SUBTOTAL EXENTO DE IVA si aplica. Si es 0.00, devuelve 0.
- 'subtotal_iva': SUBTOTAL gravado con IVA (ej. SUBTOTAL 15% o SUBTOTAL 12%). Si es 0.00, devuelve 0.
- 'porcentaje_iva': número decimal (ej. 15 o 12 o 5) según la tarifa de IVA impresa en la factura.
- Convierte fechas como 20/12/2026 a formato ISO YYYY-MM-DD.
- Todos los montos deben ser números decimales con punto (sin símbolo $). Si un campo es ilegible, devuelve null y márcalo en 'campos_dudosos'.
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
     * Reutiliza el conector estándar `escanear_gemini.cjs` (reemplazable en pruebas unitarias).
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
        $archivoEntrada = storage_path("app/gemini_fact_in_{$token}.json");
        $archivoSalida = storage_path("app/gemini_fact_out_{$token}.json");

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

    private function normalizarNumeroFactura(mixed $valor): ?string
    {
        $v = $this->limpiarTexto($valor);
        if ($v === null) {
            return null;
        }
        $soloDigitos = preg_replace('/\D/', '', $v) ?? '';
        if (strlen($soloDigitos) === 15) {
            return substr($soloDigitos, 0, 3).'-'.substr($soloDigitos, 3, 3).'-'.substr($soloDigitos, 6, 9);
        }

        return mb_substr($v, 0, 20);
    }

    private function normalizarClaveAcceso(mixed $valor): ?string
    {
        $v = $this->limpiarTexto($valor);
        if ($v === null) {
            return null;
        }
        $soloDigitos = preg_replace('/\D/', '', $v) ?? '';

        return strlen($soloDigitos) === 49 ? $soloDigitos : null;
    }

    private function normalizarRuc(mixed $valor): ?string
    {
        $v = $this->limpiarTexto($valor);
        if ($v === null) {
            return null;
        }
        $soloDigitos = preg_replace('/\D/', '', $v) ?? '';

        return strlen($soloDigitos) === 13 ? $soloDigitos : null;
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

    private function normalizarMontoNoNegativo(mixed $valor): ?float
    {
        if (is_int($valor) || is_float($valor)) {
            return $valor >= 0 ? round((float) $valor, 2) : null;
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

        return $num >= 0 ? $num : null;
    }

    private function normalizarPorcentaje(mixed $valor): ?float
    {
        $num = $this->normalizarMontoNoNegativo($valor);
        if ($num === null || $num > 100) {
            return null;
        }

        return $num;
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

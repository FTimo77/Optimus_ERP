<?php

namespace App\Services\VehiculoIngreso;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class GeminiMatriculaOcrService
{
    /**
     * Extrae los datos estructurados de una matrícula vehicular ecuatoriana usando Gemini API.
     *
     * @return array{ok: true, placa: string, datos: array<string, mixed>}|array{ok: false, response: JsonResponse}
     */
    public function extraerDatosMatricula(UploadedFile $archivo): array
    {
        $extensionOriginal = strtolower((string) $archivo->getClientOriginalExtension());
        $mimeDetectado = strtolower(trim((string) ($archivo->getMimeType() ?? '')));
        $mimeType = match (true) {
            $extensionOriginal === 'pdf' => 'application/pdf',
            in_array($extensionOriginal, ['jpg', 'jpeg'], true) => 'image/jpeg',
            $extensionOriginal === 'png' => 'image/png',
            $extensionOriginal === 'webp' => 'image/webp',
            in_array($mimeDetectado, ['application/x-pdf', 'application/acrobat', 'applications/vnd.pdf', 'text/pdf', 'text/x-pdf', 'application/octet-stream', ''], true) => 'application/pdf',
            default => $mimeDetectado,
        };
        $archivoBytes = file_get_contents($archivo->getRealPath());

        if (! is_string($archivoBytes)) {
            return [
                'ok' => false,
                'response' => response()->json([
                    'success' => false,
                    'message' => 'No se pudo leer el documento subido. Vuelve a seleccionarlo e inténtalo otra vez.',
                ], 422),
            ];
        }

        [$base64Data, $mimeType] = $this->prepararContenidoBase64($archivoBytes, $mimeType);

        $apiKey = config('services.gemini.api_key');
        if (! is_string($apiKey) || trim($apiKey) === '') {
            return [
                'ok' => false,
                'response' => response()->json([
                    'success' => false,
                    'message' => 'Gemini no está configurado. Define GEMINI_API_KEY en .env y limpia la caché de configuración.',
                ], 503),
            ];
        }

        $prompt = 'Analiza este documento de matrícula vehicular de Ecuador. Extrae solo los datos que sean visibles; no inventes ni deduzcas valores. '
            .'FORMATO ESTRICTO DE PLACA ECUATORIANA: La placa consta de 3 LETRAS iniciales (posiciones 1, 2 y 3) seguidas de 3 o 4 NÚMEROS (posiciones 4 en adelante). '
            .'Si detectas una forma circular en cualquiera de las 3 primeras posiciones, SIEMPRE es la letra "O" (nunca el número "0"). '
            .'Si detectas una forma circular a partir de la 4.ª posición en adelante, SIEMPRE es el número "0" (nunca la letra "O"). '
            .'Devuelve únicamente un objeto JSON con estas claves exactas: '
            .'{"placa": "", "lugar_matricula": "", "chasis": "", "motor": "", "cilindraje": "", "marca": "", "modelo": "", "anio": "", "anio_expedicion": "", "fecha_emision": "", "fecha_caduca": "", "color": "", "clase": "", "pais": "", "tipo_vehiculo": "", "servicio": "", "propietario": "", "cedula_propietario": ""}. '
            .'REGLA PARA "lugar_matricula" (LUGAR DE EXPEDICIÓN / MATRICULACIÓN): '
            .'1. Revisa primero el ENCABEZADO SUPERIOR de la matrícula (junto al logo de la Agencia Nacional de Tránsito y el escudo cantonal, debajo de "REPÚBLICA DEL ECUADOR" / "GOBIERNO AUTÓNOMO DESCENTRALIZADO"). Ahí aparece el nombre de la entidad emisora, por ejemplo: "MUNICIPALIDAD DE AMBATO", "GAD MUNICIPAL DE ...", "ALCALDÍA DE ...", "AMT QUITO", "ATM GUAYAQUIL", etc. (Nota: ignora cualquier número de folio o código numérico impreso encima de esas letras). '
            .'2. Si el documento también incluye la tabla ".:Historia de Cambios:.", verifica la fila más reciente cuyo TIPO sea "MATRICULACION ANUAL PARA VEHICULOS" en la columna "INSTITUCIÓN" (ej. "DTM-DIRECCIÓN DE TRÁNSITO TRANSPORTE Y MOVILIDAD DE AMBATO"). '
            .'3. Extrae únicamente el nombre limpio del cantón o ciudad en MAYÚSCULAS (ej. "AMBATO", "QUITO", "GUAYAQUIL", "CUENCA", "LATACUNGA", "RIOBAMBA"). '
            .'En "anio" indica únicamente el año de fabricación/modelo y en "anio_expedicion" el año de emisión o revisión. '
            .'Copia "fecha_emision" y "fecha_caduca" tal como aparecen, sin inferirlas de otras fechas. '
            .'Si un dato no es legible o no aparece, usa una cadena vacía.';

        $model = config('services.gemini.model', 'gemini-3.5-flash-lite');

        try {
            $responseIA = Http::acceptJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->connectTimeout(10)
                ->timeout(60)
                ->retry(
                    [1000],
                    0,
                    fn (Throwable $exception): bool => $exception instanceof RequestException
                        && $exception->response->status() === 503,
                    false,
                )
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                    'contents' => [
                        [
                            'parts' => [
                                ['text' => $prompt],
                                [
                                    'inline_data' => [
                                        'mime_type' => $mimeType,
                                        'data' => $base64Data,
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                    ],
                ]);
        } catch (ConnectionException $exception) {
            Log::warning('Gemini vehicle document OCR request could not connect.', [
                'exception' => $exception->getMessage(),
            ]);

            return [
                'ok' => false,
                'response' => response()->json([
                    'success' => false,
                    'message' => 'No se pudo conectar con Gemini. Revisa la conexión del servidor e inténtalo otra vez.',
                ], 503),
            ];
        }

        if (! $responseIA->successful()) {
            return [
                'ok' => false,
                'response' => $this->construirRespuestaErrorGemini($responseIA->status(), $responseIA->json('error.status')),
            ];
        }

        $textoIA = $responseIA->json('candidates.0.content.parts.0.text');
        $datosMatricula = is_string($textoIA) ? json_decode($textoIA, true) : null;

        if (! is_array($datosMatricula) || empty($datosMatricula['placa'])) {
            return [
                'ok' => false,
                'response' => response()->json([
                    'success' => false,
                    'message' => 'La IA no logró identificar una placa legible en el documento subido.',
                ], 422),
            ];
        }

        $placa = $this->normalizarPlacaEcuatoriana((string) $datosMatricula['placa']);

        if (! preg_match('/^[A-Z0-9]{6,10}$/D', $placa)) {
            return [
                'ok' => false,
                'response' => response()->json([
                    'success' => false,
                    'message' => 'La IA devolvió una placa con formato no válido. Verifica el documento e inténtalo otra vez.',
                ], 422),
            ];
        }

        $datosMatricula['placa'] = $placa;
        if (isset($datosMatricula['lugar_matricula']) && is_string($datosMatricula['lugar_matricula'])) {
            $datosMatricula['lugar_matricula'] = $this->normalizarLugarMatricula($datosMatricula['lugar_matricula']);
        }

        return [
            'ok' => true,
            'placa' => $placa,
            'datos' => $datosMatricula,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function prepararContenidoBase64(string $archivoBytes, string $mimeType): array
    {
        if (str_starts_with($mimeType, 'image/') && function_exists('imagecreatefromstring')) {
            $imgRaw = @imagecreatefromstring($archivoBytes);
            if ($imgRaw !== false) {
                $ancho = imagesx($imgRaw);
                $alto = imagesy($imgRaw);
                $maxDim = 2200;

                if ($ancho > $maxDim || $alto > $maxDim) {
                    $ratio = min($maxDim / $ancho, $maxDim / $alto);
                    $nuevoAncho = (int) round($ancho * $ratio);
                    $nuevoAlto = (int) round($alto * $ratio);
                    $imgResized = @imagescale($imgRaw, $nuevoAncho, $nuevoAlto);
                    if ($imgResized !== false) {
                        imagedestroy($imgRaw);
                        $imgRaw = $imgResized;
                    }
                }

                ob_start();
                imagejpeg($imgRaw, null, 92);
                $jpegNitido = ob_get_clean();
                imagedestroy($imgRaw);

                if ($jpegNitido) {
                    return [base64_encode($jpegNitido), 'image/jpeg'];
                }
            }
        }

        return [base64_encode($archivoBytes), $mimeType];
    }

    private function construirRespuestaErrorGemini(int $httpStatus, mixed $providerStatus): JsonResponse
    {
        Log::warning('Gemini vehicle document OCR request failed.', [
            'http_status' => $httpStatus,
            'provider_status' => is_string($providerStatus) ? $providerStatus : null,
        ]);

        if (in_array($httpStatus, [401, 403], true)
            || in_array($providerStatus, ['UNAUTHENTICATED', 'PERMISSION_DENIED', 'API_KEY_INVALID'], true)) {
            $message = 'Gemini rechazó la clave o sus permisos. Confirma que la clave sea válida y que el proyecto tenga acceso a Gemini API.';
        } elseif ($httpStatus === 429 || $providerStatus === 'RESOURCE_EXHAUSTED') {
            $message = 'Se alcanzó la cuota o el límite de solicitudes de Gemini. Inténtalo más tarde o revisa el plan del proyecto.';
        } elseif ($httpStatus === 404) {
            $message = 'No se encontró el modelo de Gemini configurado. Revisa GEMINI_MODEL en .env.';
        } elseif ($httpStatus === 503) {
            $message = 'Gemini está temporalmente no disponible. El sistema reintentó una vez; espera un momento y vuelve a escanear.';
        } elseif ($httpStatus === 400) {
            $message = 'Gemini rechazó el archivo o la solicitud. Confirma el modelo y que el documento sea válido.';
        } else {
            $message = "Gemini no pudo procesar el documento (HTTP {$httpStatus}). Revisa la configuración del servicio.";
        }

        return response()->json([
            'success' => false,
            'message' => $message,
            'manual_review_available' => true,
        ], $httpStatus === 429 ? 503 : 502);
    }

    public function normalizarPlacaEcuatoriana(string $placaRaw): string
    {
        $placa = strtoupper(preg_replace('/[^A-Z0-9]/', '', trim($placaRaw)) ?? '');

        if (strlen($placa) >= 6) {
            $letras = strtr(substr($placa, 0, 3), [
                '0' => 'O',
                '1' => 'I',
                '8' => 'B',
                '5' => 'S',
                '2' => 'Z',
            ]);
            $numeros = strtr(substr($placa, 3), [
                'O' => '0',
                'D' => '0',
                'Q' => '0',
                'I' => '1',
                'L' => '1',
                'B' => '8',
                'S' => '5',
                'Z' => '2',
            ]);
            $placa = $letras.$numeros;
        }

        if (preg_match('/^([A-Z]{3})(\d{3})$/', $placa, $partes)) {
            $placa = $partes[1].'0'.$partes[2];
        }

        return $placa;
    }

    /**
     * Extrae el cantón o ciudad limpia desde el texto de institución de tránsito
     * (ej. "DTM-DIRECCIÓN DE TRÁNSITO TRANSPORTE Y MOVILIDAD DE AMBATO" -> "AMBATO").
     */
    public function normalizarLugarMatricula(string $valorRaw): string
    {
        // Eliminar números de folio/códigos impresos sobre el encabezado (ej. "MUNICIPALIDAD 13035098 DE AMBATO")
        $sinDigitos = preg_replace('/\d+/u', ' ', mb_strtoupper($valorRaw, 'UTF-8')) ?? '';
        $texto = trim(preg_replace('/\s+/u', ' ', $sinDigitos) ?? '');
        if ($texto === '') {
            return '';
        }

        $sinTildes = strtr($texto, [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U',
        ]);

        // 1. Detectar el último "... DE [CANTÓN/CIUDAD]" al final de nombres de entidades emisoras
        if (preg_match('/^.*(?:^|[\s\-])(?:DE|DEL)\s+(?:EL\s+|LA\s+)?(?:CANTON\s+|CIUDAD\s+DE\s+)?([A-ZÑ]{3,}(?:\s+[A-ZÑ]{2,}){0,2})\s*$/u', $sinTildes, $m)) {
            $candidato = trim($m[1]);
            $palabrasNoCiudad = ['TRANSITO', 'TRANSPORTE', 'MOVILIDAD', 'VEHICULOS', 'SEGURIDAD', 'ECUADOR', 'TRAMITES', 'MATRICULACION', 'REVISION', 'CONTROL', 'TRANSPORTE TERRESTRE'];
            if (! in_array($candidato, $palabrasNoCiudad, true)) {
                return $candidato;
            }
        }

        // 2. Mapeo directo de siglas / agencias conocidas si no tenían "DE [CIUDAD]" al final
        $siglasMapa = [
            '/\bAMT\b|AGENCIA\s+METROPOLITANA\s+DE\s+TRANSITO/u' => 'QUITO',
            '/\bATM\b|AUTORIDAD\s+DE\s+TRANSITO\s+MUNICIPAL/u' => 'GUAYAQUIL',
            '/\bEMOV\b/u' => 'CUENCA',
            '/\bMOVIDELNOR\b/u' => 'IBARRA',
        ];
        foreach ($siglasMapa as $patron => $ciudad) {
            if (preg_match($patron, $sinTildes) === 1) {
                return $ciudad;
            }
        }

        // 3. Limpiar prefijos tipo "MUNICIPALIDAD DE ...", "ALCALDIA DE ...", "GAD DE ...", "CANTON QUITO - PICHINCHA"
        $limpio = preg_replace(
            '/^(?:GOBIERNO\s+AUTONOMO\s+DESCENTRALIZADO\s+|MUNICIPALIDAD\s+(?:DE|DEL)\s+|ALCALDIA\s+(?:DE|DEL)\s+|GAD\s+(?:MUNICIPAL\s+)?(?:DE|DEL)\s+|CANTON\s+|CIUDAD\s+(?:DE\s+)?|PROVINCIA\s+(?:DE\s+)?)/u',
            '',
            $sinTildes,
        ) ?? $sinTildes;
        if (str_contains($limpio, '-')) {
            $partes = array_values(array_filter(array_map('trim', explode('-', $limpio))));
            if (count($partes) >= 2 && ! preg_match('/^(?:DTM|DTT|EPM|EPMM|GAD|ANT|AMT|ATM|CTE)$/u', $partes[0])) {
                $limpio = $partes[0];
            }
        }

        return trim($limpio);
    }
}

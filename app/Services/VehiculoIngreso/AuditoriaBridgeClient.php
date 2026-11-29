<?php

namespace App\Services\VehiculoIngreso;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class AuditoriaBridgeClient
{
    public function estaConfigurado(): bool
    {
        $url = trim((string) config('services.auditoria.remote_url', ''));
        $token = trim((string) config('services.auditoria.remote_token', ''));

        return $url !== '' && $token !== '';
    }

    public function ejecutarAuditoriaCompleta(string $placa, string $archivoTemp, string $cedula): int
    {
        return $this->enviarSolicitud('/auditoria', [
            'placa' => $placa,
            'cedula' => $cedula,
        ], $archivoTemp, max(30, (int) config('services.auditoria.timeout', 165)));
    }

    public function ejecutarConsultaAxis(string $placa, string $archivoTemp): int
    {
        return $this->enviarSolicitud('/axis', [
            'placa' => $placa,
        ], $archivoTemp, min(90, max(30, (int) config('services.auditoria.timeout', 165))));
    }

    /**
     * @param  array<string, string>  $payload
     */
    private function enviarSolicitud(string $ruta, array $payload, string $archivoTemp, int $timeout): int
    {
        $baseUrl = rtrim(trim((string) config('services.auditoria.remote_url', '')), '/');
        $token = trim((string) config('services.auditoria.remote_token', ''));

        if ($baseUrl === '' || $token === '') {
            return 1;
        }

        try {
            $response = Http::acceptJson()
                ->withToken($token)
                ->connectTimeout(10)
                ->timeout($timeout)
                ->post($baseUrl.$ruta, $payload);

            if (! $response->successful()) {
                Log::warning('Remote audit bridge returned an error response.', [
                    'endpoint' => $ruta,
                    'status' => $response->status(),
                ]);

                return 1;
            }

            $body = $response->body();
            $decoded = json_decode($body, true);

            if (! is_array($decoded)) {
                Log::warning('Remote audit bridge returned non-JSON response.', [
                    'endpoint' => $ruta,
                ]);

                return 1;
            }

            $escrito = file_put_contents($archivoTemp, $body);

            return $escrito === false ? 1 : 0;
        } catch (Throwable $exception) {
            Log::warning('Remote audit bridge request failed.', [
                'endpoint' => $ruta,
                'message' => $exception->getMessage(),
            ]);

            return 1;
        }
    }
}

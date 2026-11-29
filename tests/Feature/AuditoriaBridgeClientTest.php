<?php

namespace Tests\Feature;

use App\Services\VehiculoIngreso\AuditoriaBridgeClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuditoriaBridgeClientTest extends TestCase
{
    public function test_bridge_is_not_configured_when_url_or_token_missing(): void
    {
        config()->set('services.auditoria.remote_url', '');
        config()->set('services.auditoria.remote_token', '');

        $client = app(AuditoriaBridgeClient::class);

        $this->assertFalse($client->estaConfigurado());
    }

    public function test_bridge_executes_full_audit_and_writes_json_to_temp_file(): void
    {
        Http::preventStrayRequests();
        config()->set('services.auditoria.remote_url', 'https://puente.ejemplo.test');
        config()->set('services.auditoria.remote_token', 'token-secreto-test');

        Http::fake([
            'https://puente.ejemplo.test/auditoria' => Http::response([
                'axis' => ['placa' => 'PBA1234', 'marca' => 'KIA'],
                'sri' => ['ok' => true, 'vehiculo' => [], 'rubros' => []],
            ], 200),
        ]);

        $tempFile = storage_path('app/test_bridge_'.bin2hex(random_bytes(6)).'.json');

        try {
            $client = app(AuditoriaBridgeClient::class);
            $this->assertTrue($client->estaConfigurado());

            $exitCode = $client->ejecutarAuditoriaCompleta('PBA1234', $tempFile, '1712345678');

            $this->assertSame(0, $exitCode);
            $this->assertFileExists($tempFile);

            $decoded = json_decode((string) file_get_contents($tempFile), true);
            $this->assertSame('PBA1234', $decoded['axis']['placa'] ?? null);

            Http::assertSent(function ($request) {
                return $request->url() === 'https://puente.ejemplo.test/auditoria'
                    && $request->hasHeader('Authorization', 'Bearer token-secreto-test')
                    && $request['placa'] === 'PBA1234'
                    && $request['cedula'] === '1712345678';
            });
        } finally {
            if (file_exists($tempFile)) {
                @unlink($tempFile);
            }
        }
    }

    public function test_bridge_returns_non_zero_when_remote_fails(): void
    {
        Http::preventStrayRequests();
        config()->set('services.auditoria.remote_url', 'https://puente.ejemplo.test');
        config()->set('services.auditoria.remote_token', 'token-secreto-test');

        Http::fake([
            'https://puente.ejemplo.test/axis' => Http::response(['ok' => false, 'error' => 'Unauthorized'], 401),
        ]);

        $tempFile = storage_path('app/test_bridge_fail_'.bin2hex(random_bytes(6)).'.json');
        $exitCode = app(AuditoriaBridgeClient::class)->ejecutarConsultaAxis('PBA1234', $tempFile);

        $this->assertSame(1, $exitCode);
        $this->assertFileDoesNotExist($tempFile);
    }
}

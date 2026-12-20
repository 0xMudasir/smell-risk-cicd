<?php

declare(strict_types=1);

namespace SmellRisk\Api\Tests;

final class HealthTest extends ApiTestCase
{
    public function testReportsApiMlAndDatabase(): void
    {
        $response = $this->request('GET', '/api/health');
        $body = self::json($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ok', $body['status']);
        self::assertTrue($body['model_loaded']);
        self::assertSame('1.2.3', $body['version']);
        self::assertSame('php-api', $body['api']['service']);
        self::assertSame(['status' => 'ok', 'model_loaded' => true, 'version' => '1.2.3'], $body['ml']);
        self::assertSame('ok', $body['db']);
    }

    public function testIsDegradedWhenMlIsDown(): void
    {
        $this->ml->down = true;
        $response = $this->request('GET', '/api/health');
        $body = self::json($response);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('degraded', $body['status']);
        self::assertFalse($body['model_loaded']);
        self::assertSame('unreachable', $body['ml']['status']);
        self::assertSame('ok', $body['db']);
    }

    public function testReportsDatabaseFailure(): void
    {
        $this->app = $this->createApp(dbPath: '/no/such/folder/history.sqlite');
        $body = self::json($this->request('GET', '/api/health'));

        self::assertSame('degraded', $body['status']);
        self::assertSame('error', $body['db']);
    }
}

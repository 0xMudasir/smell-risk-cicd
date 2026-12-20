<?php

declare(strict_types=1);

namespace SmellRisk\Api\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use SmellRisk\Api\Config;
use SmellRisk\Api\Service\HttpMlClient;
use SmellRisk\Api\Service\Logger;
use SmellRisk\Api\Service\MlUnavailableException;
use SmellRisk\Api\Service\SchemaCache;

final class HttpBasicsTest extends ApiTestCase
{
    public function testReusesAPlainRequestIdAndForwardsIt(): void
    {
        $response = $this->request(
            'POST',
            '/api/predict',
            json_encode(self::VALID, JSON_THROW_ON_ERROR),
            ['X-Request-Id' => 'demo-42'],
        );

        self::assertSame('demo-42', $response->getHeaderLine('X-Request-Id'));
        self::assertSame('demo-42', $this->ml->lastRequestId);
    }

    public function testReplacesAnUnsafeRequestId(): void
    {
        $response = $this->request('GET', '/api/health', headers: ['X-Request-Id' => '<script> "x"']);

        self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $response->getHeaderLine('X-Request-Id'));
    }

    public function testLogsOneJsonLinePerRequest(): void
    {
        $this->request('GET', '/api/stats', headers: ['X-Request-Id' => 'log-1']);
        $lines = explode("\n", trim($this->logText()));
        $entry = json_decode($lines[0], true);

        self::assertCount(1, $lines);
        self::assertSame(
            ['log-1', 'GET', '/api/stats', 200],
            [$entry['request_id'], $entry['method'], $entry['path'], $entry['status']],
        );
    }

    public function testUnknownRouteAndWrongMethodGiveJson(): void
    {
        $unknown = $this->request('GET', '/api/nope');
        $wrongMethod = $this->request('GET', '/api/predict');

        self::assertSame([404, ['error' => 'not_found']], [$unknown->getStatusCode(), self::json($unknown)]);
        self::assertSame(405, $wrongMethod->getStatusCode());
        self::assertSame('POST', $wrongMethod->getHeaderLine('Allow'));
    }

    public function testErrorDetailIsHiddenInProduction(): void
    {
        $this->ml->down = true;
        $development = self::json($this->request('GET', '/api/model-info'));
        $this->app = $this->createApp('production');
        $production = self::json($this->request('GET', '/api/model-info'));

        self::assertArrayHasKey('detail', $development);
        self::assertSame(['error' => 'ml_unavailable'], $production);
    }

    public function testSchemaIsCachedUntilItExpires(): void
    {
        $path = sys_get_temp_dir() . '/schema-' . bin2hex(random_bytes(4)) . '.json';
        $cache = new SchemaCache($this->ml, new Logger('error'), $path);
        try {
            $cache->features();
            self::assertSame(FakeMlClient::FEATURES, $cache->features());
            self::assertSame(1, $this->ml->calls['schema']);

            touch($path, time() - SchemaCache::TTL_SECONDS);
            clearstatcache();
            $cache->features();
            self::assertSame(2, $this->ml->calls['schema']);
        } finally {
            unlink($path);
        }
    }

    public function testHttpClientTurnsFailuresIntoMlUnavailable(): void
    {
        $handler = new MockHandler([
            new Response(400, body: '{"error":"validation_error"}'),
            new Response(500),
            new ConnectException('timed out', new Request('GET', '/api/health')),
        ]);
        $client = new HttpMlClient(new Client(['handler' => HandlerStack::create($handler)]), 30.0);

        self::assertSame(400, $client->health()->status);
        foreach (['server error', 'timeout'] as $case) {
            try {
                $client->health();
                self::fail("Expected an exception for: {$case}");
            } catch (MlUnavailableException) {
                continue;
            }
        }
    }

    public function testConfigReadsTheEnvironmentAndFallsBackToDefaults(): void
    {
        $config = Config::fromEnv([
            'ML_SERVICE_URL' => 'http://localhost:5001/',
            'CORS_ORIGINS' => 'http://a.test, http://b.test,',
            'ML_TIMEOUT_SECONDS' => 'soon',
            'APP_ENV' => '',
        ]);

        self::assertSame('http://localhost:5001', $config->mlServiceUrl);
        self::assertSame(['http://a.test', 'http://b.test'], $config->corsOrigins);
        self::assertSame(5.0, $config->mlTimeoutSeconds);
        self::assertSame('development', $config->appEnv);
        self::assertSame('/data/schema-cache.json', $config->schemaCachePath());
    }
}

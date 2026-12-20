<?php

declare(strict_types=1);

namespace SmellRisk\Api\Tests;

final class CorsTest extends ApiTestCase
{
    private const string ALLOW_ORIGIN = 'Access-Control-Allow-Origin';

    public function testAllowedOriginGetsHeaders(): void
    {
        $response = $this->request('GET', '/api/health', headers: ['Origin' => 'http://localhost:4200']);

        self::assertSame('http://localhost:4200', $response->getHeaderLine(self::ALLOW_ORIGIN));
        self::assertSame('Origin', $response->getHeaderLine('Vary'));
    }

    public function testDisallowedOriginGetsNoHeaders(): void
    {
        $response = $this->request('GET', '/api/health', headers: ['Origin' => 'http://evil.example']);

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->hasHeader(self::ALLOW_ORIGIN));
        self::assertSame('Origin', $response->getHeaderLine('Vary'));
    }

    public function testPreflightFromAllowedOrigin(): void
    {
        $response = $this->request('OPTIONS', '/api/predict', headers: [
            'Origin' => 'http://localhost:4200',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'content-type',
        ]);

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame('http://localhost:4200', $response->getHeaderLine(self::ALLOW_ORIGIN));
        self::assertSame('GET, POST, OPTIONS', $response->getHeaderLine('Access-Control-Allow-Methods'));
        self::assertSame('Content-Type, X-Request-Id', $response->getHeaderLine('Access-Control-Allow-Headers'));
    }

    public function testPreflightFromDisallowedOrigin(): void
    {
        $response = $this->request('OPTIONS', '/api/predict', headers: ['Origin' => 'http://evil.example']);

        self::assertSame(204, $response->getStatusCode());
        self::assertFalse($response->hasHeader(self::ALLOW_ORIGIN));
    }

    public function testErrorResponsesCarryCorsHeaders(): void
    {
        $this->ml->down = true;
        $response = $this->request('GET', '/api/model-info', headers: ['Origin' => 'http://localhost:4200']);

        self::assertSame(502, $response->getStatusCode());
        self::assertSame('http://localhost:4200', $response->getHeaderLine(self::ALLOW_ORIGIN));
    }
}

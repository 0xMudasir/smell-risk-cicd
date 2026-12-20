<?php

declare(strict_types=1);

namespace SmellRisk\Api\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use SmellRisk\Api\AppFactory;
use SmellRisk\Api\Config;
use SmellRisk\Api\Service\HistoryRepository;
use SmellRisk\Api\Service\Logger;

/**
 * Runs requests through the real application with a fake ML service and an in-memory database.
 */
abstract class ApiTestCase extends TestCase
{
    protected const array VALID = ['Logical Lines' => 40, 'Volume' => 14.5];

    protected FakeMlClient $ml;

    protected App $app;

    /** @var resource */
    protected $log;

    protected function setUp(): void
    {
        $this->ml = new FakeMlClient();
        $this->log = fopen('php://memory', 'w+b');
        $this->app = $this->createApp();
    }

    protected function createApp(string $appEnv = 'development', string $dbPath = ':memory:'): App
    {
        return AppFactory::create(
            new Config(corsOrigins: ['http://localhost:4200'], appEnv: $appEnv, historyDbPath: $dbPath),
            $this->ml,
            new HistoryRepository($dbPath),
            new Logger('info', $this->log),
        );
    }

    /**
     * @param array<string, string> $headers
     */
    protected function request(
        string $method,
        string $path,
        ?string $body = null,
        array $headers = [],
    ): ResponseInterface {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        if ($body !== null) {
            $request->getBody()->write($body);
            $request->getBody()->rewind();
        }
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->handle($request);
    }

    protected function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->app->handle($request);
    }

    /**
     * @param array<string, mixed> $metrics
     */
    protected function predict(array $metrics): ResponseInterface
    {
        return $this->request('POST', '/api/predict', json_encode(['metrics' => $metrics], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    protected static function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    protected function logText(): string
    {
        rewind($this->log);

        return (string) stream_get_contents($this->log);
    }
}

<?php

declare(strict_types=1);

namespace SmellRisk\Api\Controller;

use PDOException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SmellRisk\Api\AppFactory;
use SmellRisk\Api\Json;
use SmellRisk\Api\Service\HistoryRepository;
use SmellRisk\Api\Service\Logger;
use SmellRisk\Api\Service\MlClient;
use SmellRisk\Api\Service\MlUnavailableException;

/**
 * Reports the API, the ML service and the database in one answer. The top-level fields
 * have the same names as in the ML service, which the dashboard already reads.
 */
final readonly class HealthController
{
    public function __construct(
        private MlClient $ml,
        private HistoryRepository $history,
        private Logger $logger,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $ml = $this->mlStatus();
        $db = $this->databaseStatus();

        return Json::write($response, [
            'status' => $ml['model_loaded'] && $db === 'ok' ? 'ok' : 'degraded',
            'model_loaded' => $ml['model_loaded'],
            'version' => $ml['version'],
            'api' => ['service' => 'php-api', 'version' => AppFactory::VERSION, 'php' => PHP_VERSION],
            'ml' => $ml,
            'db' => $db,
        ], $ml['model_loaded'] ? 200 : 503);
    }

    /**
     * @return array{status: string, model_loaded: bool, version: string|null}
     */
    private function mlStatus(): array
    {
        try {
            $body = $this->ml->health()->json();
        } catch (MlUnavailableException $e) {
            $this->logger->warning('ml_unavailable', ['detail' => $e->getMessage()]);

            return ['status' => 'unreachable', 'model_loaded' => false, 'version' => null];
        }

        return [
            'status' => (string) ($body['status'] ?? 'unknown'),
            'model_loaded' => ($body['model_loaded'] ?? false) === true,
            'version' => $body['version'] ?? null,
        ];
    }

    private function databaseStatus(): string
    {
        try {
            $this->history->ping();
        } catch (PDOException $e) {
            $this->logger->error('database_unavailable', ['detail' => $e->getMessage()]);

            return 'error';
        }

        return 'ok';
    }
}

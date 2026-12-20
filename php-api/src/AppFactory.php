<?php

declare(strict_types=1);

namespace SmellRisk\Api;

use GuzzleHttp\Client;
use Slim\App;
use Slim\Psr7\Factory\ResponseFactory;
use SmellRisk\Api\Controller\HealthController;
use SmellRisk\Api\Controller\HistoryController;
use SmellRisk\Api\Controller\ModelController;
use SmellRisk\Api\Controller\PredictController;
use SmellRisk\Api\Middleware\CorsMiddleware;
use SmellRisk\Api\Middleware\JsonErrorMiddleware;
use SmellRisk\Api\Middleware\RequestIdMiddleware;
use SmellRisk\Api\Service\HistoryRepository;
use SmellRisk\Api\Service\HttpMlClient;
use SmellRisk\Api\Service\InputValidator;
use SmellRisk\Api\Service\Logger;
use SmellRisk\Api\Service\MlClient;
use SmellRisk\Api\Service\SchemaCache;

/**
 * Builds the Slim application. Tests pass in fakes; index.php passes only the config.
 */
final class AppFactory
{
    public const string VERSION = '1.0.0';

    /** A batch call may take this many times ML_TIMEOUT_SECONDS. */
    private const int BATCH_TIMEOUT_FACTOR = 6;

    public static function create(
        Config $config,
        ?MlClient $ml = null,
        ?HistoryRepository $history = null,
        ?Logger $logger = null,
    ): App {
        $ml ??= new HttpMlClient(new Client([
            'base_uri' => $config->mlServiceUrl,
            'timeout' => $config->mlTimeoutSeconds,
            'connect_timeout' => min(2.0, $config->mlTimeoutSeconds),
        ]), $config->mlTimeoutSeconds * self::BATCH_TIMEOUT_FACTOR);
        $history ??= new HistoryRepository($config->historyDbPath);
        $logger ??= new Logger($config->logLevel);
        $schema = new SchemaCache($ml, $logger, $config->schemaCachePath());

        $health = new HealthController($ml, $history, $logger);
        $model = new ModelController($ml, $schema);
        $predict = new PredictController($ml, $schema, new InputValidator(), $history, $logger);
        $past = new HistoryController($history);

        $responses = new ResponseFactory();
        $app = new App($responses);
        $app->get('/api/health', $health->show(...));
        $app->get('/api/model-info', $model->info(...));
        $app->get('/api/schema', $model->schema(...));
        $app->post('/api/predict', $predict->single(...));
        $app->post('/api/predict/batch', $predict->batch(...));
        $app->get('/api/history', $past->latest(...));
        $app->get('/api/stats', $past->stats(...));

        // Slim runs the last added middleware first: request id, then CORS, then errors, then
        // routing. Error responses therefore carry the CORS and X-Request-Id headers too.
        $app->addRoutingMiddleware();
        $app->add(new JsonErrorMiddleware($responses, $logger, !$config->isProduction()));
        $app->add(new CorsMiddleware($config->corsOrigins, $responses));
        $app->add(new RequestIdMiddleware($logger));

        return $app;
    }
}

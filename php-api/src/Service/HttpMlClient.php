<?php

declare(strict_types=1);

namespace SmellRisk\Api\Service;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\StreamInterface;

/**
 * Calls the ML service over HTTP. Base URL and timeouts are set on the injected client.
 */
final readonly class HttpMlClient implements MlClient
{
    /**
     * @param float $batchTimeoutSeconds a batch scores up to 5,000 rows, so it may take longer
     */
    public function __construct(
        private ClientInterface $http,
        private float $batchTimeoutSeconds,
    ) {
    }

    public function health(): MlResponse
    {
        return $this->send('GET', '/api/health');
    }

    public function modelInfo(): MlResponse
    {
        return $this->send('GET', '/api/model-info');
    }

    public function schema(): MlResponse
    {
        return $this->send('GET', '/api/schema');
    }

    public function predict(array $metrics, string $requestId): MlResponse
    {
        return $this->send('POST', '/api/predict', [
            'json' => ['metrics' => $metrics],
            'headers' => ['X-Request-Id' => $requestId],
        ]);
    }

    public function predictBatch(StreamInterface $csv, string $filename, string $requestId): MlResponse
    {
        return $this->send('POST', '/api/predict/batch', [
            'multipart' => [['name' => 'file', 'contents' => $csv, 'filename' => $filename]],
            'timeout' => $this->batchTimeoutSeconds,
            'headers' => ['X-Request-Id' => $requestId],
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function send(string $method, string $path, array $options = []): MlResponse
    {
        try {
            // http_errors is off so 4xx answers (validation errors) can be passed on.
            $response = $this->http->request($method, $path, $options + ['http_errors' => false]);
        } catch (GuzzleException $e) {
            throw new MlUnavailableException("{$method} {$path} failed: {$e->getMessage()}", previous: $e);
        }
        if ($response->getStatusCode() >= 500) {
            throw new MlUnavailableException("{$method} {$path} answered {$response->getStatusCode()}");
        }

        return new MlResponse($response->getStatusCode(), (string) $response->getBody());
    }
}

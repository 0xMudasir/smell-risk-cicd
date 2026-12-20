<?php

declare(strict_types=1);

namespace SmellRisk\Api\Tests;

use Psr\Http\Message\StreamInterface;
use SmellRisk\Api\Service\MlClient;
use SmellRisk\Api\Service\MlResponse;
use SmellRisk\Api\Service\MlUnavailableException;

/**
 * Stands in for the Python service: two features, fixed answers, and a switch to take it down.
 */
final class FakeMlClient implements MlClient
{
    public const array FEATURES = ['Logical Lines', 'Volume'];

    public bool $down = false;

    /** @var array<string, int> calls per method */
    public array $calls = [];

    /** @var array<string, float> metrics of the last predict call */
    public array $lastMetrics = [];

    public string $lastRequestId = '';

    public ?MlResponse $predictResponse = null;

    public function health(): MlResponse
    {
        return $this->answer('health', ['status' => 'ok', 'model_loaded' => true, 'version' => '1.2.3']);
    }

    public function modelInfo(): MlResponse
    {
        return $this->answer('modelInfo', ['model' => ['name' => 'XGBoost', 'version' => '1.2.3']]);
    }

    public function schema(): MlResponse
    {
        return $this->answer('schema', ['order' => self::FEATURES, 'features' => []]);
    }

    public function predict(array $metrics, string $requestId): MlResponse
    {
        $this->lastMetrics = $metrics;
        $this->lastRequestId = $requestId;
        $default = $this->answer('predict', self::prediction(0.81, 'critical'));

        return $this->predictResponse ?? $default;
    }

    public function predictBatch(StreamInterface $csv, string $filename, string $requestId): MlResponse
    {
        return $this->answer('predictBatch', ['count' => 3, 'results' => [
            self::prediction(0.81, 'critical'),
            self::prediction(0.2, 'low'),
            self::prediction(0.1, 'low'),
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function prediction(float $probability, string $tier): array
    {
        return [
            'probability' => $probability,
            'label' => $probability >= 0.5 ? 1 : 0,
            'risk_tier' => $tier,
            'threshold_flags' => [],
            'top_contributors' => [['metric' => 'Volume', 'value' => 14.0, 'impact' => 0.2]],
            'model' => ['name' => 'XGBoost', 'version' => '1.2.3'],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function answer(string $method, array $body): MlResponse
    {
        $this->calls[$method] = ($this->calls[$method] ?? 0) + 1;
        if ($this->down) {
            throw new MlUnavailableException('connection refused');
        }

        return new MlResponse(200, json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }
}

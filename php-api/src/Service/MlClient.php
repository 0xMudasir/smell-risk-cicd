<?php

declare(strict_types=1);

namespace SmellRisk\Api\Service;

use Psr\Http\Message\StreamInterface;

/**
 * The internal Python ML service. Every method throws MlUnavailableException when the
 * service cannot be reached, times out, or answers with a server error.
 */
interface MlClient
{
    public function health(): MlResponse;

    public function modelInfo(): MlResponse;

    public function schema(): MlResponse;

    /**
     * @param array<string, float> $metrics
     */
    public function predict(array $metrics, string $requestId): MlResponse;

    public function predictBatch(StreamInterface $csv, string $filename, string $requestId): MlResponse;
}

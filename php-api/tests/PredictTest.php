<?php

declare(strict_types=1);

namespace SmellRisk\Api\Tests;

use SmellRisk\Api\Service\MlResponse;

final class PredictTest extends ApiTestCase
{
    public function testReturnsThePredictionAndSavesIt(): void
    {
        $response = $this->predict(self::VALID);
        $body = self::json($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(0.81, $body['probability']);
        self::assertSame('critical', $body['risk_tier']);
        self::assertArrayNotHasKey('ignored', $body);
        self::assertSame($response->getHeaderLine('X-Request-Id'), $body['request_id']);
        self::assertStringContainsString('"value":14.0', (string) $response->getBody());
        self::assertSame(['Logical Lines' => 40.0, 'Volume' => 14.5], $this->ml->lastMetrics);

        $history = self::json($this->request('GET', '/api/history'));
        self::assertSame(1, $history['count']);
        self::assertSame($body['request_id'], $history['items'][0]['request_id']);
        self::assertSame(
            ['single', 1, 0.81, 1, 'critical', '1.2.3'],
            array_map(
                static fn(string $key): mixed => $history['items'][0][$key],
                ['kind', 'rows', 'probability', 'label', 'risk_tier', 'model_version'],
            ),
        );
    }

    public function testAcceptsABareMetricsObject(): void
    {
        $response = $this->request('POST', '/api/predict', json_encode(self::VALID, JSON_THROW_ON_ERROR));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testReturnsFieldErrorsWithoutCallingTheModel(): void
    {
        $response = $this->predict(['Logical Lines' => -3]);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([
            'error' => 'validation_error',
            'fields' => ['Logical Lines' => 'must be a non-negative number', 'Volume' => 'required'],
        ], self::json($response));
        self::assertArrayNotHasKey('predict', $this->ml->calls);
    }

    public function testListsIgnoredKeys(): void
    {
        self::assertSame(['Extra'], self::json($this->predict(self::VALID + ['Extra' => 1]))['ignored']);
    }

    public function testInvalidJsonGives400(): void
    {
        foreach (['{"metrics": ', ''] as $body) {
            $response = $this->request('POST', '/api/predict', $body);

            self::assertSame(400, $response->getStatusCode());
            self::assertSame(['error' => 'invalid_json'], self::json($response));
        }
    }

    public function testMlDownGives502AndSavesNothing(): void
    {
        $this->ml->down = true;
        $response = $this->predict(self::VALID);

        self::assertSame(502, $response->getStatusCode());
        self::assertSame('ml_unavailable', self::json($response)['error']);
        self::assertSame(0, self::json($this->request('GET', '/api/history'))['count']);
    }

    public function testPassesOnAClientErrorFromTheMlService(): void
    {
        $this->ml->predictResponse = new MlResponse(400, '{"error":"validation_error","fields":{"Volume":"x"}}');
        $response = $this->predict(self::VALID);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['Volume' => 'x'], self::json($response)['fields']);
        self::assertSame(0, self::json($this->request('GET', '/api/history'))['count']);
    }

    public function testStillAnswersWhenTheHistoryCannotBeSaved(): void
    {
        $this->app = $this->createApp(dbPath: '/no/such/folder/history.sqlite');
        $response = $this->predict(self::VALID);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('history_not_saved', $this->logText());
    }
}

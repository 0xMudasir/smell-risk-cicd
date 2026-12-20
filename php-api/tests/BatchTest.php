<?php

declare(strict_types=1);

namespace SmellRisk\Api\Tests;

use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use SmellRisk\Api\Controller\PredictController;

final class BatchTest extends ApiTestCase
{
    private function upload(string $name, int $size, int $error = UPLOAD_ERR_OK): ResponseInterface
    {
        $file = new UploadedFile((new StreamFactory())->createStream('a,b'), $name, 'text/csv', $size, $error);

        return $this->handle(
            (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/predict/batch')
                ->withUploadedFiles(['file' => $file])
        );
    }

    public function testSavesOneSummaryRowAndCountsTiers(): void
    {
        $response = $this->upload('rows.CSV', PredictController::MAX_UPLOAD_BYTES);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(3, self::json($response)['count']);

        $item = self::json($this->request('GET', '/api/history'))['items'][0];
        self::assertSame(['batch', 3, null], [$item['kind'], $item['rows'], $item['risk_tier']]);
        self::assertSame(
            ['total' => 3, 'by_risk_tier' => ['low' => 2, 'elevated' => 0, 'critical' => 1]],
            self::json($this->request('GET', '/api/stats')),
        );
    }

    public function testFileOver5MbGives413(): void
    {
        $response = $this->upload('rows.csv', PredictController::MAX_UPLOAD_BYTES + 1);

        self::assertSame(413, $response->getStatusCode());
        self::assertSame('file_too_large', self::json($response)['error']);
        self::assertSame(413, $this->upload('rows.csv', 0, UPLOAD_ERR_INI_SIZE)->getStatusCode());
        self::assertArrayNotHasKey('predictBatch', $this->ml->calls);
    }

    public function testFormDroppedByPhpForItsSizeGives413(): void
    {
        $response = $this->request('POST', '/api/predict/batch', headers: ['Content-Length' => '9000000']);

        self::assertSame(413, $response->getStatusCode());
    }

    public function testMissingOrWrongFileGives400(): void
    {
        $missing = $this->request('POST', '/api/predict/batch');
        $wrongType = $this->upload('rows.txt', 10);

        self::assertSame(400, $missing->getStatusCode());
        self::assertArrayHasKey('file', self::json($missing)['fields']);
        self::assertSame(400, $wrongType->getStatusCode());
        self::assertSame(['file' => 'must be a .csv file'], self::json($wrongType)['fields']);
    }
}

<?php

declare(strict_types=1);

namespace SmellRisk\Api\Controller;

use PDOException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use SmellRisk\Api\Json;
use SmellRisk\Api\Middleware\RequestIdMiddleware;
use SmellRisk\Api\Service\HistoryRepository;
use SmellRisk\Api\Service\InputValidator;
use SmellRisk\Api\Service\Logger;
use SmellRisk\Api\Service\MlClient;
use SmellRisk\Api\Service\SchemaCache;

/**
 * Validates prediction input, forwards it to the ML service, and records the result.
 */
final readonly class PredictController
{
    public const int MAX_UPLOAD_BYTES = 5 * 1024 * 1024;

    public function __construct(
        private MlClient $ml,
        private SchemaCache $schema,
        private InputValidator $validator,
        private HistoryRepository $history,
        private Logger $logger,
    ) {
    }

    public function single(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $body = json_decode((string) $request->getBody(), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return Json::write($response, ['error' => 'invalid_json'], 400);
        }
        // Accept {"metrics": {...}} or a bare {feature: value} object, as the ML service does.
        $metrics = is_array($body) && array_key_exists('metrics', $body) ? $body['metrics'] : $body;

        $input = $this->validator->validate($metrics, $this->schema->features());
        if ($input->errors !== []) {
            return Json::validationError($response, $input->errors);
        }

        $requestId = $request->getAttribute(RequestIdMiddleware::ATTRIBUTE);
        $ml = $this->ml->predict($input->values, $requestId);
        if (!$ml->isOk()) {
            return Json::raw($response, $ml->body, $ml->status);
        }

        $result = $ml->json();
        $this->record($requestId, fn() => $this->history->addSingle(
            (float) $result['probability'],
            (int) $result['label'],
            (string) $result['risk_tier'],
            $result['model']['version'] ?? null,
            $requestId,
        ));
        if ($input->ignored !== []) {
            $result['ignored'] = $input->ignored;
        }

        return Json::write($response, $result + ['request_id' => $requestId]);
    }

    public function batch(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $file = $request->getUploadedFiles()['file'] ?? null;
        $error = $file instanceof UploadedFileInterface ? $file->getError() : UPLOAD_ERR_NO_FILE;

        if ($this->isTooLarge($request, $file, $error)) {
            return Json::write(
                $response,
                ['error' => 'file_too_large', 'max_bytes' => self::MAX_UPLOAD_BYTES],
                413,
            );
        }
        if ($error !== UPLOAD_ERR_OK) {
            return Json::validationError(
                $response,
                ['file' => "a CSV file is required (multipart field 'file')"],
            );
        }
        $filename = basename((string) $file->getClientFilename());
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'csv') {
            return Json::validationError($response, ['file' => 'must be a .csv file']);
        }

        $requestId = $request->getAttribute(RequestIdMiddleware::ATTRIBUTE);
        $ml = $this->ml->predictBatch($file->getStream(), $filename, $requestId);
        if ($ml->isOk()) {
            $result = $ml->json();
            $this->record($requestId, fn() => $this->history->addBatch(
                (int) $result['count'],
                array_count_values(array_column($result['results'], 'risk_tier')),
                $result['results'][0]['model']['version'] ?? null,
                $requestId,
            ));
        }

        return Json::raw($response, $ml->body, $ml->status);
    }

    private function isTooLarge(ServerRequestInterface $request, mixed $file, int $error): bool
    {
        return match ($error) {
            UPLOAD_ERR_OK => $file->getSize() > self::MAX_UPLOAD_BYTES,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => true,
            // PHP drops the whole form when it is over post_max_size, so check the declared length.
            UPLOAD_ERR_NO_FILE => (int) $request->getHeaderLine('Content-Length') > self::MAX_UPLOAD_BYTES,
            default => false,
        };
    }

    /**
     * A history failure must not cost the user their prediction. It is logged, and /api/health
     * reports the database as failing.
     *
     * @param callable(): void $write
     */
    private function record(string $requestId, callable $write): void
    {
        try {
            $write();
        } catch (PDOException $e) {
            $this->logger->error('history_not_saved', ['request_id' => $requestId, 'detail' => $e->getMessage()]);
        }
    }
}

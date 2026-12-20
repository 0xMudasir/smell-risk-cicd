<?php

declare(strict_types=1);

namespace SmellRisk\Api\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SmellRisk\Api\Json;
use SmellRisk\Api\Service\HistoryRepository;

final readonly class HistoryController
{
    private const int DEFAULT_LIMIT = 20;
    private const int MAX_LIMIT = 100;

    public function __construct(private HistoryRepository $history)
    {
    }

    public function latest(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $limit = filter_var(
            $request->getQueryParams()['limit'] ?? self::DEFAULT_LIMIT,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => self::MAX_LIMIT]],
        );
        if ($limit === false) {
            return Json::validationError(
                $response,
                ['limit' => 'must be a whole number from 1 to ' . self::MAX_LIMIT],
            );
        }
        $items = $this->history->latest($limit);

        return Json::write($response, ['count' => count($items), 'items' => $items]);
    }

    public function stats(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return Json::write($response, $this->history->stats());
    }
}

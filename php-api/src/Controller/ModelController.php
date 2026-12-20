<?php

declare(strict_types=1);

namespace SmellRisk\Api\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SmellRisk\Api\Json;
use SmellRisk\Api\Service\MlClient;
use SmellRisk\Api\Service\SchemaCache;

final readonly class ModelController
{
    public function __construct(
        private MlClient $ml,
        private SchemaCache $schema,
    ) {
    }

    public function info(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $ml = $this->ml->modelInfo();

        return Json::raw($response, $ml->body, $ml->status);
    }

    public function schema(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return Json::raw($response, $this->schema->json());
    }
}

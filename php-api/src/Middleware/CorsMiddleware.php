<?php

declare(strict_types=1);

namespace SmellRisk\Api\Middleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Lets browsers on the configured origins call the API, and answers preflight requests.
 * Other origins get no CORS headers, so the browser blocks them.
 */
final readonly class CorsMiddleware implements MiddlewareInterface
{
    /**
     * @param list<string> $allowedOrigins
     */
    public function __construct(
        private array $allowedOrigins,
        private ResponseFactoryInterface $responses,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $request->getMethod() === 'OPTIONS'
            ? $this->responses->createResponse(204)
            : $handler->handle($request);

        // The answer depends on the origin, so shared caches must keep them apart.
        $response = $response->withAddedHeader('Vary', 'Origin');

        $origin = $request->getHeaderLine('Origin');
        if (!in_array($origin, $this->allowedOrigins, true)) {
            return $response;
        }

        return $response
            ->withHeader('Access-Control-Allow-Origin', $origin)
            ->withHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
            ->withHeader('Access-Control-Allow-Headers', 'Content-Type, X-Request-Id')
            ->withHeader('Access-Control-Expose-Headers', 'X-Request-Id')
            ->withHeader('Access-Control-Max-Age', '600');
    }
}

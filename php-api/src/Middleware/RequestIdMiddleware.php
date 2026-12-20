<?php

declare(strict_types=1);

namespace SmellRisk\Api\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SmellRisk\Api\Service\Logger;

/**
 * Gives every request an id, returns it in X-Request-Id, and logs one line per request.
 */
final readonly class RequestIdMiddleware implements MiddlewareInterface
{
    public const string HEADER = 'X-Request-Id';
    public const string ATTRIBUTE = 'request_id';

    public function __construct(private Logger $logger)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $start = hrtime(true);
        $id = $request->getHeaderLine(self::HEADER);
        // Accept only plain ids: the value is logged, stored and sent back.
        if (preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $id) !== 1) {
            $id = bin2hex(random_bytes(8));
        }

        $response = $handler->handle($request->withAttribute(self::ATTRIBUTE, $id));

        $this->logger->info('request', [
            'request_id' => $id,
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath(),
            'status' => $response->getStatusCode(),
            'duration_ms' => round((hrtime(true) - $start) / 1e6, 1),
        ]);

        return $response->withHeader(self::HEADER, $id);
    }
}

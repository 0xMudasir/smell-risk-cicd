<?php

declare(strict_types=1);

namespace SmellRisk\Api\Middleware;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use SmellRisk\Api\Json;
use SmellRisk\Api\Service\Logger;
use SmellRisk\Api\Service\MlUnavailableException;
use Throwable;

/**
 * Turns every exception into a JSON error. Details reach the client only in development;
 * the log always has them.
 */
final readonly class JsonErrorMiddleware implements MiddlewareInterface
{
    public function __construct(
        private ResponseFactoryInterface $responses,
        private Logger $logger,
        private bool $showDetails,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (HttpNotFoundException) {
            return Json::write($this->responses->createResponse(), ['error' => 'not_found'], 404);
        } catch (HttpMethodNotAllowedException $e) {
            return Json::write($this->responses->createResponse(), ['error' => 'method_not_allowed'], 405)
                ->withHeader('Allow', implode(', ', $e->getAllowedMethods()));
        } catch (MlUnavailableException $e) {
            return $this->failure($request, $e, 'ml_unavailable', 502);
        } catch (Throwable $e) {
            return $this->failure($request, $e, 'internal_error', 500);
        }
    }

    private function failure(
        ServerRequestInterface $request,
        Throwable $e,
        string $code,
        int $status,
    ): ResponseInterface {
        $this->logger->error($code, [
            'request_id' => $request->getAttribute(RequestIdMiddleware::ATTRIBUTE),
            'exception' => $e::class,
            'detail' => $e->getMessage(),
            'at' => $e->getFile() . ':' . $e->getLine(),
        ]);
        $body = ['error' => $code] + ($this->showDetails ? ['detail' => $e->getMessage()] : []);

        return Json::write($this->responses->createResponse(), $body, $status);
    }
}

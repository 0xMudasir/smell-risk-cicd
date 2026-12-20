<?php

declare(strict_types=1);

namespace SmellRisk\Api;

use Psr\Http\Message\ResponseInterface;

/**
 * Writes JSON responses.
 */
final class Json
{
    public static function write(ResponseInterface $response, mixed $data, int $status = 200): ResponseInterface
    {
        // JSON_PRESERVE_ZERO_FRACTION keeps 14.0 as 14.0, as the ML service sends it.
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

        return self::raw($response, json_encode($data, $flags), $status);
    }

    public static function raw(ResponseInterface $response, string $json, int $status = 200): ResponseInterface
    {
        $response->getBody()->write($json);

        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    }

    /**
     * @param array<string, string> $fields
     */
    public static function validationError(ResponseInterface $response, array $fields): ResponseInterface
    {
        return self::write($response, ['error' => 'validation_error', 'fields' => $fields], 400);
    }
}

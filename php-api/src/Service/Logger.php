<?php

declare(strict_types=1);

namespace SmellRisk\Api\Service;

/**
 * Writes one JSON object per line to a stream (stderr by default, so `docker logs` shows it).
 */
final class Logger
{
    private const array LEVELS = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3];

    /** @var resource */
    private $stream;

    /**
     * @param resource|null $stream
     */
    public function __construct(private readonly string $minimumLevel = 'info', $stream = null)
    {
        $this->stream = $stream ?? fopen('php://stderr', 'wb');
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->write('info', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->write('warning', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function write(string $level, string $message, array $context): void
    {
        // An unknown LOG_LEVEL falls back to info.
        if (self::LEVELS[$level] < (self::LEVELS[$this->minimumLevel] ?? self::LEVELS['info'])) {
            return;
        }
        $line = json_encode(
            ['time' => gmdate('Y-m-d\TH:i:s\Z'), 'level' => $level, 'message' => $message] + $context,
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );
        fwrite($this->stream, $line . "\n");
    }
}

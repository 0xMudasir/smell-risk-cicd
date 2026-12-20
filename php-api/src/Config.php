<?php

declare(strict_types=1);

namespace SmellRisk\Api;

/**
 * Settings from environment variables. Names and defaults match .env.example.
 */
final readonly class Config
{
    /**
     * @param list<string> $corsOrigins
     */
    public function __construct(
        public string $mlServiceUrl = 'http://ml:5000',
        public array $corsOrigins = ['http://localhost:4200', 'https://0xmudasir.github.io'],
        public string $appEnv = 'development',
        public string $logLevel = 'info',
        public string $historyDbPath = '/data/history.sqlite',
        public float $mlTimeoutSeconds = 5.0,
    ) {
    }

    /**
     * @param array<string, string> $env
     */
    public static function fromEnv(array $env): self
    {
        $default = new self();
        // An empty value counts as "not set", which is how Compose passes blank variables.
        $get = static fn(string $name): ?string => ($env[$name] ?? '') === '' ? null : trim($env[$name]);

        $origins = $get('CORS_ORIGINS');
        $timeout = (float) ($get('ML_TIMEOUT_SECONDS') ?? 0);

        return new self(
            mlServiceUrl: rtrim($get('ML_SERVICE_URL') ?? $default->mlServiceUrl, '/'),
            corsOrigins: $origins === null
                ? $default->corsOrigins
                : array_values(array_filter(array_map('trim', explode(',', $origins)))),
            appEnv: $get('APP_ENV') ?? $default->appEnv,
            logLevel: strtolower($get('LOG_LEVEL') ?? $default->logLevel),
            historyDbPath: $get('HISTORY_DB_PATH') ?? $default->historyDbPath,
            mlTimeoutSeconds: $timeout > 0 ? $timeout : $default->mlTimeoutSeconds,
        );
    }

    public function isProduction(): bool
    {
        return $this->appEnv === 'production';
    }

    /**
     * The schema cache sits next to the history database. An in-memory database has no cache file.
     */
    public function schemaCachePath(): ?string
    {
        return $this->historyDbPath === ':memory:'
            ? null
            : dirname($this->historyDbPath) . '/schema-cache.json';
    }
}

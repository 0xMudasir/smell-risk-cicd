<?php

declare(strict_types=1);

namespace SmellRisk\Api\Service;

/**
 * Keeps the ML service's feature schema in a file for a short time, so validating a
 * prediction does not cost an extra HTTP call.
 */
final readonly class SchemaCache
{
    public const int TTL_SECONDS = 600;

    public function __construct(
        private MlClient $ml,
        private Logger $logger,
        private ?string $path,
    ) {
    }

    /**
     * The schema as raw JSON.
     */
    public function json(): string
    {
        $cached = $this->read();
        if ($cached !== null) {
            return $cached;
        }

        $response = $this->ml->schema();
        if (!$response->isOk() || $this->featuresOf($response->body) === null) {
            throw new MlUnavailableException("The ML service returned no usable schema ({$response->status})");
        }
        $this->write($response->body);

        return $response->body;
    }

    /**
     * @return list<string> feature names in model order
     */
    public function features(): array
    {
        return $this->featuresOf($this->json())
            ?? throw new MlUnavailableException('The schema has no feature order');
    }

    /**
     * @return list<string>|null
     */
    private function featuresOf(string $json): ?array
    {
        $order = json_decode($json, true)['order'] ?? null;

        return is_array($order) && $order !== [] ? array_values($order) : null;
    }

    private function read(): ?string
    {
        if ($this->path === null || !is_file($this->path)) {
            return null;
        }
        if (time() - (int) filemtime($this->path) >= self::TTL_SECONDS) {
            return null;
        }
        $json = (string) file_get_contents($this->path);

        return $this->featuresOf($json) === null ? null : $json;
    }

    private function write(string $json): void
    {
        if ($this->path === null) {
            return;
        }
        // Write to a temporary file and rename it, so a parallel request never reads half a file.
        $temporary = $this->path . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($temporary, $json) === false || !@rename($temporary, $this->path)) {
            @unlink($temporary);
            $this->logger->warning('schema_cache_not_written', ['path' => $this->path]);
        }
    }
}

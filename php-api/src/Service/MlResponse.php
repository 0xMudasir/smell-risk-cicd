<?php

declare(strict_types=1);

namespace SmellRisk\Api\Service;

/**
 * An answer from the ML service. The body is kept as raw JSON so it can be passed on unchanged.
 */
final readonly class MlResponse
{
    public function __construct(
        public int $status,
        public string $body,
    ) {
    }

    public function isOk(): bool
    {
        return $this->status === 200;
    }

    /**
     * @return array<string, mixed>
     * @throws MlUnavailableException when the body is not a JSON object
     */
    public function json(): array
    {
        $data = json_decode($this->body, true);
        if (!is_array($data)) {
            throw new MlUnavailableException('The ML service returned a body that is not JSON');
        }

        return $data;
    }
}

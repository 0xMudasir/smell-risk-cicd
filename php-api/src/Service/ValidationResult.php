<?php

declare(strict_types=1);

namespace SmellRisk\Api\Service;

final readonly class ValidationResult
{
    /**
     * @param array<string, float> $values  accepted feature values, in model order
     * @param array<string, string> $errors field name => message
     * @param list<string> $ignored         keys that are not model features
     */
    public function __construct(
        public array $values,
        public array $errors,
        public array $ignored,
    ) {
    }
}

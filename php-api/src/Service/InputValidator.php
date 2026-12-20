<?php

declare(strict_types=1);

namespace SmellRisk\Api\Service;

/**
 * Checks prediction input against the model's feature list. Messages match the ML service.
 */
final readonly class InputValidator
{
    private const string NOT_A_NUMBER = 'must be a non-negative number';

    /**
     * @param list<string> $features
     */
    public function validate(mixed $metrics, array $features): ValidationResult
    {
        // json_decode gives a PHP list for a JSON array; only a JSON object is valid here.
        if (!is_array($metrics) || ($metrics !== [] && array_is_list($metrics))) {
            return new ValidationResult([], ['metrics' => 'must be an object of feature -> number'], []);
        }

        $values = [];
        $errors = [];
        foreach ($features as $feature) {
            $raw = $metrics[$feature] ?? '';
            $error = $this->check($raw);
            if ($error === null) {
                $values[$feature] = (float) $raw;
            } else {
                $errors[$feature] = $error;
            }
        }

        $ignored = array_map('strval', array_keys(array_diff_key($metrics, array_flip($features))));

        return new ValidationResult($values, $errors, $ignored);
    }

    private function check(mixed $raw): ?string
    {
        return match (true) {
            $raw === '' => 'required',
            !is_int($raw) && !is_float($raw) && !(is_string($raw) && is_numeric($raw)) => self::NOT_A_NUMBER,
            !is_finite((float) $raw) => 'must be finite',
            (float) $raw < 0 => self::NOT_A_NUMBER,
            default => null,
        };
    }
}

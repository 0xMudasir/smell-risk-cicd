<?php

declare(strict_types=1);

namespace SmellRisk\Api\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SmellRisk\Api\Service\InputValidator;

final class InputValidatorTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function rejectedValues(): iterable
    {
        yield 'negative' => [-1, 'must be a non-negative number'];
        yield 'text' => ['abc', 'must be a non-negative number'];
        yield 'boolean' => [true, 'must be a non-negative number'];
        yield 'nested list' => [[1], 'must be a non-negative number'];
        yield 'infinite' => [INF, 'must be finite'];
        yield 'null' => [null, 'required'];
        yield 'empty string' => ['', 'required'];
    }

    #[DataProvider('rejectedValues')]
    public function testRejectsBadValue(mixed $value, string $message): void
    {
        $result = (new InputValidator())->validate(['A' => $value, 'B' => 1], ['A', 'B']);

        self::assertSame(['A' => $message], $result->errors);
    }

    public function testReportsEveryMissingField(): void
    {
        $result = (new InputValidator())->validate([], ['A', 'B']);

        self::assertSame(['A' => 'required', 'B' => 'required'], $result->errors);
    }

    public function testAcceptsNumbersZeroAndNumericStringsInModelOrder(): void
    {
        $result = (new InputValidator())->validate(['B' => '2.5', 'A' => 0], ['A', 'B']);

        self::assertSame([], $result->errors);
        self::assertSame(['A' => 0.0, 'B' => 2.5], $result->values);
    }

    public function testListsUnknownKeysAsIgnored(): void
    {
        $result = (new InputValidator())->validate(['A' => 1, 'Extra' => 'x', '7' => 1], ['A']);

        self::assertSame([], $result->errors);
        self::assertSame(['Extra', '7'], $result->ignored);
    }

    public function testRejectsInputThatIsNotAnObject(): void
    {
        foreach ([[1, 2], 'text', 5, null] as $input) {
            self::assertArrayHasKey('metrics', (new InputValidator())->validate($input, ['A'])->errors);
        }
    }
}

<?php

declare(strict_types=1);

namespace SmellRisk\Api\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

final class HistoryTest extends ApiTestCase
{
    public function testIsNewestFirstAndRespectsTheLimit(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->predict(self::VALID);
        }
        $items = self::json($this->request('GET', '/api/history?limit=2'))['items'];

        self::assertSame([3, 2], array_column($items, 'id'));
    }

    #[DataProvider('limits')]
    public function testLimitBounds(string $limit, int $status): void
    {
        self::assertSame($status, $this->request('GET', '/api/history?limit=' . $limit)->getStatusCode());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function limits(): iterable
    {
        yield 'below minimum' => ['0', 400];
        yield 'minimum' => ['1', 200];
        yield 'maximum' => ['100', 200];
        yield 'above maximum' => ['101', 400];
        yield 'text' => ['ten', 400];
    }

    public function testStatsStartAtZero(): void
    {
        self::assertSame(
            ['total' => 0, 'by_risk_tier' => ['low' => 0, 'elevated' => 0, 'critical' => 0]],
            self::json($this->request('GET', '/api/stats')),
        );
    }
}

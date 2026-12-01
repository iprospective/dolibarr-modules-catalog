<?php

namespace App\Tests\Quality;

use App\Quality\EditorCriteria;
use PHPUnit\Framework\TestCase;

final class EditorMaintenanceTest extends TestCase
{
    public function testSharesByYearWeightedAndAddedUp(): void
    {
        $now = new \DateTimeImmutable('2026-12-01');
        // 100 modules: 20 within a year, 30 between 1 and 2 years, 40 between 2 and 3, 10 never known
        $lasts = [
            ...array_fill(0, 20, new \DateTimeImmutable('2026-06-01')),
            ...array_fill(0, 30, new \DateTimeImmutable('2025-06-01')),
            ...array_fill(0, 40, new \DateTimeImmutable('2024-06-01')),
            ...array_fill(0, 10, null),
        ];
        [$half, $years] = EditorCriteria::maintenance($lasts, $now, 0.5);
        self::assertEqualsWithDelta(0.20 + 0.15 + 0.10, $half, 1e-9); // the example: 20 + 30/2 + 40/4
        self::assertSame([1 => 20, 2 => 30, 3 => 40], $years);
        self::assertEqualsWithDelta(0.20 + 0.30 * 0.75 + 0.40 * 0.5625, EditorCriteria::maintenance($lasts, $now, 0.75)[0], 1e-9);
        self::assertSame(1.0, EditorCriteria::maintenance([new \DateTimeImmutable('2026-11-01')], $now, 0.75)[0]);
        self::assertSame([null, []], EditorCriteria::maintenance([], $now, 0.75));
    }
}

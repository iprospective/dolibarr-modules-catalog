<?php

namespace App\Tests\Quality;

use App\Quality\QualityScorer;
use PHPUnit\Framework\TestCase;

final class YearlyMaintenanceTest extends TestCase
{
    public function testEachYearWeighsHalfTheOneAfter(): void
    {
        $now = new \DateTimeImmutable('2026-12-01');
        $d = static fn (string $s) => new \DateTimeImmutable($s);

        // young and active: all the points
        self::assertSame([1.0, 1, 1], QualityScorer::yearlyMaintenance([$d('2026-10-01')], $now));
        // active every year for 3 years
        self::assertEqualsWithDelta(1.0, QualityScorer::yearlyMaintenance([$d('2026-06-01'), $d('2025-06-01'), $d('2024-06-01')], $now)[0], 1e-9);
        // nothing this year, active the 2 years before: (1/4 + 1/8) / (1/2 + 1/4 + 1/8)
        self::assertEqualsWithDelta(3 / 7, QualityScorer::yearlyMaintenance([$d('2025-06-01'), $d('2024-06-01')], $now)[0], 1e-9);
        // this year and 3 years ago: (1/2 + 1/8) / (1/2 + 1/4 + 1/8)
        self::assertEqualsWithDelta(5 / 7, QualityScorer::yearlyMaintenance([$d('2026-06-01'), $d('2024-06-01')], $now)[0], 1e-9);
        // beyond 6 years still counts
        [$share, $active, $age] = QualityScorer::yearlyMaintenance([$d('2018-06-01')], $now);
        self::assertSame([1, 9], [$active, $age]);
        self::assertGreaterThan(0.0, $share);
        self::assertSame([0.0, 0, 0], QualityScorer::yearlyMaintenance([], $now));
    }
}

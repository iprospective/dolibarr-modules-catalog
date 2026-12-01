<?php

namespace App\Tests\Quality;

use App\Quality\EditorCriteria;
use PHPUnit\Framework\TestCase;

final class EditorMaintenanceTest extends TestCase
{
    public function testTheCurveMeetsTheTargets(): void
    {
        $now = new \DateTimeImmutable('2026-12-01');
        $ago = static fn (float $years) => $now->modify(sprintf('-%d days', (int) round($years * 365.25)));
        $score = static fn (array $lasts) => EditorCriteria::maintenance($lasts, $now)[0];

        self::assertSame(1.0, $score(array_fill(0, 4, $ago(0.5))), 'all within the year: 100 %');
        self::assertLessThan(1.0, $score([$ago(0.5), $ago(1.5)]), '100 % only when all within the year');
        self::assertEqualsWithDelta(0.45, $score([$ago(3), null]), 0.01, 'half 3 years ago, the rest unknown');
        self::assertGreaterThanOrEqual(0.7, $score([$ago(3), $ago(3), $ago(3), $ago(6)]), '75 % within 3 years');
        self::assertGreaterThanOrEqual(0.7, $score([$ago(2), $ago(2), $ago(2), $ago(6)]), '75 % within 2 years');
        self::assertEqualsWithDelta(0.25, $score([$ago(6), null]), 0.01, 'half 6 years ago');
        self::assertSame(0.0, EditorCriteria::weight(12));
        self::assertSame([null, []], EditorCriteria::maintenance([], $now));
    }

    public function testPopularityOnALogScale(): void
    {
        self::assertEqualsWithDelta(0.51, EditorCriteria::popularity(14, 0, 0, 200), 0.01, '14 stars: about half');
        self::assertSame(1.0, EditorCriteria::popularity(83, 280, 0, 200));
        self::assertLessThan(0.15, EditorCriteria::popularity(0, 1, 0, 200));
        self::assertEqualsWithDelta(EditorCriteria::popularity(1, 0, 0, 200), EditorCriteria::popularity(0, 0, 20, 200), 1e-9, '20 downloads = 1 star');
    }
}

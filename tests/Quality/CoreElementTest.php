<?php

namespace App\Tests\Quality;

use App\Account\AppSettings;
use App\Quality\ReputationScorer;
use PHPUnit\Framework\TestCase;

/** The element « contributions to the core » of the score of a contributor (RM3973). */
final class CoreElementTest extends TestCase
{
    protected function setUp(): void
    {
        AppSettings::unload(); // default settings
    }

    private static function core(int $merged, int $unmerged = 0, int $issues = 0, ?string $last = '2026-11-01'): ?array
    {
        return ReputationScorer::coreElement(['merged' => $merged, 'unmerged' => $unmerged, 'open' => 0, 'issues' => $issues, 'last_at' => $last], new \DateTimeImmutable('2026-11-29'));
    }

    public function testTooLittleDoesNotCount(): void
    {
        self::assertNull(self::core(0, 3, 2));
        self::assertNotNull(self::core(0, 0, 3));
        self::assertNotNull(self::core(1));
    }

    public function testMoreMergedScoresHigherAndWeighsMore(): void
    {
        $small = self::core(2, 1);
        $big = self::core(150, 20, 40);
        self::assertGreaterThan($small['value'], $big['value']);
        self::assertEqualsWithDelta(0.33, self::core(0, 0, 5)['share'], 0.001); // volume 0: share min
        self::assertEqualsWithDelta(0.50, $big['share'], 0.001);                 // past core_full_merged: share max
        self::assertLessThanOrEqual(100, $big['value']);
        self::assertGreaterThan(90, $big['value']);
    }

    public function testRecencyCounts(): void
    {
        self::assertGreaterThan(self::core(10, 2, 0, '2020-01-01')['value'], self::core(10, 2)['value']);
    }

    public function testNeverLowersAModuleAuthor(): void
    {
        $core = self::core(1);
        self::assertSame(85.0, ReputationScorer::withCore(85.0, $core));
        self::assertGreaterThan(40.0, ReputationScorer::withCore(40.0, self::core(80, 5, 20)));
        self::assertSame($core['value'], ReputationScorer::withCore(null, $core)); // no module: the core alone
        self::assertSame(60.0, ReputationScorer::withCore(60.0, null));            // no core: modules alone
        self::assertNull(ReputationScorer::withCore(null, null));
    }
}

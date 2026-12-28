<?php

namespace App\Tests\Repo;

use App\Repo\ForkFamily;
use PHPUnit\Framework\TestCase;

final class ForkFamilyChooseTest extends TestCase
{
    private static function repo(bool $original, bool $active, string $date, bool $installable = true, bool $stale = false): array
    {
        return ['original' => $original, 'active' => $active, 'committed' => new \DateTimeImmutable($date), 'installable' => $installable, 'stale' => $stale];
    }

    public function testTheOriginalIsTheComputedReference(): void
    {
        self::assertSame('o', ForkFamily::choose(['o' => self::repo(true, false, '2020-01-01'), 'f' => self::repo(false, true, '2026-12-01')]));
    }

    public function testAForkIsNeverChosenAutomatically(): void
    {
        $repos = ['o' => self::repo(true, false, '2015-01-20', true, true), 'f' => self::repo(false, true, '2026-11-01')];
        self::assertNull(ForkFamily::choose($repos));
        self::assertSame('f', ForkFamily::suggest($repos));
        self::assertTrue(ForkFamily::needsDecision(['reference' => null, 'repos' => $repos, 'suggestion' => 'f']));
    }

    public function testAnUninstallableOriginalIsNotChosen(): void
    {
        self::assertNull(ForkFamily::choose(['o' => self::repo(true, true, '2026-12-01', false)]));
        self::assertFalse(ForkFamily::needsDecision(['reference' => null, 'repos' => [], 'suggestion' => null]));
    }

    public function testTheSuggestionIsTheMostAdvancedFork(): void
    {
        $r = static fn (string $v, string $d, bool $active = false) => ['original' => false, 'active' => $active, 'version' => $v, 'committed' => new \DateTimeImmutable($d), 'installable' => true, 'stale' => false];
        self::assertSame('b', ForkFamily::suggest(['a' => $r('3.8.3', '2026-03-01', true), 'b' => $r('3.10', '2025-01-01'), 'c' => $r('2026.06', '2026-06-01', true)]));
        self::assertSame('y', ForkFamily::suggest(['x' => $r('2.7.0', '2024-01-01'), 'y' => $r('2.7.0', '2026-01-01')]));
    }

    public function testTheBestVersionIgnoresDates(): void
    {
        self::assertSame('3.10', ForkFamily::bestVersion(['3.8.3', '3.10', '2026.06', null, 'dev']));
        self::assertNull(ForkFamily::bestVersion([null, '2026.06']));
    }

    public function testAnOldRepositoryIsObsoleteOrAbandoned(): void
    {
        $old = ['stale' => true, 'active' => false];
        self::assertSame('obsolete', ForkFamily::status($old + ['unmerged' => 0], false));
        self::assertSame('abandoned', ForkFamily::status($old + ['unmerged' => 3], false));
        self::assertSame('old', ForkFamily::status($old + ['unmerged' => null], false));
        self::assertSame('abandoned', ForkFamily::status(['stale' => false, 'active' => false, 'unmerged' => 1], false));
        self::assertSame('active', ForkFamily::status(['stale' => false, 'active' => true, 'unmerged' => 5], false));
        self::assertSame('reference', ForkFamily::status($old + ['unmerged' => 0], true));
    }
}

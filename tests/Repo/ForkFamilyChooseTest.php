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
        self::assertTrue(ForkFamily::needsDecision(['reference' => null, 'repos' => $repos]));
    }

    public function testAnUninstallableOriginalIsNotChosen(): void
    {
        self::assertNull(ForkFamily::choose(['o' => self::repo(true, true, '2026-12-01', false)]));
        self::assertFalse(ForkFamily::needsDecision(['reference' => null, 'repos' => ['o' => self::repo(true, true, '2026-12-01', false)]]));
    }
}

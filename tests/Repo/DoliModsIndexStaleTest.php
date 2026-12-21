<?php

namespace App\Tests\Repo;

use App\Repo\DoliModsIndex;
use PHPUnit\Framework\TestCase;

final class DoliModsIndexStaleTest extends TestCase
{
    public function testATagOfALowerMajorVersionIsStale(): void
    {
        self::assertTrue(DoliModsIndex::stale('1.2', '3.10.5'));
        self::assertTrue(DoliModsIndex::stale('v2.9', '3.0'));
        self::assertFalse(DoliModsIndex::stale('3.9', '3.10.5'));
        self::assertFalse(DoliModsIndex::stale('v4.0', '3.10.5'));
        self::assertFalse(DoliModsIndex::stale('1.2', null));
        self::assertFalse(DoliModsIndex::stale('1.2', 'dev'));
    }
}

<?php

namespace App\Tests\Quality;

use App\Quality\Compatibility;
use PHPUnit\Framework\TestCase;

final class SourceCompatibilityTest extends TestCase
{
    public function testWhatOneSourceSays(): void
    {
        self::assertSame(20, Compatibility::ofSource(['dolibarrMin' => '16.0', 'dolibarrMax' => '20.0'])['major']);
        self::assertSame(['major' => 18, 'how' => 'min', 'min' => 18, 'max' => null], Compatibility::ofSource(['dolibarrMin' => '18.0']));
        self::assertSame('incoherent', Compatibility::ofSource(['dolibarrMin' => '24.0', 'dolibarrMax' => '6.0'])['how']);
        self::assertNull(Compatibility::ofSource(['dolibarrMin' => '24.0', 'dolibarrMax' => '6.0'])['major']);
        self::assertNull(Compatibility::ofSource(['version' => '1.0']));
        self::assertSame('2026-11-25', Compatibility::sourceUpdatedAt(['pushed_at' => '2026-11-25T21:15:42Z', 'releasedAt' => '2011-10-19'])->format('Y-m-d'));
        self::assertNull(Compatibility::sourceUpdatedAt([]));
    }
}

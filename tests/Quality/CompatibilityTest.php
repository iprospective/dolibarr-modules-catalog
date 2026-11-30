<?php

namespace App\Tests\Quality;

use App\Quality\Compatibility;
use PHPUnit\Framework\TestCase;

/** RM3974: the version of Dolibarr a module is maintained for, beyond the declared minimum. */
final class CompatibilityTest extends TestCase
{
    public function testBranches(): void
    {
        self::assertSame(20, Compatibility::branchMajor('20.0'));
        self::assertSame(21, Compatibility::branchMajor('v21'));
        self::assertSame(19, Compatibility::branchMajor('dolibarr-19.0.x'));
        self::assertNull(Compatibility::branchMajor('master'));
        self::assertNull(Compatibility::branchMajor('feature-20'));
        self::assertNull(Compatibility::branchMajor('2024'));
        self::assertSame(20, Compatibility::fromBranches(['dev', '16.0', '19.0', '20.0', 'master'], 24)['major']);
        self::assertSame(25, Compatibility::fromBranches(['25.0', '99.0'], 24)['major']); // the next version, not beyond
    }

    public function testText(): void
    {
        self::assertSame(20, Compatibility::fromText('Module Dolibarr **MMICommon** (version 1.2), branche `20.0`.', 'README', 24)['major']);
        self::assertSame(22, Compatibility::fromText("Compatible Dolibarr 18 à 22.\nPHP 8.2", 'README', 24)['major']);
        self::assertSame(21, Compatibility::fromText('Tested with Dolibarr v21.0.1', 'README', 24)['major']);
        self::assertNull(Compatibility::fromText('Dolibarr ERP CRM module, PHP 8.1', 'README', 24));
        self::assertSame(11, Compatibility::fromText('Dolibarr ≥ 11 · PHP ≥ 5.6', 'README', 24)['major']);
        self::assertNull(Compatibility::fromText(null, 'README', 24));
    }

    /** RM3988: a work in progress is not a compatibility. */
    public function testWorkInProgress(): void
    {
        $readme = "- Code en cours de normalisation et de mise en compatibilité **Dolibarr v19 → v22** (branche `1653`).\n- Dolibarr 20.0 (branche `20.0`).";
        self::assertSame(20, Compatibility::fromText($readme, 'README', 24)['major']);
        self::assertNull(Compatibility::fromText('Support for Dolibarr 23 planned', 'README', 24));
        self::assertSame(24, Compatibility::fromText('Compatible Dolibarr 19 à 24, PHP 7.4 et plus.', 'README', 24)['major']);
    }
}

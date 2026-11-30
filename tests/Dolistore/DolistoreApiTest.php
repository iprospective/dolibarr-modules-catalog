<?php

namespace App\Tests\Dolistore;

use App\Dolistore\DolistoreApi;
use App\Dolistore\DolistoreParser;
use App\Quality\QualityScorer;
use PHPUnit\Framework\TestCase;

/** RM3983: a product of the API of the Dolistore, in the form of a page read. */
final class DolistoreApiTest extends TestCase
{
    public function testProductOfTheApi(): void
    {
        $p = DolistoreApi::toProduct([
            'id' => '4096', 'ref' => 'mp1', 'datec' => '2026-11-21 15:33:22', 'price_ht' => '450.00000000',
            'label' => 'TicketBAI &amp; co', 'description' => '<p>Every invoice signed</p>', 'tms' => '2026-11-24 14:14:39',
            'dolibarr_min' => 'V16', 'dolibarr_max' => 'V24', 'module_version' => '1.9.9', 'editor' => 'EasySoft Tech SL',
        ], new DolistoreParser());
        self::assertSame(4096, $p['id']);
        self::assertSame('TicketBAI & co', $p['name']);
        self::assertSame('Every invoice signed', $p['summary']);
        self::assertSame(450.0, $p['priceEur']);
        self::assertSame(['16.0', '24.0'], [$p['dolibarrMin'], $p['dolibarrMax']]);
        self::assertSame('1.9.9', $p['version']);
        // what the API does not give is absent, so that it does not erase what the pages gave
        self::assertArrayNotHasKey('phpMin', $p);
        self::assertArrayNotHasKey('releasedAt', $p);
    }

    public function testOnlyAMinimum(): void
    {
        $p = DolistoreApi::toProduct(['id' => 1, 'label' => 'X', 'dolibarr_min' => 'V20', 'dolibarr_max' => ''], new DolistoreParser());
        self::assertSame(['20.0', '20.0'], [$p['dolibarrMin'], $p['dolibarrMax']]);
    }

    public function testMajorOfAStoreVersion(): void
    {
        self::assertSame(24, QualityScorer::major('V24'));
        self::assertSame(20, QualityScorer::major('20.0'));
        self::assertNull(QualityScorer::major('1234'));
    }
}

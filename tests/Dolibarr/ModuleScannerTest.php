<?php

namespace App\Tests\Dolibarr;

use App\Dolibarr\ModuleScanner;
use PHPUnit\Framework\TestCase;

final class ModuleScannerTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../fixtures/workspace';

    public function testFindsDescriptorsSkipsVendorAndDetectsCore(): void
    {
        $found = iterator_to_array((new ModuleScanner())->scan([self::FIXTURES]), false);
        $byFile = [];
        foreach ($found as $item) {
            $byFile[basename($item['descriptor'])] = $item;
        }

        self::assertSame(
            ['modAcmeBase.class.php', 'modAcmeStock.class.php', 'modBroken.class.php', 'modProduct.class.php'],
            array_keys(array_sort_keys($byFile)),
        );
        self::assertArrayNotHasKey('modVendored.class.php', $byFile, 'vendor/ is excluded');

        self::assertTrue($byFile['modProduct.class.php']['core']);
        self::assertSame('99.0.1', $byFile['modProduct.class.php']['coreVersion']);
        self::assertFalse($byFile['modAcmeStock.class.php']['core']);
        self::assertNull($byFile['modAcmeStock.class.php']['coreVersion']);
        self::assertStringEndsWith('/custom/acmestock', $byFile['modAcmeStock.class.php']['moduleRoot']);
    }

    public function testRejectsMissingDirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        iterator_to_array((new ModuleScanner())->scan([self::FIXTURES.'/nope']));
    }
}

function array_sort_keys(array $a): array
{
    ksort($a);

    return $a;
}

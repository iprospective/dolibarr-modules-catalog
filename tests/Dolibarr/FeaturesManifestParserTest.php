<?php

namespace App\Tests\Dolibarr;

use App\Dolibarr\FeaturesManifestParser;
use App\Enum\CoverageDegree;
use PHPUnit\Framework\TestCase;

final class FeaturesManifestParserTest extends TestCase
{
    public function testParsesManifest(): void
    {
        $manifest = (new FeaturesManifestParser())->parseFile(__DIR__.'/../fixtures/workspace/custom/acmestock/docs/features.yml');

        self::assertNotNull($manifest);
        self::assertSame('acmestock', $manifest['module']);
        self::assertSame('2.0.0', $manifest['version']);
        self::assertSame('>=16.0', $manifest['dolibarr']);
        self::assertCount(3, $manifest['features']);

        [$tracking, $expiry, $barcode] = $manifest['features'];
        self::assertSame('acmestock.lot_tracking', $tracking['id']);
        self::assertSame('Suivi par lot', $tracking['label_fr']);
        self::assertSame('Lot tracking', $tracking['label_en']);
        self::assertSame('Suivi des lots en stock.', $tracking['summary']);
        self::assertSame(['acmestock.lot_tracking'], $expiry['deps']);
        self::assertSame('stock.barcode.scan', $barcode['catalog_ref']);
        self::assertNull($barcode['label_en']);
    }

    public function testInvalidOrForeignYamlReturnsNull(): void
    {
        $parser = new FeaturesManifestParser();
        self::assertNull($parser->parseString("features: [\n"));
        self::assertNull($parser->parseString('foo: bar'));
        self::assertNull($parser->parseFile('/nonexistent/features.yml'));
    }

    public function testEntriesWithoutIdAreSkipped(): void
    {
        $manifest = (new FeaturesManifestParser())->parseString("features:\n  - title: x\n  - id: a.b\n    title: Plain title\n");

        self::assertCount(1, $manifest['features']);
        self::assertSame('Plain title', $manifest['features'][0]['label_fr']);
    }

    public function testStatusMapping(): void
    {
        self::assertSame(CoverageDegree::Complete, CoverageDegree::fromManifestStatus('stable'));
        self::assertSame(CoverageDegree::Partial, CoverageDegree::fromManifestStatus('beta'));
        self::assertSame(CoverageDegree::Announced, CoverageDegree::fromManifestStatus('planned'));
        self::assertSame(CoverageDegree::Abandoned, CoverageDegree::fromManifestStatus('deprecated'));
        self::assertSame(CoverageDegree::Partial, CoverageDegree::fromManifestStatus(null));
    }
}

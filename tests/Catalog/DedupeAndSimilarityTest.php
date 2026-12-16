<?php

namespace App\Tests\Catalog;

use App\Dolistore\DolistoreClient;
use App\Enum\SourceType;
use App\Repository\ModuleRepository;
use App\Tests\DatabaseTestCase;
use App\Tests\Dolistore\FixtureHttpClient;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class DedupeAndSimilarityTest extends DatabaseTestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetSchema();
        $this->cacheDir = sys_get_temp_dir().'/dolistore-dedupe-'.bin2hex(random_bytes(4));
        static::getContainer()->set(DolistoreClient::class, new DolistoreClient((new FixtureHttpClient())->client(), $this->cacheDir, 0.0, static fn () => null));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->cacheDir);
        parent::tearDown();
    }

    private function exec(string $command, array $args = []): string
    {
        $tester = new CommandTester((new Application(self::$kernel))->find($command));
        $tester->execute($args);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }

    public function testStoreProductCollectedBeforeTheDescriptorIsMergedLater(): void
    {
        // store first: "Acme Base" becomes dolistore-102 (no descriptor known yet)
        $this->exec('app:collect:dolistore');
        $modules = static::getContainer()->get(ModuleRepository::class);
        self::assertNotNull($modules->findOneByKey('dolistore-102'));

        // then the descriptor (e.g. from GitHub) arrives
        $this->exec('app:collect:descriptors', ['paths' => [__DIR__.'/../fixtures/workspace/custom']]);

        $dry = $this->exec('app:catalog:dedupe', ['--dry-run' => true]);
        self::assertStringContainsString('acmebase ← dolistore-102', $dry);
        self::assertNotNull($modules->findOneByKey('dolistore-102'), 'dry run merges nothing');

        $this->exec('app:catalog:dedupe');
        static::getContainer()->get('doctrine')->getManager()->clear();

        self::assertNull($modules->findOneByKey('dolistore-102'));
        $base = $modules->findOneByKey('acmebase');
        self::assertNotNull($base->findSource(SourceType::Dolistore));
        self::assertSame('Products, Services or Stock', $base->getCategory());
        self::assertSame(0.0, $base->getPriceEur());
        self::assertSame('2025-06-24', $base->findRelease('1.0.0')->getReleasedAt()->format('Y-m-d'));

        // replaying the store crawl keeps it attached, no new dolistore-102
        $this->exec('app:collect:dolistore');
        self::assertNull($modules->findOneByKey('dolistore-102'));
        self::assertMatchesRegularExpression('/0 fusion/', $this->exec('app:catalog:dedupe'));
    }

    public function testOnlySureDuplicatesAreMergedTheRestIsListed(): void
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $module = static function (string $key, string $class, string $name, ?string $editor, ?string $url = null) use ($em) {
            $m = (new \App\Entity\Module($key, $class, $name))->setEditorName($editor)->setUrl($url);
            $em->persist($m);

            return $m;
        };
        // one Dolistore listing per Dolibarr version, editor spelled two ways → one module
        $module('dolistore-101', '', 'Widgets Pro 20.0', 'Acme Soft SARL');
        $module('dolistore-205', '', 'Widgets Pro 21.0.0', 'ACME SOFT');
        // same title, two editors → two modules
        $module('dolistore-300', '', 'Customer portal', 'Alpha');
        $module('dolistore-301', '', 'Customer portal', 'Beta');
        // a commercial title starting with the module name, same editor → the module
        $module('dolicrmpro', 'modDoliCrmPro', 'DoliCrmPro', 'DoliResources');
        $module('dolistore-3109', '', 'DoliCRM Pro – The Most Complete CRM for Dolibarr', 'DoliResources');
        // a short name, editor unknown on the store side: a homonym is possible → listed, not merged
        $module('calling', 'modCalling', 'Calling', 'Foo Telecom');
        $module('dolistore-1642', '', 'Calling', null);
        // the descriptor cites its listing: sure, whatever the editor spelling
        $module('stockpilot', 'modStockPilot', 'StockPilot', 'Bar', 'https://www.dolistore.com/product.php?id=4242');
        $module('dolistore-4242', '', 'Stock Pilot — warehouse robots', 'Bar Robotics Ltd');
        // two languages of one book: not the same product
        $module('dolistore-1074', '', 'The User Book (English)', 'Seven');
        $module('dolistore-1211', '', 'The User Book (Romanian)', 'Seven');
        $em->flush();

        $file = sys_get_temp_dir().'/dedupe-candidates-'.bin2hex(random_bytes(3)).'.csv';
        $display = $this->exec('app:catalog:dedupe', ['--candidates' => $file]);
        $em->clear();
        $modules = static::getContainer()->get(ModuleRepository::class);

        self::assertNull($modules->findOneByKey('dolistore-205'), 'versions of one listing are one module');
        self::assertCount(1, array_filter($modules->findAll(), static fn ($m) => str_starts_with($m->getName(), 'Widgets Pro')));
        self::assertNotNull($modules->findOneByKey('dolistore-300'));
        self::assertNotNull($modules->findOneByKey('dolistore-301'), 'same title by another editor: another module');
        self::assertNull($modules->findOneByKey('dolistore-3109'), 'DoliCRM Pro listing joined its module');
        self::assertNotNull($modules->findOneByKey('dolistore-1642'), 'homonym with an unknown editor is not merged');
        self::assertNull($modules->findOneByKey('dolistore-4242'), 'cited by the descriptor');
        self::assertNotNull($modules->findOneByKey('dolistore-1074'));
        self::assertNotNull($modules->findOneByKey('dolistore-1211'), 'another language, another product');

        $csv = (string) file_get_contents($file);
        unlink($file);
        self::assertStringContainsString('dolistore-1642', $csv);
        self::assertStringContainsString('éditeur inconnu', $csv);
        self::assertStringContainsString('éditeurs différents', $csv);
        self::assertMatchesRegularExpression('/3 fusion/', $display);
    }

    public function testABrandPrefixIsNotASignOfDuplicate(): void
    {
        $brands = \App\Catalog\DuplicateFinder::brandPrefixes(['DolicraftS3 - Storage', 'DolicraftRH - HR', 'DolicraftCRM', 'PropagaDoc']);
        self::assertContains('dolicraft', $brands);
        self::assertLessThan(0.4, \App\Catalog\DuplicateFinder::nameCloseness('DolicraftS3 - Storage', 'DolicraftRH - HR', $brands));
        self::assertGreaterThanOrEqual(0.6, \App\Catalog\DuplicateFinder::nameCloseness('PropagaDoc', 'PropagateDocument', $brands));
    }

    public function testSimilarityIsComputedAndShownOnTheModulePage(): void
    {
        $this->exec('app:collect:dolistore');
        $this->exec('app:collect:descriptors', ['paths' => [__DIR__.'/../fixtures/workspace/custom']]);
        $display = $this->exec('app:compute:similarity', ['--min-score' => '0.05']);
        self::assertMatchesRegularExpression('/comparés \(\d+ avec des fonctionnalités\),\s+[1-9]\d*\s+avec\s+des\s+modules\s+similaires/', $display);

        $modules = static::getContainer()->get(ModuleRepository::class);
        $similar = $modules->similarTo($modules->findOneByKey('dolistore-101'));
        self::assertNotEmpty($similar);

        // recomputing replaces, never accumulates
        $count = count($similar);
        $this->exec('app:compute:similarity', ['--min-score' => '0.05']);
        self::assertCount($count, $modules->similarTo($modules->findOneByKey('dolistore-101')));
    }
}

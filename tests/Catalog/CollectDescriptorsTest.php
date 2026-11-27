<?php

namespace App\Tests\Catalog;

use App\Entity\Coverage;
use App\Entity\Feature;
use App\Entity\Module;
use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use App\Enum\DependencyType;
use App\Repository\FeatureRepository;
use App\Repository\ModuleRepository;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class CollectDescriptorsTest extends DatabaseTestCase
{
    private const FIXTURES = __DIR__.'/../fixtures/workspace';

    private function collect(array $options = []): string
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:collect:descriptors'));
        $tester->execute(['paths' => [self::FIXTURES]] + $options);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }

    public function testCollectsModulesDependenciesAndFeatures(): void
    {
        self::bootKernel();
        $em = $this->resetSchema();

        $display = $this->collect();
        self::assertMatchesRegularExpression('/Modules créés\s+3/', $display);
        self::assertMatchesRegularExpression('/Illisibles\s+1/', $display);

        $modules = static::getContainer()->get(ModuleRepository::class);
        $em->clear();

        $stock = $modules->findOneByKey('acmestock');
        self::assertNotNull($stock);
        self::assertFalse($stock->isCore());
        self::assertSame(['stockproductcard'], $stock->getHookContexts());
        self::assertSame(
            ['acmebase', 'product', 'stock', 'expedition'],
            array_map(static fn ($d) => $d->getTargetKey(), $stock->getDependenciesOfType(DependencyType::Depends)),
        );

        $product = $modules->findOneByKey('product');
        self::assertTrue($product->isCore());
        self::assertSame('99.0.1', $product->getLatestRelease()->getVersion(), 'core "dolibarr" version replaced by DOL_VERSION');

        $dependents = $modules->findIncoming('acmebase', DependencyType::Depends);
        self::assertSame(['AcmeStock'], array_map(static fn ($d) => $d->getModule()->getName(), $dependents));

        // features.yml: 2 module-local features + 1 mapped onto the reference via catalog_ref
        $features = static::getContainer()->get(FeatureRepository::class);
        $tracking = $features->findOneByRef('acmestock.lot_tracking');
        self::assertTrue($tracking->isLocal());
        $barcode = $features->findOneByRef('stock.barcode.scan');
        self::assertNotNull($barcode);
        self::assertFalse($barcode->isLocal(), 'catalog_ref targets the shared reference');
        self::assertNull($features->findOneByRef('acmestock.barcode'));

        $expiry = $features->findOneByRef('acmestock.lot_expiry');
        self::assertCount(1, $expiry->getLinks());
        self::assertSame('acmestock.lot_tracking', $expiry->getLinks()->first()->getTarget()->getRef());

        $degrees = [];
        foreach ($stock->getCoverages() as $c) {
            $degrees[$c->getFeature()->getRef()] = $c->getDegree();
        }
        self::assertSame(CoverageDegree::Complete, $degrees['acmestock.lot_tracking']);
        self::assertSame(CoverageDegree::Partial, $degrees['acmestock.lot_expiry']);
        self::assertSame(CoverageDegree::Announced, $degrees['stock.barcode.scan']);
    }

    public function testReplayIsIdempotentAndKeepsHumanAssertions(): void
    {
        self::bootKernel();
        $em = $this->resetSchema();
        $this->collect();

        // a human takes over one coverage
        $coverage = $em->getRepository(Coverage::class)->findOneBy([
            'feature' => $em->getRepository(Feature::class)->findOneBy(['ref' => 'acmestock.lot_expiry']),
        ]);
        $coverage->setDegree(CoverageDegree::Complete)->setOrigin(CoverageOrigin::Human)->setValidated(true);
        $em->flush();
        $em->clear();

        $display = $this->collect();
        self::assertMatchesRegularExpression('/Modules créés\s+0/', $display);
        $em->clear();

        self::assertSame(3, $em->getRepository(Module::class)->count([]));
        self::assertSame(3, $em->getRepository(Feature::class)->count([]));
        self::assertSame(3, $em->getRepository(Coverage::class)->count([]));
        $stock = $em->getRepository(Module::class)->findOneBy(['moduleKey' => 'acmestock']);
        self::assertCount(5, $stock->getDependencies(), '4 depends + 1 conflict, not duplicated');
        self::assertCount(1, $stock->getSources());

        $kept = $em->getRepository(Coverage::class)->findOneBy([
            'feature' => $em->getRepository(Feature::class)->findOneBy(['ref' => 'acmestock.lot_expiry']),
        ]);
        self::assertSame(CoverageDegree::Complete, $kept->getDegree(), 'validated coverage not overwritten');
        self::assertTrue($kept->isValidated());
    }

    public function testDryRunAndSkipCoreWriteNothing(): void
    {
        self::bootKernel();
        $em = $this->resetSchema();

        $this->collect(['--dry-run' => true]);
        self::assertSame(0, $em->getRepository(Module::class)->count([]));

        $display = $this->collect(['--skip-core' => true]);
        self::assertMatchesRegularExpression('/Modules du cœur ignorés\s+1/', $display);
        self::assertNull($em->getRepository(Module::class)->findOneBy(['moduleKey' => 'product']));
    }
}

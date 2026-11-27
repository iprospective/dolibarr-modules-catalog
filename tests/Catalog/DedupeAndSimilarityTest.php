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

    public function testSimilarityIsComputedAndShownOnTheModulePage(): void
    {
        $this->exec('app:collect:dolistore');
        $this->exec('app:collect:descriptors', ['paths' => [__DIR__.'/../fixtures/workspace/custom']]);
        $display = $this->exec('app:compute:similarity', ['--min-score' => '0.05']);
        self::assertMatchesRegularExpression('/\d+ module\(s\) comparés, [1-9]\d* avec des modules similaires/', $display);

        $modules = static::getContainer()->get(ModuleRepository::class);
        $similar = $modules->similarTo($modules->findOneByKey('dolistore-101'));
        self::assertNotEmpty($similar);

        // recomputing replaces, never accumulates
        $count = count($similar);
        $this->exec('app:compute:similarity', ['--min-score' => '0.05']);
        self::assertCount($count, $modules->similarTo($modules->findOneByKey('dolistore-101')));
    }
}

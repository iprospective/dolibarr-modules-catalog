<?php

namespace App\Tests\Dolistore;

use App\Dolistore\DolistoreClient;
use App\Entity\Module;
use App\Enum\SourceType;
use App\Repository\ModuleRepository;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class CollectDolistoreTest extends DatabaseTestCase
{
    private string $cacheDir;
    private FixtureHttpClient $fixtures;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetSchema();
        $this->cacheDir = sys_get_temp_dir().'/dolistore-cmd-'.bin2hex(random_bytes(4));
        $this->fixtures = new FixtureHttpClient();
        static::getContainer()->set(DolistoreClient::class, new DolistoreClient($this->fixtures->client(), $this->cacheDir, 0.0, static fn () => null));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->cacheDir);
        parent::tearDown();
    }

    private function execCommand(string $command, array $args = []): string
    {
        $tester = new CommandTester((new Application(self::$kernel))->find($command));
        $tester->execute($args);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }

    public function testCrawlCreatesMatchesAndCategorises(): void
    {
        // a module already known from its descriptor, whose store page is "Acme Base"
        $this->execCommand('app:collect:descriptors', ['paths' => [__DIR__.'/../fixtures/workspace']]);

        $display = $this->execCommand('app:collect:dolistore');
        self::assertStringContainsString('3 catégories, 4 produits distincts.', $display);
        self::assertMatchesRegularExpression('/Modules créés \(Dolistore seul\)\s+2/', $display);
        self::assertMatchesRegularExpression('/Rattachés à un module déjà catalogué\s+1/', $display);
        self::assertMatchesRegularExpression('/Disparus \(404\)\s+1/', $display);

        $modules = static::getContainer()->get(ModuleRepository::class);
        static::getContainer()->get('doctrine')->getManager()->clear();

        $lots = $modules->findOneByKey('dolistore-101');
        self::assertSame('Acme Lots', $lots->getName());
        self::assertSame('Acme Example', $lots->getEditorName());
        self::assertSame('Products, Services or Stock', $lots->getCategory(), 'most specific category first');
        self::assertSame(1250.0, $lots->getPriceEur());
        $release = $lots->getLatestRelease();
        self::assertSame('2.1.0', $release->getVersion());
        self::assertSame('2025-06-24', $release->getReleasedAt()->format('Y-m-d'));
        self::assertSame(['18.0', '22.0'], [$release->getDolibarrMin(), $release->getDolibarrMax()]);

        self::assertSame('CRM', $modules->findOneByKey('dolistore-104')->getCategory());

        // "Acme Base" matched the descriptor module acmebase instead of creating dolistore-102
        self::assertNull($modules->findOneByKey('dolistore-102'));
        $base = $modules->findOneByKey('acmebase');
        self::assertNotNull($base->findSource(SourceType::Dolistore));
        self::assertNotNull($base->findSource(SourceType::Local));
        self::assertSame(0.0, $base->getPriceEur());
        self::assertSame('Track lots & expiry dates.', $base->getDescription(), 'lang key replaced by the store summary');
        self::assertSame(['1.0.0'], array_map(static fn ($r) => $r->getVersion(), $base->getReleases()->toArray()), 'same version merged');
    }

    public function testReplayUsesTheCacheAndChangesNothing(): void
    {
        $this->execCommand('app:collect:dolistore');
        $requests = count($this->fixtures->requests);
        $count = static::getContainer()->get(ModuleRepository::class)->count([]);

        $display = $this->execCommand('app:collect:dolistore');

        self::assertSame($requests, count($this->fixtures->requests), 'everything is served from the cache (404 included)');
        self::assertMatchesRegularExpression('/Modules créés \(Dolistore seul\)\s+0/', $display);
        self::assertSame($count, static::getContainer()->get(ModuleRepository::class)->count([]));
    }

    public function testLimitAndIdsOptions(): void
    {
        $this->execCommand('app:collect:dolistore', ['--ids' => '104']);
        $em = static::getContainer()->get('doctrine')->getManager();
        self::assertSame(1, $em->getRepository(Module::class)->count([]));

        $display = $this->execCommand('app:collect:dolistore', ['--listing-only' => true]);
        self::assertStringNotContainsString('Fiches traitées', $display);
    }
}

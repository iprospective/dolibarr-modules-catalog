<?php

namespace App\Tests\Marketplace;

use App\Enum\SourceType;
use App\Marketplace\WooCommerceParser;
use App\Repository\ModuleRepository;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class WooCommerceTest extends DatabaseTestCase
{
    private const FIXTURE = __DIR__.'/../fixtures/woocommerce/products-p001.json';

    public function testParserMapsTheStoreApiProduct(): void
    {
        $raw = json_decode((string) file_get_contents(self::FIXTURE), true);
        $p = (new WooCommerceParser())->parseProduct($raw[0], 'Shop');

        self::assertSame(501, $p['id']);
        self::assertSame('Acme Lots & DLUO', $p['name']);
        self::assertSame("Suivi des lots\net des DLUO.", $p['summary']);
        self::assertSame(129.0, $p['priceEur']);
        self::assertSame('Shop', $p['author'], 'no brand: the shop is the editor');
        self::assertSame('2.0.12', $p['version']);
        self::assertSame(['18.0', '23.0'], [$p['dolibarrMin'], $p['dolibarrMax']]);
        self::assertSame(['Stock'], $p['categories']);

        $free = (new WooCommerceParser())->parseProduct($raw[1], 'Shop');
        self::assertSame(0.0, $free['priceEur']);
        self::assertSame('Acme Example', $free['author'], 'brand wins');
        self::assertSame(['20.0', null], [$free['dolibarrMin'], $free['dolibarrMax']], 'open range');
        self::assertNull($free['sku']);

        self::assertNull((new WooCommerceParser())->parseProduct($raw[2], 'Shop')['priceEur'], 'non-euro price ignored');
    }

    public function testOfflineCollectionCreatesAndMatchesModules(): void
    {
        self::bootKernel();
        $this->resetSchema();
        $app = new Application(self::$kernel);
        (new CommandTester($app->find('app:collect:descriptors')))->execute(['paths' => [__DIR__.'/../fixtures/workspace/custom']]);

        // the collector keeps raw answers in var/collect/<site>: simulate a previous fetch
        $dir = self::$kernel->getProjectDir().'/var/collect/testshop';
        (new Filesystem())->mkdir($dir);
        copy(self::FIXTURE, $dir.'/products-p001.json');
        try {
            $tester = new CommandTester($app->find('app:collect:woocommerce'));
            $tester->execute(['--site' => 'testshop', '--url' => 'https://shop.example', '--offline' => true]);
            $tester->assertCommandIsSuccessful();
            $display = $tester->getDisplay();
            self::assertMatchesRegularExpression('/Modules créés\s+2/', $display);
            self::assertMatchesRegularExpression('/Rattachés à un module déjà catalogué\s+1/', $display);

            $modules = static::getContainer()->get(ModuleRepository::class);
            static::getContainer()->get('doctrine')->getManager()->clear();
            $lots = $modules->findOneByKey('testshop-501');
            self::assertTrue($lots->isStoreOnly());
            self::assertSame('Stock', $lots->getCategory());
            self::assertSame('https://shop.example/modules/acme-lots/', $lots->getUrl());
            self::assertNotNull($modules->findOneByKey('acmebase')->findSource(SourceType::Marketplace), 'AcmeBase matched the descriptor module');

            // replay: idempotent
            $tester->execute(['--site' => 'testshop', '--url' => 'https://shop.example', '--offline' => true]);
            self::assertMatchesRegularExpression('/Modules créés\s+0/', $tester->getDisplay());
        } finally {
            (new Filesystem())->remove($dir);
        }
    }
}

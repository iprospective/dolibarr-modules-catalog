<?php

namespace App\Tests\Classification;

use App\Entity\Feature;
use App\Entity\User;
use App\Enum\CoverageOrigin;
use App\Repository\FeatureRepository;
use App\Repository\ModuleRepository;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class ExtractedFeaturesTest extends DatabaseTestCase
{
    public function testExtractExportImportReplaceAndList(): void
    {
        $client = static::createClient();
        $em = $this->resetSchema();
        $app = new Application($client->getKernel());
        (new CommandTester($app->find('app:collect:descriptors')))->execute(['paths' => [__DIR__.'/../fixtures/workspace/custom']]);
        $modules = static::getContainer()->get(ModuleRepository::class);
        $modules->findOneByKey('acmestock')->setDescription('Lot tracking with expiry dates and alerts before expiry.');
        $em->flush();

        $dir = sys_get_temp_dir().'/extract-'.bin2hex(random_bytes(4));
        try {
            $export = new CommandTester($app->find('app:features:extract-export'));
            $export->execute(['dir' => $dir]);
            $batch = json_decode((string) file_get_contents($dir.'/modules-001.json'), true);
            self::assertSame(['acmestock'], array_column($batch, 'key'));

            $write = static fn (array $features) => file_put_contents($dir.'/r.json', json_encode([['key' => 'acmestock', 'features' => $features], ['key' => 'nope', 'features' => []]]));
            $write([
                ['fr' => 'Alertes de péremption', 'en' => 'Expiry date alerts', 'summary' => 'Prévient avant la date.'],
                ['fr' => 'Suivi des lots', 'en' => 'Lot tracking'],
                ['fr' => '', 'en' => ''],
            ]);
            $import = new CommandTester($app->find('app:features:extract-import'));
            $import->execute(['files' => [$dir.'/r.json'], '--source' => 'test']);
            $import->assertCommandIsSuccessful();
            self::assertMatchesRegularExpression('/Fonctionnalités extraites\s+2/', $import->getDisplay());
            self::assertMatchesRegularExpression('/Modules inconnus\s+1/', $import->getDisplay());
            self::assertMatchesRegularExpression('/Entrées rejetées\s+1/', $import->getDisplay());

            $features = static::getContainer()->get(FeatureRepository::class);
            $em->clear();
            $alerts = $features->findOneByRef('x.acmestock.expiry_date_alerts');
            self::assertNotNull($alerts);
            self::assertTrue($alerts->isExtracted());
            self::assertSame('Alertes de péremption', $alerts->getLabelFr());
            self::assertSame('acmestock', $alerts->getSourceModule()->getModuleKey());
            self::assertSame(CoverageOrigin::Llm, $alerts->getCoverages()->first()->getOrigin());

            // re-extraction replaces the previous one…
            $write([['fr' => 'Alertes de péremption', 'en' => 'Expiry date alerts']]);
            $import->execute(['files' => [$dir.'/r.json']]);
            self::assertMatchesRegularExpression('/Anciennes extractions retirées\s+1/', $import->getDisplay());
            $em->clear();
            self::assertNull($features->findOneByRef('x.acmestock.lot_tracking'));
            self::assertNotNull($features->findOneByRef('x.acmestock.expiry_date_alerts'));
            // …and the module is no longer exported
            $export->execute(['dir' => $dir.'/2']);
            self::assertStringContainsString('0 module(s)', $export->getDisplay());
        } finally {
            (new Filesystem())->remove($dir);
        }

        $user = new User('u@acme.example', 'U');
        $em->persist($user);
        $em->flush();
        $client->loginUser($user);
        $client->request('GET', '/features?f[origin]=extracted');
        self::assertSelectorTextContains('.count', '1 fonctionnalité(s)');
        self::assertSelectorTextContains('table', 'Alertes de péremption');
        self::assertSelectorTextContains('table', 'extraite');
        $client->request('GET', '/features?f[origin]=manifest');
        self::assertSelectorTextContains('.count', '2 fonctionnalité(s)'); // acmestock features.yml: 2 local ones (the third maps onto the referential via catalog_ref)
    }
}

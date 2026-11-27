<?php

namespace App\Tests\Classification;

use App\Entity\CoreProposal;
use App\Entity\FeatureCoreLink;
use App\Entity\User;
use App\Enum\CoverageOrigin;
use App\Repository\FeatureRepository;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class CoreLinksTest extends DatabaseTestCase
{
    public function testExportImportAndPages(): void
    {
        $client = static::createClient();
        $em = $this->resetSchema();
        $app = new Application($client->getKernel());
        (new CommandTester($app->find('app:features:import')))->execute([]);

        $make = static function (int $n, string $kind, string $title, array $refs = [], int $thumbs = 0, bool $feature = true) use ($em): CoreProposal {
            $p = new CoreProposal('Dolibarr/dolibarr', $n);
            $p->setKind($kind)->setTitle($title)->setState('open')->setFeatureLike($feature)->setUrl('https://github.example/'.$n)
              ->setBody('Wanted: expiry dates on lots <!-- template comment -->')->setRefs($refs)->setThumbsUp($thumbs);
            $em->persist($p);

            return $p;
        };
        $make(900, CoreProposal::KIND_ISSUE, 'Feature request: expiry alerts', [], 12);
        $make(901, CoreProposal::KIND_PR, 'NEW #900 expiry dates on lots', [900]);
        $make(902, CoreProposal::KIND_PR, 'FIX rounding', [], 0, false);
        $user = new User('u@acme.example', 'U');
        $em->persist($user);
        $em->flush();

        $dir = sys_get_temp_dir().'/core-'.bin2hex(random_bytes(4));
        try {
            $export = new CommandTester($app->find('app:classify:core-export'));
            $export->execute(['dir' => $dir]);
            $export->assertCommandIsSuccessful();
            $batch = json_decode((string) file_get_contents($dir.'/core-001.json'), true);
            self::assertSame([901, 900], array_column($batch, 'number'), 'fixes are not exported by default');
            self::assertStringNotContainsString('template comment', $batch[0]['text'], 'HTML comments of the PR template removed');

            file_put_contents($dir.'/result.json', json_encode([
                ['number' => 901, 'features' => [['ref' => 'stock.expiry_dates', 'confidence' => 0.9], ['ref' => 'stock.nope', 'confidence' => 0.9]], 'other_features' => []],
                ['number' => 900, 'features' => [['ref' => 'stock.expiry_dates', 'confidence' => 0.8], ['ref' => 'stock.lot_serial', 'confidence' => 0.2]], 'other_features' => ['FEFO picking suggestion']],
                ['number' => 123456, 'features' => []],
            ]));
            $import = new CommandTester($app->find('app:classify:core-import'));
            $import->execute(['files' => [$dir.'/result.json'], '--source' => 'test']);
            $import->assertCommandIsSuccessful();
            $display = $import->getDisplay();
            self::assertMatchesRegularExpression('/Liens fonctionnalité posés\s+2/', $display);
            self::assertMatchesRegularExpression('/hors référentiel relevées\s+1/', $display);
            self::assertMatchesRegularExpression('/Numéros inconnus\s+1/', $display);
            self::assertMatchesRegularExpression('/Entrées rejetées\s+1/', $display);

            // re-export: already linked items are skipped
            $export->execute(['dir' => $dir.'/2']);
            self::assertStringContainsString('0 élément(s)', $export->getDisplay());
        } finally {
            (new Filesystem())->remove($dir);
        }

        // a human link is never overwritten by a classification
        $feature = static::getContainer()->get(FeatureRepository::class)->findOneByRef('stock.expiry_dates');
        $link = $em->getRepository(FeatureCoreLink::class)->findOneBy(['feature' => $feature, 'item' => $em->getRepository(CoreProposal::class)->findOneBy(['number' => 900])]);
        $link->setOrigin(CoverageOrigin::Human)->setConfidence(1.0);
        $em->flush();

        $client->loginUser($user);
        $client->request('GET', '/features/stock.expiry_dates');
        self::assertResponseIsSuccessful();
        $body = $client->getCrawler()->filter('body')->text();
        self::assertStringContainsString('Proposée au cœur de Dolibarr (PR non mergées)', $body);
        self::assertStringContainsString('PR #901', $body);
        self::assertStringContainsString('ticket #900', $body);
        self::assertStringContainsString('12', $body, 'thumbs up of the issue');

        $client->request('GET', '/core/900');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Ticket #900');
        self::assertSelectorTextContains('body', 'FEFO picking suggestion');
        self::assertSelectorTextContains('body', 'PR #901'); // cited by
        $client->request('GET', '/core/901');
        self::assertSelectorTextContains('body', 'ticket #900'); // cites

        $client->request('GET', '/core-proposals?f[nature]=issue&f[linked]=yes');
        self::assertSelectorTextContains('.count', '1 élément(s)');
        self::assertSelectorTextContains('table', 'Dates de péremption');
        $client->request('GET', '/core/4');
        self::assertResponseStatusCodeSame(404);
    }
}

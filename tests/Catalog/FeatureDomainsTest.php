<?php

namespace App\Tests\Catalog;

use App\Entity\Coverage;
use App\Entity\Feature;
use App\Entity\Module;
use App\Entity\User;
use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;

final class FeatureDomainsTest extends DatabaseTestCase
{
    private KernelBrowser $client;
    private string $dir;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->resetSchema();
        $this->dir = sys_get_temp_dir().'/domains-'.bin2hex(random_bytes(3));
        mkdir($this->dir);

        $lots = (new Module('acmelots', 'modAcmeLots', 'Acme Lots'))->setEditorName('Acme');
        $em->persist($lots);
        // a class (representative + one member) and a lone feature
        $class = (new Feature('g.lot_tracking', 'Suivi des lots'))->setOrigin(Feature::ORIGIN_GROUPED);
        $member = (new Feature('x.acmelots.lots', 'Traçabilité par lot'))->setOrigin(Feature::ORIGIN_EXTRACTED)->setSourceModule($lots)->setCanonical($class);
        $lone = (new Feature('x.acmelots.whatsapp', 'Envoi de la facture par WhatsApp'))->setOrigin(Feature::ORIGIN_EXTRACTED)->setSourceModule($lots);
        $referential = (new Feature('stock.multi_warehouse', 'Stock multi-entrepôts'))->setDomain('stock');
        foreach ([$class, $member, $lone, $referential] as $f) {
            $em->persist($f);
        }
        $em->persist(new Coverage($lots, $member, CoverageDegree::Complete, CoverageOrigin::Llm));
        $em->persist((new User('u@acme.example', 'U')));
        $em->flush();
    }

    private function exec(string $command, array $args = []): string
    {
        $tester = new CommandTester((new Application(self::$kernel))->find($command));
        $tester->execute($args);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }

    public function testExportImportAndPropagationToTheMembersOfAClass(): void
    {
        $this->exec('app:features:domain-export', ['dir' => $this->dir]);
        $batch = json_decode((string) file_get_contents($this->dir.'/features-001.json'), true);
        $refs = array_column($batch, 'ref');
        self::assertContains('g.lot_tracking', $refs, 'a class is exported');
        self::assertContains('x.acmelots.whatsapp', $refs);
        self::assertNotContains('x.acmelots.lots', $refs, 'a member follows its class, it is not exported');
        self::assertNotContains('stock.multi_warehouse', $refs, 'already filed');
        self::assertStringContainsString('stock/lots — Lots, séries et péremption', (string) file_get_contents($this->dir.'/INSTRUCTIONS.md'));

        file_put_contents($this->dir.'/result-001.json', json_encode([
            ['ref' => 'g.lot_tracking', 'domain' => 'stock/lots', 'confidence' => 0.9],
            ['ref' => 'x.acmelots.whatsapp', 'domain' => 'communication/messageries', 'confidence' => 0.8],
            ['ref' => 'stock.multi_warehouse', 'domain' => 'logistique', 'confidence' => 0.9],   // referential: kept
            ['ref' => 'x.unknown', 'domain' => 'nowhere/at-all', 'confidence' => 0.9],          // outside the taxonomy
        ]));
        $display = $this->exec('app:features:domain-import', ['files' => [$this->dir.'/result-001.json']]);
        self::assertMatchesRegularExpression('/Membres de classes rangés avec leur classe\s+1/', $display);
        self::assertStringContainsString('« nowhere/at-all » (1)', $display);

        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $repo = $em->getRepository(Feature::class);
        self::assertSame('stock/lots', $repo->findOneBy(['ref' => 'x.acmelots.lots'])->getDomain(), 'the member got the domain of its class');
        self::assertSame('stock', $repo->findOneBy(['ref' => 'stock.multi_warehouse'])->getDomain(), 'a referential domain is not replaced');

        // the domains page, and "who works on" a domain (a domain includes its subdomains)
        $this->client->loginUser($em->getRepository(User::class)->findOneBy(['email' => 'u@acme.example']));
        $this->client->request('GET', '/features/domains');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#d-stock-lots', 'Lots, séries et péremption');
        self::assertSelectorTextContains('#d-stock', 'Produits et stock');
        $this->client->request('GET', '/who?domain=stock');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h2', 'Domaine : Produits et stock');
        self::assertSelectorTextContains('main', 'Acme Lots');
        $this->client->request('GET', '/features/classes?f[domain]=stock');
        self::assertSelectorTextContains('table', 'Suivi des lots');
        self::assertSelectorTextContains('table', 'Produits et stock › Lots, séries et péremption');
    }
}

<?php

namespace App\Tests\Classification;

use App\Classification\ModuleClassifier;
use App\Entity\Coverage;
use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use App\Enum\FeatureLinkType;
use App\Repository\FeatureRepository;
use App\Repository\ModuleRepository;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

final class ReferentialAndClassificationTest extends DatabaseTestCase
{
    private function exec(string $command, array $args = [], int $expected = Command::SUCCESS): string
    {
        $tester = new CommandTester((new Application(self::$kernel))->find($command));
        self::assertSame($expected, $tester->execute($args), $tester->getDisplay());

        return $tester->getDisplay();
    }

    public function testShippedReferentialIsConsistent(): void
    {
        $data = Yaml::parseFile(__DIR__.'/../../config/catalog/referential.yaml');
        $refs = array_column($data['features'], 'ref');
        self::assertSame(count($refs), count(array_unique($refs)), 'refs are unique');
        foreach ($data['features'] as $f) {
            self::assertArrayHasKey($f['domain'], $data['domains']);
            self::assertStringStartsWith($f['domain'].'.', $f['ref']);
            self::assertNotEmpty($f['fr']);
            self::assertNotEmpty($f['en']);
            self::assertGreaterThanOrEqual(1, $f['importance']);
            self::assertLessThanOrEqual(5, $f['importance']);
            foreach (['includes', 'depends_on', 'alternative_to'] as $k) {
                foreach ($f[$k] ?? [] as $target) {
                    self::assertContains($target, $refs, $f['ref'].' → '.$target);
                }
            }
        }
    }

    public function testImportIsIdempotentAndKeepsHumanImportance(): void
    {
        self::bootKernel();
        $em = $this->resetSchema();

        self::assertStringContainsString('49 créée(s), 34 lien(s)', $this->exec('app:features:import'));
        $features = static::getContainer()->get(FeatureRepository::class);
        $logistics = $features->findOneByRef('stock.logistics');
        self::assertSame('stock', $logistics->getDomain());
        self::assertCount(5, array_filter($logistics->getLinks()->toArray(), static fn ($l) => FeatureLinkType::Includes === $l->getType()));

        $logistics->setImportance(1); // curated by a human
        $em->flush();
        self::assertStringContainsString('0 créée(s), 0 lien(s)', $this->exec('app:features:import'));
        $em->clear();
        self::assertSame(1, $features->findOneByRef('stock.logistics')->getImportance());
    }

    public function testInvalidReferentialIsRejected(): void
    {
        self::bootKernel();
        $this->resetSchema();
        $file = tempnam(sys_get_temp_dir(), 'ref');
        file_put_contents($file, "features:\n  - { ref: a.b, fr: A, depends_on: [a.unknown] }\n");
        $this->exec('app:features:import', ['file' => $file], Command::FAILURE);
        file_put_contents($file, "features:\n  - { ref: 'Bad Ref', fr: A }\n");
        $this->exec('app:features:import', ['file' => $file], Command::FAILURE);
        unlink($file);
    }

    public function testClassificationWritesLlmCoveragesWithoutOverridingOthers(): void
    {
        self::bootKernel();
        $em = $this->resetSchema();
        $this->exec('app:features:import');
        $this->exec('app:collect:descriptors', ['paths' => [__DIR__.'/../fixtures/workspace/custom']]);

        $modules = static::getContainer()->get(ModuleRepository::class);
        $features = static::getContainer()->get(FeatureRepository::class);
        $stock = $modules->findOneByKey('acmestock');
        $stock->setDescription('Lot tracking with expiry dates and alerts, barcode scanning on receptions.');
        // a human already said acmestock does lot tracking completely
        $human = new Coverage($stock, $features->findOneByRef('stock.lot_serial'), CoverageDegree::Complete, CoverageOrigin::Human);
        $stock->addCoverage($human);
        $em->persist($human);
        $em->flush();

        $calls = [];
        static::getContainer()->set(ModuleClassifier::class, new class($calls) implements ModuleClassifier {
            public function __construct(private array &$calls) {}

            public function classify(string $moduleText, array $referential): array
            {
                $this->calls[] = $moduleText;

                return ['refused' => false, 'usage' => ['input' => 1000, 'output' => 50, 'cache_read' => 900], 'features' => [
                    ['ref' => 'stock.lot_serial', 'degree' => 'partial', 'confidence' => 0.9],
                    ['ref' => 'stock.expiry_dates', 'degree' => 'complete', 'confidence' => 0.8],
                    ['ref' => 'stock.barcode', 'degree' => 'partial', 'confidence' => 0.3],
                ]];
            }
        });

        $dry = $this->exec('app:classify:modules', ['--module' => ['acmestock'], '--dry-run' => true]);
        self::assertStringContainsString('1 module(s) à classer', $dry);
        self::assertSame([], $calls, 'dry run: no call');

        $display = $this->exec('app:classify:modules', ['--module' => ['acmestock', 'acmebase']]);
        self::assertCount(1, $calls, 'acmebase has too little text to be sent');
        self::assertStringContainsString('Name: AcmeStock', $calls[0]);
        self::assertMatchesRegularExpression('/Couvertures \(llm\) posées\s+1/', $display);
        self::assertMatchesRegularExpression('#1000 / 50 / 900#', $display);

        $em->clear();
        $stock = $modules->findOneByKey('acmestock');
        $byRef = [];
        foreach ($stock->getCoverages() as $c) {
            $byRef[$c->getFeature()->getRef()] = $c;
        }
        self::assertSame(CoverageOrigin::Human, $byRef['stock.lot_serial']->getOrigin(), 'human assertion kept');
        self::assertSame(CoverageDegree::Complete, $byRef['stock.lot_serial']->getDegree());
        self::assertSame(CoverageOrigin::Llm, $byRef['stock.expiry_dates']->getOrigin());
        self::assertSame(0.8, $byRef['stock.expiry_dates']->getConfidence());
        self::assertArrayNotHasKey('stock.barcode', $byRef, 'below min confidence');

        // already classified: skipped unless --reclassify
        $this->exec('app:classify:modules', ['--module' => ['acmestock']]);
        self::assertCount(1, $calls);
        $this->exec('app:classify:modules', ['--module' => ['acmestock'], '--reclassify' => true]);
        self::assertCount(2, $calls);
    }

    public function testRefusalAndEmptyReferential(): void
    {
        self::bootKernel();
        $this->resetSchema();
        static::getContainer()->set(ModuleClassifier::class, new class implements ModuleClassifier {
            public function classify(string $moduleText, array $referential): array
            {
                return ['features' => [], 'refused' => true, 'usage' => ['input' => 10, 'output' => 0, 'cache_read' => 0]];
            }
        });
        $this->exec('app:classify:modules', [], Command::FAILURE);

        $this->exec('app:features:import');
        $this->exec('app:collect:descriptors', ['paths' => [__DIR__.'/../fixtures/workspace/custom']]);
        $modules = static::getContainer()->get(ModuleRepository::class);
        $modules->findOneByKey('acmestock')->setDescription(str_repeat('Stock management with lots. ', 4));
        static::getContainer()->get('doctrine')->getManager()->flush();
        $display = $this->exec('app:classify:modules');
        self::assertMatchesRegularExpression('/Refus du modèle\s+1/', $display);
    }

    public function testFeaturePagesShowContextModulesAndProposals(): void
    {
        $client = static::createClient();
        $em = $this->resetSchema();
        $app = new Application($client->getKernel());
        (new CommandTester($app->find('app:features:import')))->execute([]);
        (new CommandTester($app->find('app:collect:descriptors')))->execute(['paths' => [__DIR__.'/../fixtures/workspace/custom']]);
        $features = static::getContainer()->get(FeatureRepository::class);
        $modules = static::getContainer()->get(ModuleRepository::class);
        $stock = $modules->findOneByKey('acmestock');
        $c = new Coverage($stock, $features->findOneByRef('stock.expiry_dates'), CoverageDegree::Complete, CoverageOrigin::Llm);
        $c->setConfidence(0.8);
        $stock->addCoverage($c);
        $em->persist($c);
        $base = $modules->findOneByKey('acmebase');
        $a = new Coverage($base, $features->findOneByRef('stock.expiry_dates'), CoverageDegree::Announced, CoverageOrigin::Human);
        $base->addCoverage($a);
        $em->persist($a);
        $pr = new \App\Entity\CoreProposal('Dolibarr/dolibarr', 4242);
        $pr->setTitle('NEW Expiry dates alerts on batches')->setState('closed_unmerged')->setFeatureLike(true)->setUrl('https://github.example/pr/4242');
        $em->persist($pr);
        $user = new \App\Entity\User('u@acme.example', 'U');
        $em->persist($user);
        $em->flush();
        $client->loginUser($user);

        $client->request('GET', '/features/stock.expiry_dates');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Dates de péremption');
        $body = $client->getCrawler()->filter('body')->text();
        self::assertStringContainsString('Suivi par lot et numéro de série', $body, 'depends on');
        self::assertStringContainsString('Même domaine : ', $body, 'same domain: a link to the list'); // RM4116
        self::assertStringContainsString('1 module(s) de', $body);
        self::assertStringContainsString('classement auto · 80 %', $body);
        self::assertStringContainsString('AcmeBase', $body, 'announced');
        self::assertStringContainsString('4242', $body, 'matching core PR');

        $client->request('GET', '/features/stock.lot_serial');
        self::assertStringContainsString('nécessaire à', $client->getCrawler()->filter('body')->text());
        self::assertSelectorTextContains('table', 'Dates de péremption');

        $client->request('GET', '/features/stock.logistics');
        self::assertSelectorTextContains('body', 'aucun module connu ne l\'implémente');

        $client->request('GET', '/features/graph?type=includes&domain=stock&per_page=10');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.count', '5 relation(s)');
        $client->request('GET', '/features/graph');
        self::assertSelectorTextContains('.count', '35 relation(s)'); // 34 of the referential + 1 declared by the acmestock features.yml

        $client->request('GET', '/features?f[domain]=crm&per_page=100');
        self::assertSelectorTextContains('.count', '19 fonctionnalité(s)');
    }
}

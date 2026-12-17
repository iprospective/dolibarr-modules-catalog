<?php

namespace App\Tests\Classification;

use App\Entity\Coverage;
use App\Entity\Feature;
use App\Entity\Module;
use App\Entity\User;
use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use App\Enum\FeatureLinkType;
use App\Repository\FeatureRepository;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class FeatureGroupingTest extends DatabaseTestCase
{
    public function testBlocksClassesRelationsAndPages(): void
    {
        $client = static::createClient();
        $em = $this->resetSchema();
        $app = new Application($client->getKernel());

        $make = static function (string $moduleKey, string $ref, string $fr, string $en) use ($em): Feature {
            $m = $em->getRepository(Module::class)->findOneBy(['moduleKey' => $moduleKey]) ?? new Module($moduleKey, '', ucfirst($moduleKey));
            $em->persist($m);
            $f = (new Feature($ref, $fr))->setLabelEn($en)->setOrigin(Feature::ORIGIN_EXTRACTED)->setSourceModule($m);
            $em->persist($f);
            $c = new Coverage($m, $f, CoverageDegree::Complete, CoverageOrigin::Llm);
            $m->addCoverage($c);
            $em->persist($c);

            return $f;
        };
        $make('darka', 'x.darka.dark', 'Thème sombre pour l\'interface', 'Dark theme for the interface');
        $make('darkb', 'x.darkb.dark', 'Mode sombre de l\'interface', 'Dark mode for the interface');
        $make('lightc', 'x.lightc.light', 'Thème clair pour l\'interface', 'Light theme for the interface');
        $make('other', 'x.other.sms', 'Envoi de SMS', 'Send SMS');
        $em->flush();

        $dir = sys_get_temp_dir().'/group-'.bin2hex(random_bytes(4));
        try {
            $export = new CommandTester($app->find('app:features:block-export'));
            $export->execute(['dir' => $dir, '--min-score' => '0.05', '--edge-score' => '0.1']);
            $export->assertCommandIsSuccessful();
            $blocks = json_decode((string) file_get_contents($dir.'/blocks-001.json'), true);
            $refs = array_column($blocks[0]['features'], 'ref');
            sort($refs);
            self::assertSame(['x.darka.dark', 'x.darkb.dark', 'x.lightc.light'], $refs, 'the SMS feature, similar to nothing, stays alone');

            // similarity degree stored for the pages
            $features = static::getContainer()->get(FeatureRepository::class);
            self::assertNotEmpty($features->similar($features->findOneByRef('x.darka.dark')));

            file_put_contents($dir.'/r.json', json_encode([[
                'block' => 1,
                'classes' => [
                    ['label_fr' => 'Thème sombre', 'label_en' => 'Dark theme', 'description' => 'Affiche l\'interface en couleurs sombres.', 'members' => ['x.darka.dark', 'x.darkb.dark'], 'referential' => null],
                    ['label_fr' => 'Thème clair', 'label_en' => 'Light theme', 'description' => 'Capacité : thème clair', 'members' => ['x.lightc.light', 'x.darka.dark'], 'referential' => null],
                ],
                'relations' => [
                    ['from' => 0, 'to' => 1, 'type' => 'alternative_to', 'confidence' => 0.8],
                    ['from' => 0, 'to' => 1, 'type' => 'overlaps', 'confidence' => 0.2],
                    ['from' => 1, 'to' => 0, 'type' => 'overlaps', 'confidence' => 0.9],
                ],
            ]]));
            $import = new CommandTester($app->find('app:features:group-import'));
            $import->execute(['files' => [$dir.'/r.json']]);
            $import->assertCommandIsSuccessful();
            $display = $import->getDisplay();
            self::assertMatchesRegularExpression('/nouvelles fonctionnalités regroupées\s+1/', $display);
            self::assertMatchesRegularExpression('/Formulations rattachées à une classe\s+2/', $display);
            self::assertMatchesRegularExpression('#en double\s+0 / 1#', $display, 'a ref listed twice is kept in its first class only');
            self::assertMatchesRegularExpression('/Relations ajoutées entre classes\s+2/', $display);

            $em->clear();
            $dark = $features->findOneByRef('g.dark_theme');
            self::assertTrue($dark->isGrouped());
            self::assertSame('Affiche l\'interface en couleurs sombres.', $dark->getDescription());
            self::assertSame($dark->getId(), $features->findOneByRef('x.darkb.dark')->getCanonical()->getId());
            self::assertNull($features->findOneByRef('x.lightc.light')->getCanonical(), 'one-member class: no canonical');
            $link = $dark->getLinks()->first();
            self::assertSame(FeatureLinkType::AlternativeTo, $link->getType());
            self::assertSame(['llm', 0.8], [$link->getOrigin(), $link->getConfidence()]);

            // a confirmed membership is kept by a regrouping that would undo it
            $member = $features->findOneByRef('x.darkb.dark');
            $member->setCanonicalConfirmed(true);
            $em->flush();
            file_put_contents($dir.'/r2.json', json_encode([['block' => 1, 'classes' => [['label_fr' => 'X', 'label_en' => 'X', 'members' => ['x.darkb.dark']], ['label_fr' => 'Y', 'label_en' => 'Y', 'members' => ['x.darka.dark']]], 'relations' => []]]));
            $import->execute(['files' => [$dir.'/r2.json']]);
            $em->clear();
            self::assertNotNull($features->findOneByRef('x.darkb.dark')->getCanonical());
        } finally {
            (new Filesystem())->remove($dir);
        }

        $user = new User('u@acme.example', 'U');
        $em->persist($user);
        $em->flush();
        $client->loginUser($user);
        $client->request('GET', '/features/classes');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Thème sombre');
        // column filters and sort, as on the other lists
        $client->request('GET', '/features/classes?f[label]=sombre&f[modules]=yes&sort=label&dir=asc');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Thème sombre');
        self::assertSelectorExists('a[href*="/features/graph"]'); // dependencies: a link on the page, no longer in the menu
        $client->request('GET', '/features/classes?f[label]=introuvable');
        self::assertSelectorTextContains('table', 'Aucune classe pour ces filtres');
        $client->request('GET', '/features/classes?f[min]=20');
        self::assertSelectorTextNotContains('table', 'Thème sombre');
        $client->request('GET', '/features/g.dark_theme');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Formulations regroupées dans cette classe');
        self::assertSelectorTextContains('body', 'Mode sombre de l\'interface');
        self::assertSelectorTextContains('body', 'Darkb'); // module implementing the class through its member
        self::assertSelectorTextContains('#feature-context, [data-list="feature-context"] tbody', 'recoupe'); // regression: the overlaps relation crashed the page
        $client->request('GET', '/features/x.darkb.dark');
        self::assertSelectorTextContains('body', 'Formulation regroupée dans la classe');
        self::assertSelectorTextContains('body', 'Fonctionnalités proches (similarité textuelle)');
    }

    public function testAClassLeftEmptyHandsItsLinksToTheNewClassOfItsMembers(): void
    {
        $client = static::createClient();
        $em = $this->resetSchema();
        $app = new Application($client->getKernel());
        $old = (new Feature('g.old_dark', 'Ancienne classe sombre'))->setOrigin(Feature::ORIGIN_GROUPED);
        $em->persist($old);
        foreach (['x.a.dark' => 'Thème sombre', 'x.b.dark' => 'Mode sombre'] as $ref => $fr) {
            $em->persist((new Feature($ref, $fr))->setOrigin(Feature::ORIGIN_EXTRACTED)->setCanonical($old));
        }
        $em->persist($hook = new \App\Entity\DolibarrHook('printCommonFooter'));
        $em->persist(new \App\Entity\FeatureHook($old, $hook));
        $em->flush();

        $dir = sys_get_temp_dir().'/dmc-group-'.bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            // judged again, the two members are not the same thing: the old class is left empty
            file_put_contents($dir.'/r.json', json_encode([['block' => 1, 'classes' => [
                ['label_fr' => 'Thème sombre', 'label_en' => 'Dark theme', 'description' => 'x', 'members' => ['x.a.dark'], 'referential' => null],
                ['label_fr' => 'Mode sombre', 'label_en' => 'Dark mode', 'description' => 'x', 'members' => ['x.b.dark'], 'referential' => null],
            ], 'relations' => []]]));
            $import = new CommandTester($app->find('app:features:group-import'));
            $import->execute(['files' => [$dir.'/r.json']]);
            $import->assertCommandIsSuccessful();
            self::assertMatchesRegularExpression('/Liens repris des regroupements vidés\s+1/', $import->getDisplay());
        } finally {
            (new Filesystem())->remove($dir);
        }
        $em->clear();
        $features = static::getContainer()->get(FeatureRepository::class);
        self::assertNull($features->findOneByRef('g.old_dark'), 'the empty class is removed');
        $links = $em->getRepository(\App\Entity\FeatureHook::class)->findAll();
        self::assertCount(1, $links, 'its hook link is not lost in the cascade');
        self::assertContains($links[0]->getFeature()->getRef(), ['x.a.dark', 'x.b.dark'], 'moved onto one of its former members');
    }
}

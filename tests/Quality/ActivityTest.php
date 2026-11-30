<?php

namespace App\Tests\Quality;

use App\Entity\Editor;
use App\Entity\Module;
use App\Entity\ModuleContribution;
use App\Entity\ModuleRelease;
use App\Entity\ModuleSource;
use App\Entity\Person;
use App\Entity\StatusDecision;
use App\Entity\User;
use App\Enum\SourceType;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;

/** RM3941: lifecycle of the modules, score and activity of the editors and contributors. */
final class ActivityTest extends DatabaseTestCase
{
    private KernelBrowser $client;
    private const ORIGIN = ['HTTP_ORIGIN' => 'http://localhost'];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $em = $this->resetSchema();
        $em->persist($acme = new Editor('acme', 'Acme'));
        $em->persist($gone = new Editor('gone', 'Gone Ltd'));
        $em->persist($core = (new Module('product', 'modProduct', 'Produits'))->setCore(true));
        $core->addRelease(new ModuleRelease($core, '24.0.1'));
        // Acme: a living module, and an old one that a better module replaced
        $em->persist($new = (new Module('acmenew', 'modAcmeNew', 'Acme New'))->setEditor($acme)->setLicense('GPL-3.0'));
        $new->addRelease((new ModuleRelease($new, '2.0'))->setDolibarrMin('22.0')->setDolibarrMax('24.0')->setReleasedAt(new \DateTimeImmutable('-2 months')));
        $em->persist($old = (new Module('acmeold', 'modAcmeOld', 'Acme Old'))->setEditor($acme));
        $old->addRelease((new ModuleRelease($old, '1.0'))->setDolibarrMin('9.0')->setDolibarrMax('12.0')->setReleasedAt(new \DateTimeImmutable('-6 years')));
        // a stable one: nothing for 2 years, still compatible
        $em->persist($stable = (new Module('acmestable', 'modAcmeStable', 'Acme Stable'))->setEditor($acme));
        $stable->addRelease((new ModuleRelease($stable, '1.4'))->setDolibarrMin('20.0')->setDolibarrMax('23.0')->setReleasedAt(new \DateTimeImmutable('-2 years')));
        // Gone Ltd: its only module says it is no longer maintained, nothing for years
        $em->persist($dead = (new Module('gonemod', 'modGoneMod', 'Gone Mod'))->setEditor($gone)->setDescription('This module is no longer maintained.'));
        $dead->addRelease((new ModuleRelease($dead, '0.9'))->setDolibarrMin('8.0')->setReleasedAt(new \DateTimeImmutable('-5 years')));
        // a module whose repository says it is now in the core: only a hint for the administrators
        $em->persist($merged = (new Module('gonecore', 'modGoneCore', 'Gone Core'))->setEditor($gone));
        $src = new ModuleSource($merged, SourceType::Github, 'https://github.com/gone/core#core/modules/modGoneCore.class.php');
        $src->record(['repo_description' => 'Now integrated into Dolibarr core since v17', 'pushed_at' => (new \DateTimeImmutable('-4 years'))->format(DATE_ATOM)]);
        $merged->addSource($src);
        // a contributor of Acme, last commit 2 years ago
        $em->persist($alice = new Person('Alice', 'alice'));
        $em->persist((new ModuleContribution($alice, $old))->record(30, new \DateTimeImmutable('-8 years'), new \DateTimeImmutable('-2 years')));
        $hasher = static::getContainer()->get('security.user_password_hasher');
        $admin = (new User('admin@x.org', 'admin'))->setRoles(['ROLE_ADMIN']);
        $admin->setPassword($hasher->hashPassword($admin, 'whatever password'));
        $em->persist($admin);
        $em->flush();
    }

    private function em(): \Doctrine\ORM\EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function compute(): string
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:quality:compute'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $this->em()->clear();

        return $tester->getDisplay();
    }

    private function module(string $key): Module
    {
        return $this->em()->getRepository(Module::class)->findOneBy(['moduleKey' => $key]);
    }

    private function editor(string $slug): Editor
    {
        return $this->em()->getRepository(Editor::class)->findOneBy(['slug' => $slug]);
    }

    private function post(string $page, string $form, array $data): void
    {
        $crawler = $this->client->request('GET', $page);
        $token = $crawler->filter($form.' input[name=_token]')->attr('value');
        $this->client->request('POST', $crawler->filter($form)->attr('action'), ['_token' => $token] + $data, [], self::ORIGIN);
    }

    public function testComputedLifecyclesAndActivities(): void
    {
        $display = $this->compute();
        self::assertStringContainsString('Contributeurs', $display);
        self::assertSame('active', $this->module('acmenew')->getLifecycle());
        self::assertSame('abandoned', $this->module('acmeold')->getLifecycle());
        self::assertSame('stable', $this->module('acmestable')->getLifecycle());
        self::assertSame('abandoned', $this->module('gonemod')->getLifecycle());
        self::assertSame('abandon annoncé dans sa description', $this->module('gonemod')->getLifecycleReason());
        self::assertSame('abandoned', $this->module('gonecore')->getLifecycle(), '"integrated into the core" is never set automatically');
        self::assertNull($this->module('product')->getLifecycle(), 'the core is not concerned');

        self::assertSame('active', $this->editor('acme')->getActivity());
        self::assertSame('stopped', $this->editor('gone')->getActivity());
        self::assertSame(3, $this->editor('acme')->getScoredModules());
        self::assertNotNull($this->editor('acme')->getQualityScore());
        $alice = $this->em()->getRepository(Person::class)->findOneBy(['login' => 'alice']);
        self::assertSame('slowing', $alice->getActivity());
        self::assertNotNull($alice->getQualityScore());

        // the pages
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['email' => 'admin@x.org']));
        $this->client->request('GET', '/modules/gonecore');
        self::assertSelectorTextContains('#cycle-de-vie', 'intégration au cœur', 'the hint is shown to the administrators');
        $this->client->request('GET', '/editors/gone');
        self::assertSelectorTextContains('h1 .status', 'Arrêté');
        self::assertSelectorExists('#note .score');
        $this->client->request('GET', '/modules?f[lifecycle]=stable');
        self::assertSelectorTextContains('table[data-columns=modules] tbody', 'Acme Stable');
        self::assertSelectorTextNotContains('table[data-columns=modules] tbody', 'Acme New');
        $this->client->request('GET', '/editors?f[activity]=stopped');
        self::assertSelectorTextContains('table tbody', 'Gone Ltd');
        self::assertSelectorTextNotContains('table tbody', 'Acme');
        $this->client->request('GET', '/qualite');
        self::assertSelectorExists('#cycle-de-vie');
        self::assertSelectorExists('#reputation');
    }

    public function testTheSizeOfTheCatalogueCountsForAnEditor(): void
    {
        self::assertEqualsWithDelta(3.0, \App\Quality\ReputationScorer::volumePoints(1), 0.1);
        self::assertEqualsWithDelta(10.5, \App\Quality\ReputationScorer::volumePoints(10), 0.1);
        self::assertSame(15.0, \App\Quality\ReputationScorer::volumePoints(80));
        self::assertSame(0.0, \App\Quality\ReputationScorer::volumePoints(0));

        // the same module, once for "Solo", ten times for "Many": same average quality
        $em = $this->em();
        $em->persist($solo = new Editor('solo', 'Solo'));
        $em->persist($many = new Editor('many', 'Many'));
        foreach ([[$solo, 1], [$many, 10]] as [$editor, $n]) {
            for ($i = 1; $i <= $n; ++$i) {
                $key = $editor->getSlug().$i;
                $em->persist($m = (new Module($key, 'mod'.ucfirst($key), 'Same '.$key))->setEditor($editor)->setLicense('GPL-3.0'));
                $m->addRelease((new ModuleRelease($m, '1.0'))->setDolibarrMin('20.0')->setDolibarrMax('24.0')->setReleasedAt(new \DateTimeImmutable('-1 month')));
            }
        }
        $em->flush();
        $this->compute();
        self::assertGreaterThan($this->editor('solo')->getQualityScore(), $this->editor('many')->getQualityScore());
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['email' => 'admin@x.org']));
        $this->client->request('GET', '/editors/many');
        self::assertSelectorTextContains('#note h2', '10,5/15 pour le nombre de modules');
        self::assertSelectorExists('#note + * table, main table a.score', 'its modules with their score');
        // the score of the editor in the list of modules, and sorted by it
        $this->client->request('GET', '/modules?sort=editor_score&dir=desc&scope=all');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table[data-columns=modules] tbody tr:first-child', 'Same many');
        self::assertSelectorExists('table[data-columns=modules] tbody tr:first-child a.score[href$="/editors/many#note"]');
    }

    public function testTheBestModulesMakeTheScoreOfAnEditor(): void
    {
        // "Solo": one good recent module; "Legacy": the same, plus six old abandoned ones
        $em = $this->em();
        $em->persist($solo = new Editor('solo', 'Solo'));
        $em->persist($legacy = new Editor('legacy', 'Legacy'));
        foreach ([$solo, $legacy] as $editor) {
            $key = $editor->getSlug().'good';
            $em->persist($m = (new Module($key, 'mod'.ucfirst($key), 'Good '.$key))->setEditor($editor)->setLicense('GPL-3.0')->setDescription(str_repeat('Une description détaillée du module. ', 4)));
            $m->addRelease((new ModuleRelease($m, '3.0'))->setDolibarrMin('22.0')->setDolibarrMax('24.0')->setReleasedAt(new \DateTimeImmutable('-1 month')));
        }
        for ($i = 1; $i <= 6; ++$i) {
            $em->persist($m = (new Module('legacyold'.$i, 'modLegacyOld'.$i, 'Old '.$i))->setEditor($legacy));
            $m->addRelease((new ModuleRelease($m, '0.1'))->setDolibarrMin('6.0')->setDolibarrMax('8.0')->setReleasedAt(new \DateTimeImmutable('-9 years')));
        }
        $em->flush();
        $this->compute();
        self::assertSame('abandoned', $this->module('legacyold1')->getLifecycle());
        $solo = $this->editor('solo')->getQualityScore();
        $legacy = $this->editor('legacy')->getQualityScore();
        // old abandoned modules hardly lower the score made by the good one (the catalogue size even adds points)
        self::assertGreaterThanOrEqual($solo - 3, $legacy, sprintf('solo %d, legacy %d', $solo, $legacy));
    }

    public function testAGoodEndDoesNotPenaliseTheEditor(): void
    {
        $this->compute();
        $before = $this->editor('acme')->getQualityScore();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['email' => 'admin@x.org']));

        // an unknown successor is refused
        $this->post('/modules/acmeold', 'form[action$="/cycle-de-vie"]', ['lifecycle' => 'replaced', 'replaced_by' => 'nothing']);
        self::assertSame('abandoned', $this->module('acmeold')->getLifecycle());

        // replaced by Acme New (given as the URL of its page)
        $this->post('/modules/acmeold', 'form[action$="/cycle-de-vie"]', ['lifecycle' => 'replaced', 'replaced_by' => 'http://localhost/modules/acmenew', 'note' => 'réécrit en 2.0']);
        self::assertResponseRedirects();
        $old = $this->module('acmeold');
        self::assertSame('replaced', $old->getLifecycle());
        self::assertSame('acmenew', $old->getReplacedBy()->getModuleKey());
        self::assertTrue($old->isLifecycleDecided());

        // the decision is kept by key, and applied again by every computation
        $this->compute();
        self::assertSame('replaced', $this->module('acmeold')->getLifecycle());
        self::assertSame('réécrit en 2.0', $this->module('acmeold')->getLifecycleReason());
        self::assertGreaterThanOrEqual($before, $this->editor('acme')->getQualityScore(), 'an obsolete module (abandoned or replaced) is judged without its obsolescence');
        $this->client->request('GET', '/modules/acmeold');
        self::assertSelectorTextContains('.notice', 'Acme New');
        $this->client->request('GET', '/modules/acmenew');
        self::assertSelectorTextContains('#cycle-de-vie', 'Remplace : Acme Old');

        // integrated into the core: even a small bonus
        $this->post('/modules/acmeold', 'form[action$="/cycle-de-vie"]', ['lifecycle' => 'core']);
        $this->compute();
        self::assertSame('core', $this->module('acmeold')->getLifecycle());
        self::assertNull($this->module('acmeold')->getReplacedBy());

        // back to the computed status
        $this->post('/modules/acmeold', 'form[action$="/cycle-de-vie"]', ['lifecycle' => 'auto']);
        self::assertSame('abandoned', $this->module('acmeold')->getLifecycle());
        self::assertSame(0, $this->em()->getRepository(StatusDecision::class)->count([]));
    }

    public function testAnAdministratorDecidesTheActivityOfAnEditorOrAContributor(): void
    {
        $this->compute();
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['email' => 'admin@x.org']));
        $this->post('/editors/acme', '#note form', ['activity' => 'stopped', 'note' => 'société fermée en 2026']);
        $this->compute();
        self::assertSame('stopped', $this->editor('acme')->getActivity());
        self::assertSame('société fermée en 2026', $this->editor('acme')->getActivityReason());
        self::assertTrue($this->editor('acme')->isActivityDecided());

        $alice = $this->em()->getRepository(Person::class)->findOneBy(['login' => 'alice']);
        $this->post('/people/'.$alice->getId(), '#note form', ['activity' => 'active']);
        $this->compute();
        $decision = $this->em()->getRepository(StatusDecision::class)->findOneBy(['targetType' => 'person']);
        self::assertSame('login:alice', $decision->getTargetKey());
        self::assertSame('active', $this->em()->getRepository(Person::class)->findOneBy(['login' => 'alice'])->getActivity());

        // a forged request changes nothing
        $this->client->request('POST', '/admin/editors/acme/activite', ['_token' => 'forged', 'activity' => 'active'], [], ['HTTP_ORIGIN' => 'https://evil.example']);
        $this->em()->clear();
        self::assertSame('stopped', $this->editor('acme')->getActivity());
    }

    public function testTheTestVerdictIsKeptByKey(): void
    {
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['email' => 'admin@x.org']));
        $this->post('/modules/acmestable', 'form[action$="/test"]', ['verdict' => 'test']);
        // the catalogue is reloaded: the flag is lost, the decision is not
        $this->em()->getConnection()->executeStatement("UPDATE module SET test_flag = NULL WHERE module_key = 'acmestable'");
        $tester = new CommandTester((new Application(self::$kernel))->find('app:catalog:flag-tests'));
        $tester->execute([]);
        $this->em()->clear();
        self::assertSame('admin:test', $this->module('acmestable')->getTestFlag());
    }
}

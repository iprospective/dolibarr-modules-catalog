<?php

namespace App\Tests\Controller;

use App\Entity\Module;
use App\Entity\ModuleSource;
use App\Entity\User;
use App\Enum\SourceType;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;

final class AccountAndDashboardTest extends DatabaseTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->resetSchema();
        $github = static function (Module $m, string $repo, bool $fork = false) use ($em) {
            $s = new ModuleSource($m, SourceType::Github, 'https://github.com/'.$repo.'#core/modules/'.$m->getClassName().'.class.php');
            $s->record($fork ? ['fork' => true, 'fork_parent' => 'acme/x'] : []);
            $m->getSources()->add($s);
            $em->persist($s);
        };
        // the ModuleBuilder template, copied in two Dolibarr copies: a template, not a module
        $em->persist($template = (new Module('mymodule', 'modMyModule', 'myModule'))->setDescription('Description of module myModule'));
        $github($template, 'someone/dolibarr', false);
        $github($template, 'other/dolibarr-develop', false);
        // a test module, and a real module whose name looks like a test one (custom description)
        $em->persist($test = (new Module('test', 'modTest', 'Test'))->setDescription('TestDescription'));
        $github($test, 'student/erp');
        $em->persist($real = (new Module('monmodule', 'modMonModule', 'MonModule'))->setDescription('Gestion d\'un cabinet dentaire'));
        $github($real, 'dts/doliforge');
        // a real module published by 3 repositories, 2 of them forks
        $em->persist($popular = (new Module('acmestock', 'modAcmeStock', 'Acme Stock'))->setDescription('Stock avancé'));
        $github($popular, 'acme/acmestock');
        $github($popular, 'fan1/acmestock', true);
        $github($popular, 'fan2/acmestock', true);
        $em->persist((new User('admin@acme.example', 'Admin'))->setRoles(['ROLE_ADMIN']));
        $em->persist(new User('user@acme.example', 'User'));
        $em->flush();
    }

    private function login(string $email): void
    {
        $this->client->loginUser(static::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['email' => $email]));
    }

    public function testTestModulesAreFlaggedListedApartAndNotCounted(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:catalog:flag-tests'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('2 module(s) changé(s)', $tester->getDisplay());

        $this->login('user@acme.example');
        $crawler = $this->client->request('GET', '/');
        self::assertSelectorTextContains('.kpi', '2', 'only MonModule and Acme Stock are counted');
        // the most forked panel
        self::assertSelectorTextContains('main', 'Les modules les plus forkés');
        $forked = $crawler->filter('section')->reduce(static fn ($s) => str_contains($s->text(), 'les plus forkés'));
        self::assertStringContainsString('Acme Stock', $forked->text());
        self::assertStringNotContainsString('myModule', $forked->text(), 'a template is not a popular module');

        $this->client->request('GET', '/modules');
        self::assertSelectorTextNotContains('table', 'myModule');
        $this->client->request('GET', '/modules?scope=tests');
        self::assertSelectorTextContains('table', 'myModule');
        self::assertSelectorTextContains('table', 'Test');
        self::assertSelectorTextNotContains('table', 'MonModule');
        $crawler = $this->client->request('GET', '/modules?sort=repos&dir=desc');
        self::assertSame('Acme Stock', trim($crawler->filter('tbody tr td a')->first()->text()));
        self::assertStringContainsString('(2 f.)', $crawler->filter('tbody tr')->first()->text());

        // an administrator decides: the detection then never overrides the decision
        $this->login('admin@acme.example');
        $crawler = $this->client->request('GET', '/modules/monmodule');
        $form = $crawler->filter('.page-tools form[action$="/test"]');
        $this->client->request('POST', '/admin/modules/monmodule/test', ['_token' => $form->filter('input[name=_token]')->attr('value'), 'verdict' => 'test'], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/modules/monmodule');
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'module de test ou modèle');
        $tester->execute([]);
        self::assertStringContainsString('0 module(s) changé(s)', $tester->getDisplay());
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();
        self::assertSame('admin:test', $em->getRepository(Module::class)->findOneBy(['moduleKey' => 'monmodule'])->getTestFlag());

        // reserved to administrators
        $this->login('user@acme.example');
        $this->client->request('POST', '/admin/modules/monmodule/test', ['verdict' => 'real']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAccountSettingsChooseThePanelsAndTheGravatar(): void
    {
        $this->login('user@acme.example');
        $crawler = $this->client->request('GET', '/');
        $img = $crawler->filter('header img.avatar')->attr('src');
        self::assertSame('https://gravatar.com/avatar/'.hash('sha256', 'user@acme.example').'?s=48&d=mp', $img);
        self::assertCount(1, $crawler->filter('header details.account-menu a[href="/compte"]'));
        self::assertCount(1, $crawler->filter('header details.account-menu a[href="/logout"]'), 'logout in the menu of the pill');
        self::assertSame('Déconnexion', $crawler->filter('header a.logout-button[href="/logout"]')->attr('title'), 'and as an icon next to it');
        self::assertCount(8, $crawler->filter('.grid2 > section'), 'all panels by default');
        // RM3946: a link to the whole list under the panels, the Dolibear and his words, the menu button
        self::assertGreaterThanOrEqual(8, $crawler->filter('.grid2 > section p.more-links')->count(), 'every panel links to its full list');
        self::assertCount(1, $crawler->filter('header button.nav-toggle[aria-controls="main-nav"]'));
        self::assertCount(1, $crawler->filter('#dolibear[aria-hidden="true"]'));
        self::assertSelectorNotExists('#dolibear-words', 'the names are not in the page');
        $this->client->request('GET', $crawler->filter('#dolibear')->attr('data-words'));
        $words = json_decode($this->client->getResponse()->getContent(), true);
        self::assertSame(['modules', 'editors', 'people', 'features', 'proposals'], array_keys($words));
        self::assertGreaterThan(0, $crawler->filter('[data-bear="modules"]')->count());
        // breadcrumb on the left, tools of the page on the right
        self::assertSame('Dashboard', $crawler->filter('nav.breadcrumb [aria-current]')->text());
        self::assertSame('/compte#panneaux', $crawler->filter('.page-tools a')->attr('href'));
        $crawler = $this->client->request('GET', '/modules/acmestock');
        self::assertSame('Dashboard › Modules › Acme Stock', preg_replace('/\s+/', ' ', trim($crawler->filter('nav.breadcrumb')->text())));
        self::assertSame('/modules', $crawler->filter('nav.breadcrumb a')->eq(1)->attr('href'));
        $crawler = $this->client->request('GET', '/modules');
        self::assertSame('Dashboard › Modules', preg_replace('/\s+/', ' ', trim($crawler->filter('nav.breadcrumb')->text())), 'a section page is not repeated');
        self::assertStringContainsString('Dépendances entre modules', $crawler->filter('.page-tools')->text());
        $crawler = $this->client->request('GET', '/');

        $crawler = $this->client->request('GET', '/compte');
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['display_name'] = 'Jeanne';
        $form['gravatar']->untick();
        foreach ($form['panels'] as $box) {
            \in_array($box->availableOptionValues()[0], ['forked', 'gaps'], true) ? $box->tick() : $box->untick();
        }
        $this->client->submit($form, [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/compte');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash', 'Réglages enregistrés');

        $crawler = $this->client->request('GET', '/');
        self::assertSame(['Les plus demandées, sans aucun module', 'Les modules les plus forkés'], $crawler->filter('.grid2 > section h2')->each(static fn ($h) => $h->text()));
        self::assertStringStartsWith('data:image/svg+xml', $crawler->filter('header img.avatar')->attr('src'), 'no call to gravatar.com');
        self::assertSelectorTextContains('header', 'Jeanne');
    }
}

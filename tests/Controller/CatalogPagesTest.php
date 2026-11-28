<?php

namespace App\Tests\Controller;

use App\Entity\User;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class CatalogPagesTest extends DatabaseTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->resetSchema();

        $user = new User('admin@acme.example', 'Admin');
        $user->setRoles(['ROLE_ADMIN']);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, 'correct horse battery'));
        $em->persist($user);
        // a store-only module: its key contains a hyphen (regression: the list crashed generating its link)
        $store = new \App\Entity\Module('dolistore-77', '', 'Acme Store Only');
        $store->setCategory('CRM')->setPriceEur(10.0)->setEditorName('Acme Example');
        $em->persist($store);
        $em->flush();

        $tester = new CommandTester((new Application($this->client->getKernel()))->find('app:collect:descriptors'));
        $tester->execute(['paths' => [__DIR__.'/../fixtures/workspace']]);
        (new CommandTester((new Application($this->client->getKernel()))->find('app:editors:build')))->execute([]);
    }

    public function testAnonymousBrowsesThePublicCatalogueButNotTheAccount(): void
    {
        // the site is public (RM3925)
        foreach (['/', '/modules', '/features', '/modules/graph', '/modules/acmestock', '/editors', '/core-proposals', '/who', '/people'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }
        $this->client->request('GET', '/compte');
        self::assertResponseRedirects('/login');
    }

    public function testLoginThenBrowseCatalogue(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Se connecter', ['_username' => 'admin@acme.example', '_password' => 'correct horse battery']);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Catalogue des modules Dolibarr'); // home page with figures
        self::assertSelectorTextContains('.kpis', 'modules externes');
        $this->client->request('GET', '/modules');
        self::assertSelectorTextContains('h1', 'Modules');
        self::assertSelectorTextContains('table', 'AcmeStock');
        self::assertSelectorTextNotContains('table', 'Product', 'core modules hidden by default');

        $this->client->request('GET', '/modules?sort=repos&dir=desc');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/modules?scope=tests');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/modules?scope=core');
        self::assertSelectorTextContains('table', 'Product');

        $this->client->request('GET', '/modules?q=acmebase');
        self::assertSelectorTextContains('.count', '1 module(s)');

        $this->client->request('GET', '/modules/acmestock');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Suivi par lot');
        self::assertSelectorTextContains('body', 'non catalogué'); // modStock / modExpedition / modOldStock

        $this->client->request('GET', '/modules/acmebase');
        self::assertSelectorTextContains('body', 'AcmeStock'); // dependents

        $this->client->request('GET', '/modules/graph');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.count', 'relation');

        $this->client->request('GET', '/features?f[origin]=manifest');
        self::assertSelectorTextContains('.count', '2 fonctionnalité');

        $this->client->request('GET', '/features/acmestock.lot_expiry');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Suivi par lot'); // depends_on link

        $this->client->request('GET', '/modules?scope=all');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Acme Store Only');
        $this->client->request('GET', '/modules/dolistore-77');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Acme Store Only');

        $this->client->request('GET', '/editors');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Acme Example');

        $this->client->request('GET', '/modules?editor=acme-example&scope=all');
        self::assertSelectorTextContains('.count', '3 module(s)');
        $this->client->request('GET', '/editors/acme-example');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Acme Example');
        self::assertSelectorTextContains('body', 'https://acme.example');
        self::assertSelectorTextContains('body', 'Scan code-barre'); // referential feature covered by one of its modules (catalog_ref)
        self::assertSelectorTextContains('body', 'Acme Store Only');
        $this->client->request('GET', '/editors/nobody');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/core-proposals?f[type]=fix');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Cœur de Dolibarr');
        foreach (['f[nature]=pr_unmerged&f[type]=feature&sort=thumbs&dir=desc', 'f[nature]=pr_merged&f[year]=2025', 'f[nature]=issue_open&f[thumbs]=5&f[author]=x&f[title]=y', 'f[nature]=bogus&sort=bogus'] as $qs) {
            $this->client->request('GET', '/core-proposals?'.$qs);
            self::assertResponseIsSuccessful($qs);
        }

        // editors: column filters and sort
        $this->client->request('GET', '/editors?f[name]=acme&f[website]=yes&f[min]=1&sort=name&dir=asc');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('tr.filter-row');
        $this->client->request('GET', '/editors?f[name]=introuvable');
        self::assertSelectorTextContains('table', 'Aucun éditeur pour ces filtres');

        // the dependency graphs left the menu: reached from their list, which stays highlighted
        $this->client->request('GET', '/modules');
        self::assertSelectorExists('main a[href$="/modules/graph"]');
        self::assertSelectorNotExists('header nav a[href$="/modules/graph"]');
        $this->client->request('GET', '/modules/graph');
        self::assertSelectorTextContains('header nav a.active', 'Modules');

        // pagination on every list: number per page, filters kept in the links
        $this->client->request('GET', '/modules?scope=all&per_page=10');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="per_page"] option[value="1000"]');
        self::assertSelectorExists('select[name="per_page"] option[value="10"][selected]');
        self::assertSelectorExists('form.per-page input[name="scope"][value="all"]', 'filters survive a change of page size');
        foreach (['/editors', '/features', '/modules/graph', '/core-proposals'] as $url) {
            $this->client->request('GET', $url.(str_contains($url, '?') ? '&' : '?').'per_page=25');
            self::assertResponseIsSuccessful($url);
            self::assertSelectorExists('nav.pagination select[name="per_page"] option[value="25"][selected]', $url);
        }
        // a secondary list of a page has its own parameters (namespace)
        $this->client->request('GET', '/features/acmestock.lot_tracking?modules[per_page]=25');
        self::assertSelectorExists('.list[data-list="feature-modules"] nav.pagination select[name="modules[per_page]"] option[value="25"][selected]');
        self::assertSelectorExists('.list[data-list="feature-similar"] nav.pagination select[name="similar[per_page]"] option[value="10"][selected]', 'the other lists keep their own size');
        $this->client->request('GET', '/features?per_page=10&page=1');
        self::assertSelectorTextContains('.count', '3 fonctionnalité(s) — 1 à 3'); // the 3 features of the acmestock manifest
        $this->client->request('GET', '/modules?scope=all&per_page=10&page=999');
        self::assertResponseIsSuccessful('page beyond the end is clamped, not an error');

        // sources: badges in the list, filter, table on the module page
        $this->client->request('GET', '/modules?scope=all&f[source]=local');
        self::assertSelectorTextContains('.count', '3 module(s)'); // acmebase, acmestock + the core fixture module
        self::assertSelectorTextContains('table', 'Dépôt local');
        $this->client->request('GET', '/modules?scope=all&f[source]=dolistore');
        self::assertSelectorTextContains('.count', '0 module(s)');
        $this->client->request('GET', '/modules/acmestock');
        self::assertSelectorTextContains('.list[data-list="module-sources"] table', 'Dépôt local');
        self::assertSelectorExists('h2#sources', 'the anchor of the page tool');
        self::assertSelectorExists('.list[data-list="module-relations"]');
        self::assertSelectorExists('.list[data-list="module-versions"] th a.sort');
        self::assertSelectorTextContains('body', 'Sources — où ce module a été trouvé');

        $this->client->request('GET', '/modules/doesnotexist');
        self::assertResponseStatusCodeSame(404);
    }

    public function testPageLinksKeepFiltersAndSizeAcrossPages(): void
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        for ($i = 1; $i <= 24; ++$i) {
            $m = new \App\Entity\Module(sprintf('dolistore-%d', 1000 + $i), '', sprintf('Crm Module %02d', $i));
            $m->setCategory('CRM');
            $em->persist($m);
        }
        $em->flush();

        $this->client->request('GET', '/login');
        $this->client->submitForm('Se connecter', ['_username' => 'admin@acme.example', '_password' => 'correct horse battery']);

        $crawler = $this->client->request('GET', '/modules?f[category]=CRM&per_page=10');
        self::assertSelectorTextContains('.count', '25 module(s) — 1 à 10');
        $next = $crawler->filter('nav.pagination a[rel="next"]')->first()->attr('href');
        self::assertStringContainsString('f%5Bcategory%5D=CRM', $next);
        self::assertStringContainsString('per_page=10', $next);
        self::assertStringContainsString('page=2', $next);

        $crawler = $this->client->request('GET', $next);
        self::assertSelectorTextContains('.count', '25 module(s) — 11 à 20');
        self::assertSame('2', $crawler->filter('nav.pagination strong[aria-current="page"]')->first()->text());
        self::assertSame(10, $crawler->filter('table tbody tr')->count());

        $this->client->request('GET', '/modules?f[category]=CRM&per_page=10&page=3');
        self::assertSame(5, $this->client->getCrawler()->filter('table tbody tr')->count());
        self::assertSelectorNotExists('nav.pagination a[rel="next"]');
    }

    public function testWrongPasswordIsRejected(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Se connecter', ['_username' => 'admin@acme.example', '_password' => 'nope']);
        $this->client->followRedirect();
        self::assertSelectorExists('.flash-error');
        $this->client->request('GET', '/compte');
        self::assertResponseRedirects('/login');
    }
}

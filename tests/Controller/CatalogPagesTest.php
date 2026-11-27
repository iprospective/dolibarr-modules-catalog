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
    }

    public function testAnonymousIsRedirectedToLogin(): void
    {
        foreach (['/modules', '/features', '/modules/graph', '/modules/acmestock', '/editors', '/core-proposals'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseRedirects('/login', null, $url);
        }
    }

    public function testLoginThenBrowseCatalogue(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Se connecter', ['_username' => 'admin@acme.example', '_password' => 'correct horse battery']);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Modules');
        self::assertSelectorTextContains('table', 'AcmeStock');
        self::assertSelectorTextNotContains('table', 'Product', 'core modules hidden by default');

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

        $this->client->request('GET', '/features?kind=local');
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

        $this->client->request('GET', '/modules?editor=Acme+Example');
        self::assertSelectorTextContains('.count', '3 module(s)');

        $this->client->request('GET', '/core-proposals?features=0');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Proposé au cœur');

        $this->client->request('GET', '/modules/doesnotexist');
        self::assertResponseStatusCodeSame(404);
    }

    public function testWrongPasswordIsRejected(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Se connecter', ['_username' => 'admin@acme.example', '_password' => 'nope']);
        $this->client->followRedirect();
        self::assertSelectorExists('.tag.warn');
        $this->client->request('GET', '/modules');
        self::assertResponseRedirects('/login');
    }
}

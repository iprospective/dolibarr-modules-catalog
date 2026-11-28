<?php

namespace App\Tests\Cache;

use App\Entity\Editor;
use App\Entity\Module;
use App\Entity\User;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** RM3950: the pages of the main menu are cached until a table they show changes. */
final class PageCacheTest extends DatabaseTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot(); // one kernel: the (array) cache lives between the requests
        $em = $this->resetSchema();
        $em->persist($acme = new Editor('acme', 'Acme'));
        $em->persist((new Module('acmestock', 'modAcmeStock', 'Acme Stock'))->setEditor($acme));
        $em->persist(new User('alice@x.org', 'Alice'));
        $em->flush();
    }

    public function testAPageIsServedFromTheCacheUntilItsDataChange(): void
    {
        $this->client->request('GET', '/editors');
        self::assertResponseHeaderSame('X-Page-Cache', 'miss');
        $this->client->request('GET', '/editors');
        self::assertResponseHeaderSame('X-Page-Cache', 'hit');
        self::assertSelectorTextContains('main', 'Acme');
        $this->client->request('GET', '/editors', ['sort' => 'name']);
        self::assertResponseHeaderSame('X-Page-Cache', 'miss', 'another query, another page');

        // a write through the ORM bumps the stamp of its table: the pages showing it are computed again
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->getRepository(Editor::class)->findOneBy(['slug' => 'acme'])->setPreferredPartner(true);
        $em->flush();
        $this->client->request('GET', '/editors');
        self::assertResponseHeaderSame('X-Page-Cache', 'miss');
        // a page that does not show editors keeps its cache
        $this->client->request('GET', '/features/graph');
        $this->client->request('GET', '/features/graph');
        self::assertResponseHeaderSame('X-Page-Cache', 'hit');
    }

    public function testEachVisitorHasItsOwnPages(): void
    {
        $this->client->request('GET', '/modules');
        $this->client->request('GET', '/modules');
        self::assertResponseHeaderSame('X-Page-Cache', 'hit');
        $this->client->loginUser(static::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['email' => 'alice@x.org']));
        $this->client->request('GET', '/modules');
        self::assertResponseHeaderSame('X-Page-Cache', 'miss', 'the name of the account is in the header');
        self::assertSelectorTextContains('header', 'Alice');
    }

    public function testThePagesOfAModuleAreNotCached(): void
    {
        $this->client->request('GET', '/modules/acmestock');
        self::assertResponseIsSuccessful();
        self::assertResponseNotHasHeader('X-Page-Cache');
    }
}

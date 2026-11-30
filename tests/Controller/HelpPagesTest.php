<?php

namespace App\Tests\Controller;

use App\Tests\DatabaseTestCase;

/** Help menu (RM3990): public pages read from the code and the database. */
final class HelpPagesTest extends DatabaseTestCase
{
    public function testHelpPages(): void
    {
        $client = static::createClient();
        $this->resetSchema();

        $client->request('GET', '/aide');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Aide');
        self::assertSelectorExists('#main-nav a.nav-minor[href="/aide"]');
        self::assertSelectorExists('#main-nav a.nav-main');
        self::assertSelectorTextContains('#fonctionnalites + .help-doc', 'Modules');

        $crawler = $client->request('GET', '/aide/schema');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#t-module');
        self::assertSelectorTextContains('#catalogue', 'Catalogue');
        self::assertGreaterThan(0, $crawler->filter('#t-module_release a.pill-link[href="#t-module"]')->count());

        $client->request('GET', '/aide/code');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#commandes + p + table', 'app:quality:compute');

        foreach (['readme', 'changelog', 'roadmap', 'donnees', 'comptes'] as $doc) {
            $crawler = $client->request('GET', '/aide/'.$doc);
            self::assertResponseIsSuccessful();
        }
        // the README links to the changelog: kept in the Help pages; to LICENSE: on GitHub
        $crawler = $client->request('GET', '/aide/readme');
        self::assertGreaterThan(0, $crawler->filter('.help-doc a[href="/aide/changelog"]')->count());
        self::assertGreaterThan(0, $crawler->filter('.help-doc a[href$="/blob/main/LICENSE"]')->count());

        $client->request('GET', '/aide/SECURITY-SCAN');
        self::assertResponseStatusCodeSame(404);
    }
}

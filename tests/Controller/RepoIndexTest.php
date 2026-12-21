<?php

namespace App\Tests\Controller;

use App\Entity\Setting;
use App\Tests\DatabaseTestCase;

/** The index for MMI DoliMods is served only when the administrators publish it (D091). */
final class RepoIndexTest extends DatabaseTestCase
{
    public function testClosedByDefaultThenServedAsAnIndex(): void
    {
        $client = static::createClient();
        $em = $this->resetSchema();
        @unlink(static::getContainer()->get(\App\Repo\DoliModsIndex::class)->file());
        $client->request('GET', '/repo/index.json');
        self::assertResponseStatusCodeSame(404);

        $em->persist(new Setting('dolimods_index_public', true));
        $em->flush();
        $client->request('GET', '/repo/index.json');
        self::assertResponseIsSuccessful();
        $index = json_decode((string) $client->getInternalResponse()->getContent(), true);
        self::assertSame(1, $index['dolimods']);
        self::assertSame([], $index['modules'], 'no mirrored repository in the tests');
    }

    public function testThePageOfTheModuleGivesThePublicIndex(): void
    {
        $client = static::createClient();
        $client->request('GET', '/module-dolimods');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'MMI DoliMods');
        self::assertStringContainsString('https://dolimods.org/repo/index.json', (string) $client->getResponse()->getContent());

        $client->request('GET', '/');
        self::assertSelectorExists('a.dolimods-banner[href="/module-dolimods"]');
    }
}

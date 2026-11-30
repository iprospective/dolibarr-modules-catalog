<?php

namespace App\Tests\Controller;

use App\Editor\EditorMembers;
use App\Entity\Editor;
use App\Entity\EditorMember;
use App\Entity\Person;
use App\Entity\User;
use App\Tests\DatabaseTestCase;

/** Members of an editor (RM3995): contributors tied to it, found by the catalogue or decided by an administrator. */
final class EditorMembersTest extends DatabaseTestCase
{
    public function testMembersFoundAndDecided(): void
    {
        $client = static::createClient();
        $this->resetSchema();
        $em = static::getContainer()->get('doctrine')->getManager();
        $editor = (new Editor('acme', 'Acme'))->setGithubOwners(['acme']);
        $em->persist($editor);
        $em->persist((new User('admin@acme.example', 'Admin'))->setRoles(['ROLE_ADMIN']));
        $em->flush();
        // found: publishes its modules under a personal account; a provider found by mistake
        $members = static::getContainer()->get(EditorMembers::class);
        $members->sync($editor, EditorMember::PUBLISHES, ['jdoe', 'Provider']);
        $em->flush();
        self::assertSame(2, $em->getRepository(EditorMember::class)->count([]));
        self::assertNotNull($em->getRepository(Person::class)->findOneBy(['login' => 'provider']));

        $client->loginUser($em->getRepository(User::class)->findOneBy(['email' => 'admin@acme.example']));
        $crawler = $client->request('GET', '/editors/acme');
        $token = $crawler->filter('form[action="/admin/editors/acme/membres"] input[name=_token]')->first()->attr('value');
        // the provider is not a member; a member with a private membership is declared (profile URL pasted)
        $client->request('POST', '/admin/editors/acme/membres', ['_token' => $token, 'login' => 'provider', 'member' => '0']);
        $client->request('POST', '/admin/editors/acme/membres', ['_token' => $token, 'login' => 'https://github.com/Hidden-Dev', 'member' => '1']);
        $client->request('POST', '/admin/editors/acme/membres', ['_token' => $token, 'login' => 'not a login!', 'member' => '1']);
        $client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Compte GitHub invalide');

        $client->request('GET', '/editors/acme');
        self::assertSelectorTextContains('#membres + dd', '@jdoe');
        self::assertSelectorTextContains('#membres + dd', '@hidden-dev');
        self::assertSelectorTextNotContains('#membres + dd', '@provider');
        self::assertSelectorTextContains('dl.facts', 'acme');

        // a new run of the catalogue changes neither decision; cancelling one gives the word back
        $members->sync($editor, EditorMember::PUBLISHES, ['jdoe', 'provider']);
        $em->flush();
        $crawler = $client->request('GET', '/editors/acme');
        self::assertSelectorTextNotContains('#membres + dd', '@provider');
        $client->request('POST', '/admin/editors/acme/membres', ['_token' => $token, 'login' => 'provider', 'member' => 'auto']);
        $client->request('GET', '/editors/acme');
        self::assertSelectorTextContains('#membres + dd', '@provider');
    }
}

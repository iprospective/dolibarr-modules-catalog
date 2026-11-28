<?php

namespace App\Tests\Controller;

use App\Entity\User;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;

final class SharedAccountAndPasswordTest extends DatabaseTestCase
{
    private KernelBrowser $client;
    private const ORIGIN = ['HTTP_ORIGIN' => 'http://localhost'];
    private const OLD = 'the old password!';

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $em = $this->resetSchema();
        $hasher = static::getContainer()->get('security.user_password_hasher');
        foreach ([['shared@acme.example', []], ['jeanne@acme.example', []], ['admin@acme.example', ['ROLE_ADMIN']]] as [$email, $roles]) {
            $u = (new User($email, ucfirst(strstr($email, '@', true))))->setRoles($roles);
            $u->setPassword($hasher->hashPassword($u, self::OLD));
            $em->persist($u);
        }
        $em->flush();
        $tester = new CommandTester((new Application(self::$kernel))->find('app:user:create'));
        $tester->execute(['email' => 'shared@acme.example', '--shared' => true]);
        self::assertStringContainsString('(compte commun)', $tester->getDisplay());
        $tester->execute(['email' => 'admin@acme.example', '--shared' => true]);
        self::assertSame(1, $tester->getStatusCode(), 'an administrator is never a shared account');
    }

    private function user(string $email): User
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    private function login(string $email, string $password = self::OLD): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Se connecter')->form(['_username' => $email, '_password' => $password]), [], self::ORIGIN);
    }

    public function testASharedAccountChangesNeitherItsSettingsNorItsPassword(): void
    {
        $this->client->loginUser($this->user('shared@acme.example'));
        $crawler = $this->client->request('GET', '/compte');
        self::assertSelectorTextContains('.flash-warning', 'Compte commun');
        self::assertCount(0, $crawler->selectButton('Enregistrer'));
        self::assertCount(0, $crawler->selectButton('M\'envoyer le lien'));
        $token = $crawler->filter('input[name=_token]')->first()->attr('value');
        $this->client->request('POST', '/compte', ['_token' => $token, 'display_name' => 'Pirate', 'panels' => ['gaps']], [], self::ORIGIN);
        $this->client->request('POST', '/compte/mot-de-passe', ['_token' => $token], [], self::ORIGIN);
        self::assertEmailCount(0);
        $user = $this->user('shared@acme.example');
        self::assertSame('Shared', $user->getDisplayName());
        self::assertSame([], $user->getPreferences());
        // nor through "forgotten password"
        $this->client->request('GET', '/logout');
        $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
        $this->client->submit($crawler->selectButton('Envoyer le lien')->form(['email' => 'shared@acme.example']), [], self::ORIGIN);
        self::assertSelectorTextContains('main', 'Si cette adresse correspond');
        self::assertEmailCount(0);
    }

    public function testPasswordChangeThroughAOneTimeLinkSentByEmail(): void
    {
        $this->client->loginUser($this->user('jeanne@acme.example'));
        $crawler = $this->client->request('GET', '/compte');
        $this->client->submit($crawler->selectButton('M\'envoyer le lien')->form(), [], self::ORIGIN);
        self::assertEmailCount(1);
        preg_match('#href="(http://localhost/mot-de-passe/nouveau\?[^"]+)"#', self::getMailerMessage()->getHtmlBody(), $m);
        $link = html_entity_decode($m[1]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'vient de partir à jeanne@acme.example');

        // a tampered link is refused
        $this->client->request('GET', str_replace('h=', 'h=0', $link));
        self::assertResponseStatusCodeSame(400);

        $crawler = $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Changer le mot de passe')->form(['password' => 'a brand new password', 'password_repeat' => 'a brand new password']), [], self::ORIGIN);
        self::assertResponseRedirects('/login');
        self::assertEmailCount(1, null, 'told that the password changed');
        // the open session is closed, the link is spent
        $this->client->request('GET', '/compte');
        self::assertResponseRedirects('http://localhost/login');
        $this->client->request('GET', $link);
        self::assertResponseStatusCodeSame(400);

        $this->login('jeanne@acme.example', 'a brand new password');
        self::assertResponseRedirects('http://localhost/compte', null, 'back to the page asked before signing in');
    }

    public function testForgottenPasswordAndAdministratorsOnlyThroughTheCli(): void
    {
        $crawler = $this->client->request('GET', '/login');
        $crawler = $this->client->click($crawler->selectLink('Mot de passe oublié ?')->link());
        $this->client->submit($crawler->selectButton('Envoyer le lien')->form(['email' => 'Jeanne@acme.example']), [], self::ORIGIN);
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage(), 'to', 'jeanne@acme.example');
        // unknown address and administrator: the same answer, no e-mail
        foreach (['nobody@acme.example', 'admin@acme.example'] as $email) {
            $crawler = $this->client->request('GET', '/mot-de-passe-oublie');
            $this->client->submit($crawler->selectButton('Envoyer le lien')->form(['email' => $email]), [], self::ORIGIN);
            self::assertSelectorTextContains('main', 'Si cette adresse correspond');
            self::assertEmailCount(0);
        }
        $this->client->loginUser($this->user('admin@acme.example'));
        $crawler = $this->client->request('GET', '/compte');
        self::assertSelectorTextContains('main', 'se change en ligne de commande');
        self::assertCount(0, $crawler->selectButton('M\'envoyer le lien'));

        // an administrator marks an account as shared from the accounts page
        $crawler = $this->client->request('GET', '/admin/comptes?status=active');
        $jeanne = $this->user('jeanne@acme.example');
        $this->client->request('POST', '/admin/comptes/'.$jeanne->getId(), ['_token' => $crawler->filter('input[name=_token]')->first()->attr('value'), 'action' => 'shared'], [], self::ORIGIN);
        self::assertTrue($this->user('jeanne@acme.example')->isShared());
        $crawler = $this->client->request('GET', '/admin/comptes?status=active');
        self::assertSelectorTextContains('table', 'compte commun');
    }
}

<?php

namespace App\Tests\Controller;

use App\Account\AppSettings;
use App\Entity\User;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Mime\Email;

final class RegistrationTest extends DatabaseTestCase
{
    private KernelBrowser $client;
    private const ORIGIN = ['HTTP_ORIGIN' => 'http://localhost'];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot(); // keep the mailer logger between requests
        $em = $this->resetSchema();
        $hasher = static::getContainer()->get('security.user_password_hasher');
        foreach ([['admin@acme.example', 'Admin', ['ROLE_ADMIN']], ['admin2@acme.example', 'Admin 2', ['ROLE_ADMIN']]] as [$email, $name, $roles]) {
            $u = (new User($email, $name))->setRoles($roles);
            $u->setPassword($hasher->hashPassword($u, 'correct horse battery'));
            $em->persist($u);
        }
        $em->flush();
    }

    private function settings(array $values): void
    {
        $settings = static::getContainer()->get(AppSettings::class);
        $settings->save($values + $settings->all(), null);
    }

    private function signUp(string $email, string $password = 'a long enough password'): void
    {
        $crawler = $this->client->request('GET', '/inscription');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Créer le compte')->form([
            'email' => $email, 'display_name' => 'Jeanne', 'password' => $password, 'password_repeat' => $password,
            'captcha' => (string) self::dolibearAnswer($crawler),
        ]), [], self::ORIGIN);
    }

    /** Counts what the Dolibear asks for in the drawing. */
    private static function dolibearAnswer(\Symfony\Component\DomCrawler\Crawler $crawler): int
    {
        $symbol = str_contains($crawler->filter('fieldset.captcha legend')->text(), 'miel') ? 'pot' : 'fish';

        return $crawler->filter('.dolibear svg use')->reduce(static fn ($u) => '#'.$symbol === $u->attr('href'))->count();
    }

    private function login(string $email, string $password = 'a long enough password'): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->selectButton('Se connecter')->form(['_username' => $email, '_password' => $password]), [], self::ORIGIN);
    }

    private function user(string $email): ?User
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['email' => $email]);
    }

    public function testClosedByDefault(): void
    {
        $this->client->request('GET', '/inscription');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/login');
        self::assertSelectorTextNotContains('main', 'Créer un compte');
    }

    public function testSignUpConfirmTheAddressThenActivationByAnAdministrator(): void
    {
        $this->settings(['registration_open' => true]);
        $this->client->request('GET', '/login');
        self::assertSelectorTextContains('main', 'Créer un compte');

        $this->signUp('Jeanne@Example.org');
        self::assertResponseRedirects('/inscription/envoyee');
        self::assertEmailCount(1);
        /** @var Email $mail */
        $mail = self::getMailerMessage();
        self::assertEmailAddressContains($mail, 'to', 'jeanne@example.org');
        preg_match('#href="(http://localhost/inscription/confirmer\?[^"]+)"#', $mail->getHtmlBody(), $m);
        self::assertNotEmpty($m, 'a confirmation link');
        $link = html_entity_decode($m[1]);
        $user = $this->user('jeanne@example.org');
        self::assertSame(User::STATUS_UNVERIFIED, $user->getStatus());
        self::assertSame('ROLE_USER', $user->getGroup(), 'the limited group');

        // not yet: the address is not confirmed
        $this->login('jeanne@example.org');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'pas encore confirmée');

        // a forged link is refused
        $this->client->request('GET', str_replace('u='.$user->getId(), 'u=1', $link));
        self::assertResponseStatusCodeSame(400);
        // the link: the address is confirmed, the administrators are told
        $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'attend maintenant son activation');
        self::assertSame(User::STATUS_PENDING, $this->user('jeanne@example.org')->getStatus());
        self::assertEmailCount(2, null, 'one e-mail per administrator (counted per request)');

        $this->login('jeanne@example.org');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'en attente d\'activation');

        // an administrator activates it, as a member
        $this->client->loginUser($this->user('admin@acme.example'));
        $crawler = $this->client->request('GET', '/admin/comptes');
        self::assertSelectorExists('header details.menu summary.active');
        self::assertSelectorExists('header details.menu .items a.active[href="/admin/comptes"]');
        self::assertSelectorNotExists('header details.menu .items a.active[href="/admin/configuration"]');
        self::assertSelectorTextContains('nav.tabs .current', 'À activer (1)');
        $form = $crawler->selectButton('Activer')->form(['group' => 'ROLE_MEMBER']);
        $this->client->submit($form, [], self::ORIGIN);
        self::assertResponseRedirects();
        self::assertEmailCount(1, null, 'the account is told');
        self::assertEmailAddressContains(self::getMailerMessage(), 'to', 'jeanne@example.org');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Jeanne est activé (Membres)');
        self::assertSame(['ROLE_MEMBER', 'ROLE_USER'], $this->user('jeanne@example.org')->getRoles());

        $this->client->request('GET', '/logout');
        $this->login('jeanne@example.org');
        self::assertResponseRedirects('http://localhost/');
        $this->client->request('GET', '/admin/comptes');
        self::assertResponseStatusCodeSame(403, 'a member is not an administrator');
    }

    public function testTheDolibearCaptcha(): void
    {
        $this->settings(['registration_open' => true]);
        $crawler = $this->client->request('GET', '/inscription');
        self::assertSelectorExists('.dolibear svg');
        $wrong = self::dolibearAnswer($crawler) + 1;
        $this->client->submit($crawler->selectButton('Créer le compte')->form([
            'email' => 'bot@example.org', 'display_name' => 'Bot', 'password' => 'a long enough password', 'password_repeat' => 'a long enough password', 'captcha' => (string) $wrong,
        ]), [], self::ORIGIN);
        self::assertSelectorTextContains('.flash-error', 'Le Dolibear n\'a pas compté pareil');
        self::assertNull($this->user('bot@example.org'));
        // a new drawing each time, one attempt each
        self::assertSelectorExists('.dolibear svg');
    }

    public function testNoEnumerationNoWeakPasswordAndDomainsAndSettingsTurnedOff(): void
    {
        $this->settings(['registration_open' => true, 'allowed_domains' => 'example.org, @acme.example']);
        // an address already known: the same answer, no e-mail
        $this->signUp('admin@acme.example');
        self::assertResponseRedirects('/inscription/envoyee');
        self::assertEmailCount(0);
        $this->signUp('someone@elsewhere.net');
        self::assertSelectorTextContains('.flash-error', 'réservées à certains domaines');
        $this->signUp('short@example.org', 'too short');
        self::assertSelectorTextContains('.flash-error', 'au moins 12 caractères');

        // without verification nor approval: active at once
        $this->settings(['email_verification' => false, 'admin_approval' => false, 'default_group' => 'ROLE_MEMBER']);
        $this->signUp('quick@example.org');
        self::assertEmailCount(0);
        $user = $this->user('quick@example.org');
        self::assertTrue($user->isActive());
        self::assertSame('ROLE_MEMBER', $user->getGroup());
        // the administrator group cannot be the default one
        $this->settings(['default_group' => 'ROLE_ADMIN']);
        self::assertSame('ROLE_USER', static::getContainer()->get(AppSettings::class)->get('default_group'));
    }

    public function testAdministratorsManageAccountsAndConfiguration(): void
    {
        $admin = $this->user('admin@acme.example');
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/configuration');
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['s[registration_open]']->tick();
        $form['s[verification_hours]'] = '24';
        $this->client->submit($form, [], self::ORIGIN);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Inscription ouverte, Validité du lien (heures)');
        self::assertSame(24, static::getContainer()->get(AppSettings::class)->get('verification_hours'));

        // an administrator cannot lock himself out; he can name another administrator, or disable one
        $this->client->request('POST', '/admin/comptes/'.$admin->getId(), ['_token' => $this->token(), 'action' => 'group', 'group' => 'ROLE_USER'], [], self::ORIGIN);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'te retirer toi-même');
        $other = $this->user('admin2@acme.example');
        $this->client->request('POST', '/admin/comptes/'.$other->getId(), ['_token' => $this->token(), 'action' => 'disable'], [], self::ORIGIN);
        self::assertSame(User::STATUS_DISABLED, $this->user('admin2@acme.example')->getStatus());
    }

    public function testADisabledAccountIsLoggedOut(): void
    {
        $this->login('admin2@acme.example', 'correct horse battery');
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->getRepository(User::class)->findOneBy(['email' => 'admin2@acme.example'])->setStatus(User::STATUS_DISABLED);
        $em->flush();
        $this->client->request('GET', '/compte');
        self::assertResponseRedirects('http://localhost/login');
    }

    private function token(): string
    {
        return $this->client->request('GET', '/admin/comptes?status=active')->filter('input[name=_token]')->first()->attr('value');
    }

    /** RM3951: the settings in tabs and sections; saving a tab leaves the others alone; the scores follow the weights. */
    public function testTheSettingsAreInTabsAndDriveTheComputations(): void
    {
        $this->client->loginUser($this->user('admin@acme.example'));
        $settings = static::getContainer()->get(AppSettings::class);
        $crawler = $this->client->request('GET', '/admin/configuration');
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['s[registration_open]']->tick();
        $this->client->submit($form, [], self::ORIGIN);

        $crawler = $this->client->request('GET', '/admin/configuration?onglet=qualite');
        self::assertSelectorTextContains('nav.tabs .current', 'Qualité');
        self::assertSelectorTextContains('form.settings fieldset legend', 'Poids des critères');
        self::assertSelectorNotExists('input[name="s[registration_open]"]', 'one tab at a time');
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['s[weight_avis]'] = '0';
        $form['s[rank_decay]'] = '0,5';
        $this->client->submit($form, [], self::ORIGIN);
        self::assertResponseRedirects('/admin/configuration?onglet=qualite');
        self::assertSame(0, $settings->get('weight_avis'));
        self::assertSame(0.5, $settings->get('rank_decay'));
        self::assertTrue($settings->get('registration_open'), 'the checkbox of another tab is kept');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success + .flash-success, .flashes', 'Notes recalculées avec les nouveaux poids');
        // RM3975: the two buttons of the recalculation
        foreach (['sum' => 'Somme refaite', 'full' => 'Recalcul complet fait'] as $mode => $message) {
            $this->client->request('POST', '/admin/notes/recalcul', ['_token' => $this->client->getCrawler()->filter('form.recalc input[name=_token]')->attr('value'), 'mode' => $mode], [], self::ORIGIN);
            self::assertResponseRedirects('/admin/configuration?onglet=qualite');
            $this->client->followRedirect();
            self::assertSelectorTextContains('body', $message);
        }

        $settings->load();
        try {
            $weights = \App\Quality\QualityScorer::weights();
            self::assertSame(0.0, $weights['avis']);
            self::assertEqualsWithDelta(100.0, array_sum($weights), 0.001, 'brought back to 100');
            self::assertEqualsWithDelta(20 * 100 / 85, $weights['compatibilite'], 0.001); // the others: 100 - 15 (avis)
        } finally {
            \App\Account\AppSettings::unload();
        }
        self::assertSame(15.0, \App\Quality\QualityScorer::weights()['avis'], 'the defaults without settings');
        self::assertSame(50, \App\Pagination\Pagination::defaultPerPage());
    }
}

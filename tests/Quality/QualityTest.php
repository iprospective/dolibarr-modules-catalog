<?php

namespace App\Tests\Quality;

use App\Entity\Editor;
use App\Entity\Module;
use App\Entity\ModuleRelease;
use App\Entity\ModuleSource;
use App\Entity\User;
use App\Enum\SourceType;
use App\Quality\QualityScorer;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class QualityTest extends DatabaseTestCase
{
    private KernelBrowser $client;
    private const ORIGIN = ['HTTP_ORIGIN' => 'http://localhost'];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $em = $this->resetSchema();
        $em->persist($acme = new Editor('acme', 'Acme'));
        $em->persist($other = new Editor('other', 'Other'));
        // the current Dolibarr: 24 (core catalogued)
        $em->persist($core = (new Module('product', 'modProduct', 'Produits'))->setCore(true));
        $core->addRelease(new ModuleRelease($core, '24.0.1'));
        // a maintained, compatible, public module
        $em->persist($good = (new Module('acmegood', 'modAcmeGood', 'Acme Good'))->setEditor($acme)->setLicense('GPL-3.0')->setDescription(str_repeat('Une description détaillée du module. ', 4)));
        $good->addRelease((new ModuleRelease($good, '3.0'))->setDolibarrMin('22.0')->setDolibarrMax('24.0')->setReleasedAt(new \DateTimeImmutable('-2 months')));
        $src = new ModuleSource($good, SourceType::Github, 'https://github.com/acme/good#core/modules/modAcmeGood.class.php');
        $src->record(['stars' => 40, 'pushed_at' => (new \DateTimeImmutable('-1 month'))->format(DATE_ATOM)]);
        $good->addSource($src);
        // an abandoned one: archived repository, old Dolibarr
        $em->persist($old = (new Module('acmeold', 'modAcmeOld', 'Acme Old'))->setEditor($acme));
        $old->addRelease((new ModuleRelease($old, '1.0'))->setDolibarrMin('9.0')->setDolibarrMax('12.0')->setReleasedAt(new \DateTimeImmutable('-6 years')));
        $src = new ModuleSource($old, SourceType::Github, 'https://github.com/acme/old#core/modules/modAcmeOld.class.php');
        $src->record(['archived' => true]);
        $old->addSource($src);
        $em->persist((new Module('othermod', 'modOtherMod', 'Other Mod'))->setEditor($other));
        $hasher = static::getContainer()->get('security.user_password_hasher');
        foreach ([['member@x.org', ['ROLE_MEMBER']], ['member2@x.org', ['ROLE_MEMBER']], ['reader@x.org', []], ['admin@x.org', ['ROLE_ADMIN']], ['shared@x.org', ['ROLE_MEMBER']]] as [$email, $roles]) {
            $u = (new User($email, strstr($email, '@', true)))->setRoles($roles);
            $u->setPassword($hasher->hashPassword($u, 'whatever password'));
            $em->persist($u);
        }
        $em->flush();
        $em->getRepository(User::class)->findOneBy(['email' => 'shared@x.org'])->setShared(true);
        $em->flush();
    }

    private function em(): \Doctrine\ORM\EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function as(string $email): void
    {
        $this->client->loginUser($this->em()->getRepository(User::class)->findOneBy(['email' => $email]));
    }

    private function module(string $key): Module
    {
        $this->em()->clear();

        return $this->em()->getRepository(Module::class)->findOneBy(['moduleKey' => $key]);
    }

    public function testTheScoreExplainsItself(): void
    {
        $scorer = static::getContainer()->get(QualityScorer::class);
        self::assertSame(24, $scorer->currentMajor());
        $good = $scorer->score($this->module('acmegood'));
        $old = $scorer->score($this->module('acmeold'));
        $by = static fn (array $s) => array_column($s['criteria'], null, 'key');
        self::assertSame(25.0, $by($good)['entretien']['points']);
        self::assertSame(20.0, $by($good)['compatibilite']['points']);
        self::assertStringContainsString('40 étoile(s)', $by($good)['popularite']['why']);
        self::assertSame(5.0, $by($good)['transparence']['points']);
        self::assertFalse($by($good)['avis']['known'], 'no review yet: neutral, and lowers the confidence');
        self::assertSame(0.0, $by($old)['entretien']['points']);
        self::assertStringContainsString('archivé', $by($old)['entretien']['why']);
        self::assertSame(0.0, $by($old)['compatibilite']['points']);
        self::assertGreaterThan($old['total'] + 30, $good['total']);
    }

    private function review(string $url, array $data): void
    {
        $crawler = $this->client->request('GET', $url);
        $form = $crawler->filter('section#avis form')->last()->form();
        $this->client->submit($form, $data, self::ORIGIN);
    }

    public function testMembersReviewModulesAndEditorsAndTheScoreFollows(): void
    {
        $before = $this->module('acmegood');
        static::getContainer()->get(QualityScorer::class)->refresh($before);
        $this->em()->flush();
        $scoreBefore = $this->module('acmegood')->getQualityScore();

        // members only, never a shared account
        foreach (['reader@x.org' => 'réservés aux membres', 'shared@x.org' => 'Compte commun'] as $email => $text) {
            $this->as($email);
            $this->client->request('GET', '/modules/acmegood');
            self::assertSelectorTextContains('section#avis', $text);
            $this->client->request('POST', '/modules/acmegood/avis', ['rating' => 5]);
            self::assertResponseStatusCodeSame(403);
        }

        $this->as('member@x.org');
        $this->review('/modules/acmegood', ['rating' => '5', 'criteria' => ['documentation' => '4'], 'comment' => 'Très bien', 'version' => '3.0']);
        self::assertResponseRedirects('/modules/acmegood#avis');
        // changing it does not add a second review
        $this->review('/modules/acmegood', ['rating' => '4', 'comment' => 'Bien']);
        $this->as('member2@x.org');
        $this->review('/modules/acmegood', ['rating' => '5']);
        $m = $this->module('acmegood');
        self::assertSame(2, $m->getRatingCount());
        self::assertSame(4.5, $m->getRatingAvg());
        self::assertGreaterThan($scoreBefore, $m->getQualityScore(), 'good reviews raise the score');
        $crawler = $this->client->request('GET', '/modules?sort=rating&dir=desc');
        self::assertResponseIsSuccessful();
        self::assertSame('Acme Good', trim($crawler->filter('tbody tr td a')->first()->text()));

        // an editor review counts for all its modules
        $this->review('/editors/acme', ['rating' => '1', 'criteria' => ['support' => '1']]);
        self::assertResponseRedirects('/editors/acme#avis');
        $this->client->request('GET', '/editors/acme');
        self::assertSelectorTextContains('section#avis', '1,0/5 sur 1 avis');

        // moderation by an administrator
        $this->as('admin@x.org');
        $crawler = $this->client->request('GET', '/modules/acmegood');
        self::assertCount(2, $crawler->filter('article.review'));
        $this->client->submit($crawler->filter('article.review form')->first()->form(), [], self::ORIGIN);
        self::assertSame(1, $this->module('acmegood')->getRatingCount());
    }

    public function testEditorsSendPrivateFiguresWithTheirToken(): void
    {
        $this->as('admin@x.org');
        $crawler = $this->client->request('GET', '/editors/acme');
        $this->client->submit($crawler->selectButton('Créer un jeton')->form(['label' => 'export', 'visibility' => 'private']), [], self::ORIGIN);
        $crawler = $this->client->followRedirect();
        $clear = trim($crawler->filter('code.token')->text());
        self::assertMatchesRegularExpression('/^dmc_[0-9a-f]{48}$/', $clear);
        $crawler = $this->client->request('GET', '/editors/acme');
        self::assertCount(0, $crawler->filter('code.token'), 'shown once');

        $api = function (string $method, ?array $body, string $token) {
            $this->client->request($method, '/api/v1/statistiques', [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], null === $body ? null : json_encode($body));

            return json_decode((string) $this->client->getResponse()->getContent(), true);
        };
        $this->client->request('GET', '/logout');
        self::assertSame('jeton absent, invalide ou révoqué', $api('GET', null, 'dmc_'.str_repeat('0', 48))['error']);
        $month = (new \DateTimeImmutable('first day of last month'))->format('Y-m');
        $r = $api('POST', ['stats' => [
            ['module' => 'acmegood', 'period' => $month, 'downloads' => 5000],
            ['module' => 'modAcmeOld', 'period' => $month, 'installs' => 3],
            ['module' => 'othermod', 'period' => $month, 'downloads' => 1],     // not an Acme module
            ['module' => 'acmegood', 'period' => '2999-01', 'downloads' => 1], // the future
        ]], $clear);
        self::assertSame(2, $r['accepted']);
        self::assertSame('ce module n\'est pas un module de Acme', $r['results'][2]['error']);
        self::assertSame(2, \count($api('GET', null, $clear)['stats']));

        // private: it counts in the score, but is shown nowhere
        $this->as('member@x.org');
        $this->client->request('GET', '/modules/acmegood');
        self::assertSelectorTextContains('#qualite', 'chiffres d\'usage transmis par l\'éditeur (privés)');
        self::assertSelectorTextNotContains('main', '5000');
        self::assertSelectorTextNotContains('main', 'téléchargements ou installations sur 12 mois');
        // the editor chooses a public range
        $api('POST', ['visibility' => 'range', 'stats' => [['module' => 'acmegood', 'period' => $month, 'downloads' => 5000]]], $clear);
        $this->as('member@x.org');
        $this->client->request('GET', '/modules/acmegood');
        self::assertSelectorTextContains('#qualite', '1 000 à 10 000 téléchargements ou installations sur 12 mois');

        // revoked: refused
        $this->as('admin@x.org');
        $crawler = $this->client->request('GET', '/editors/acme');
        $this->client->submit($crawler->selectButton('Révoquer')->form(), [], self::ORIGIN);
        $this->client->request('GET', '/logout');
        self::assertArrayHasKey('error', $api('GET', null, $clear));
    }
}

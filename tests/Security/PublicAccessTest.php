<?php

namespace App\Tests\Security;

use App\Entity\Editor;
use App\Entity\Module;
use App\Entity\Review;
use App\Entity\User;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** RM3925: the site is public (never indexed); the account, the reviews given and the administration need a sign-in. */
final class PublicAccessTest extends DatabaseTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = $this->resetSchema();
        $em->persist($acme = new Editor('acme', 'Acme'));
        $em->persist($m = (new Module('acmestock', 'modAcmeStock', 'Acme Stock'))->setEditor($acme));
        $em->persist($u = (new User('alice@x.org', 'Alice Reviewer'))->setRoles(['ROLE_MEMBER']));
        $em->persist(Review::ofModule($u, $m)->update(4, [], 'Très bien', null));
        $em->flush();
    }

    public function testThePagesArePublicAndTheCatalogueIsNotIndexed(): void
    {
        // the home page and the general pages are indexable (RobotsTest), never the catalogue itself
        foreach (['/modules', '/modules/acmestock', '/editors', '/editors/acme', '/people', '/features/classes', '/partenaires', '/numeros', '/forges', '/sources', '/qualite', '/login'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow', $url);
        }
        self::assertSelectorExists('meta[name=robots][content="noindex, nofollow"]');
        // a visitor sees the menu and a sign-in link, not the account menu
        $this->client->request('GET', '/modules');
        self::assertSelectorExists('header nav a[href="/editors"]');
        self::assertSelectorExists('header .user a[href="/login"]');
        self::assertSelectorNotExists('header .account-menu');
        self::assertSelectorExists('.page-bar .breadcrumb');
    }

    public function testTheAuthorOfAReviewIsShownToTheMembersOnly(): void
    {
        $this->client->request('GET', '/modules/acmestock');
        self::assertSelectorTextContains('#avis', 'Très bien');
        self::assertSelectorTextContains('#avis article header', 'Un membre');
        self::assertSelectorTextNotContains('#avis', 'Alice Reviewer');
        $this->client->loginUser(static::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['email' => 'alice@x.org']));
        $this->client->request('GET', '/modules/acmestock');
        self::assertSelectorTextContains('#avis article header', 'Alice Reviewer');
    }

    public function testTheAccountTheReviewsAndTheAdministrationNeedASignIn(): void
    {
        foreach (['/compte', '/admin/comptes', '/admin/configuration'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseRedirects('/login', null, $url);
        }
        $this->client->request('POST', '/modules/acmestock/avis', ['rating' => 5], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('.page-tools a[href$="#panneaux"]', 'choosing the panels needs an account');
    }
}

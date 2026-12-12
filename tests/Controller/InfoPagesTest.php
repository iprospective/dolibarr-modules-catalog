<?php

namespace App\Tests\Controller;

use App\Entity\ContactMessage;
use App\Entity\User;
use App\Tests\DatabaseTestCase;
use Symfony\Component\DomCrawler\Crawler;

/** The general pages and the footer (RM4138); the contact form: checked, kept, mailed. */
final class InfoPagesTest extends DatabaseTestCase
{
    public function testPublicPagesAndFooter(): void
    {
        $client = static::createClient();
        $this->resetSchema();
        foreach (['/a-quoi-sert' => 'À quoi sert', '/a-propos' => 'Dolibarr Partner Community', '/mentions-legales' => 'Directeur de la publication', '/confidentialite' => 'CNIL', '/contact' => 'Contact'] as $url => $text) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertSelectorTextContains('main', $text);
            foreach (['https://www.iprospective.fr/', 'https://ia.iprospective.fr/', 'https://www.dolistore.com/', 'https://www.dolibarr.org/', 'https://www.dolibarr-partner-community.org/', '/mentions-legales', '/confidentialite', '/a-propos'] as $link) {
                self::assertSelectorExists('footer a[href="'.$link.'"]', $url.' : '.$link);
            }
        }
    }

    public function testContactFormKeepsAndMailsTheMessage(): void
    {
        $client = static::createClient();
        $em = $this->resetSchema();
        $crawler = $client->request('GET', '/contact?sujet=correction&a_propos=awstats');
        $form = $crawler->selectButton('Envoyer')->form();
        self::assertSame('correction', $form['subject']->getValue());
        self::assertSame('awstats', $form['about']->getValue());

        // a mistake: told, nothing kept
        $client->submit($form, ['name' => 'Ann', 'email' => 'not an address', 'message' => 'Une coquille dans la fiche.', 'captcha' => (string) self::answer($crawler)]);
        self::assertSelectorTextContains('.form-errors', 'adresse e-mail valide');
        self::assertSame(0, $em->getRepository(ContactMessage::class)->count([]));

        $crawler = $client->request('GET', '/contact');
        $client->enableProfiler();
        $client->submit($crawler->selectButton('Envoyer')->form(), ['name' => 'Ann Dev', 'email' => 'ann@example.org', 'subject' => 'question', 'message' => 'Comment est calculée la note ?', 'captcha' => (string) self::answer($crawler)]);
        self::assertResponseRedirects('/contact/envoye');
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertEmailHeaderSame($mail, 'To', 'contact@iprospective.fr');
        self::assertEmailHeaderSame($mail, 'Reply-To', 'Ann Dev <ann@example.org>');
        self::assertEmailTextBodyContains($mail, 'Comment est calculée la note ?');
        $kept = $em->getRepository(ContactMessage::class)->findAll();
        self::assertCount(1, $kept);
        self::assertTrue($kept[0]->isMailed());

        // a robot fills the hidden field: nothing kept, nothing mailed
        $crawler = $client->request('GET', '/contact');
        $client->submit($crawler->selectButton('Envoyer')->form(), ['name' => 'Bot', 'email' => 'bot@example.org', 'message' => 'Buy cheap things now', 'website' => 'http://spam.example', 'captcha' => (string) self::answer($crawler)]);
        self::assertResponseRedirects('/contact/envoye');
        self::assertSame(1, $em->getRepository(ContactMessage::class)->count([]));

        // read in the administration
        $admin = (new User('admin@example.org', 'Admin'))->setRoles(['ROLE_ADMIN']);
        $em->persist($admin);
        $em->flush();
        $client->loginUser($admin);
        $client->request('GET', '/admin/messages');
        self::assertSelectorTextContains('table', 'Comment est calculée la note ?');
    }

    private static function answer(Crawler $crawler): int
    {
        $symbol = str_contains($crawler->filter('fieldset.captcha legend')->text(), 'miel') ? 'pot' : 'fish';

        return $crawler->filter('.dolibear svg use')->reduce(static fn ($u) => '#'.$symbol === $u->attr('href'))->count();
    }
}

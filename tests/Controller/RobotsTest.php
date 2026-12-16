<?php

namespace App\Tests\Controller;

use App\Tests\DatabaseTestCase;

/** Only the general pages and the home page may be indexed; no link is followed anywhere. */
final class RobotsTest extends DatabaseTestCase
{
    public function testIndexableGeneralPagesAndNofollowEverywhere(): void
    {
        $client = static::createClient();
        foreach (['/' => 'index, nofollow', '/a-propos' => 'index, nofollow', '/aide/readme' => 'index, nofollow', '/modules' => 'noindex, nofollow', '/editors' => 'noindex, nofollow', '/aide/donnees' => 'noindex, nofollow', '/?page=2' => 'noindex, nofollow'] as $url => $robots) {
            $client->request('GET', $url);
            self::assertSame($robots, $client->getResponse()->headers->get('X-Robots-Tag'), $url);
        }
        $client->request('GET', '/a-propos');
        self::assertStringContainsString('<meta name="robots" content="index, nofollow">', (string) $client->getResponse()->getContent());

        $client->request('GET', '/robots.txt');
        $robots = (string) $client->getResponse()->getContent();
        self::assertStringContainsString("Allow: /a-propos\$\n", $robots);
        self::assertStringContainsString("Disallow: /\n", $robots);
        self::assertStringNotContainsString('/modules', $robots);
        self::assertMatchesRegularExpression('#Sitemap: https?://[^/]+/sitemap\.xml#', $robots);

        $client->request('GET', '/sitemap.xml');
        $xml = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('/mentions-legales</loc>', $xml);
        self::assertStringNotContainsString('/editors', $xml);
    }
}

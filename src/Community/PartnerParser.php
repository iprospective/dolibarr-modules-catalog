<?php

namespace App\Community;

use Symfony\Component\DomCrawler\Crawler;

/**
 * Reads the list of the official Dolibarr Preferred Partners (https://www.dolibarr.org/partners):
 * one section per country, one block per partner. Keeps the name, the country, the website, the
 * services and the page on dolibarr.org — never the e-mail address nor the street address.
 */
final class PartnerParser
{
    public const URL = 'https://www.dolibarr.org/partners';

    /** icons of the services (alt text) => label */
    private const SERVICES = [
        'reseau.png' => 'hébergement SaaS',
        'on premise installation/setup' => 'installation sur site',
        'support' => 'support et maintenance',
        'development' => 'développement spécifique',
        'service formation' => 'formation',
    ];

    /** @return list<array{name: string, country: ?string, website: ?string, page: ?string, services: list<string>}> */
    public function parse(string $html): array
    {
        $out = [];
        (new Crawler($html))->filter('section.country')->each(function (Crawler $section) use (&$out) {
            $country = trim($section->filter('h2')->text('')) ?: null;
            $section->filter('div.company.dolcompany')->each(function (Crawler $p) use ($country, &$out) {
                $name = trim((string) preg_replace('/\s+/u', ' ', $p->filter('b')->text('')));
                if ('' === $name) {
                    return;
                }
                $website = null;
                foreach ($p->filter('.companytext a') as $a) {
                    $href = trim((string) $a->getAttribute('href'));
                    if (preg_match('#^https?://#i', $href)) {
                        $website = $href;
                        break;
                    }
                }
                $page = $p->filter('.showthepartner a')->count() > 0 ? $p->filter('.showthepartner a')->attr('href') : null;
                $services = [];
                foreach ($p->filter('.companytext img') as $img) {
                    $label = self::SERVICES[mb_strtolower(trim((string) $img->getAttribute('alt')))] ?? null;
                    if (null !== $label) {
                        $services[] = $label;
                    }
                }
                $out[] = [
                    'name' => mb_substr($name, 0, 255),
                    'country' => $country,
                    'website' => null !== $website ? mb_substr($website, 0, 255) : null,
                    'page' => null !== $page ? (preg_match('#^https?://#', $page) ? $page : 'https://www.dolibarr.org/'.ltrim($page, '/')) : null,
                    'services' => array_values(array_unique($services)),
                ];
            });
        });

        return $out;
    }
}

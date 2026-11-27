<?php

namespace App\Dolistore;

use Symfony\Component\DomCrawler\Crawler;

/**
 * Extracts data from Dolistore HTML pages (English pages, ?l=en).
 * Personal contact data shown on product pages (support e-mail…) is
 * deliberately NOT extracted.
 */
final class DolistoreParser
{
    /** @return array<int, string> category id => name, as listed in the home page menu */
    public function parseCategories(string $html): array
    {
        $out = [];
        $crawler = new Crawler($html);
        $crawler->filter('a[href*="index.php?cat="]')->each(function (Crawler $a) use (&$out) {
            if (!preg_match('/[?&]cat=(\d+)(?:&|$)/', html_entity_decode((string) $a->attr('href')), $m)) {
                return;
            }
            if (str_contains((string) $a->attr('href'), 'list=')) {
                return; // "all new products" link
            }
            $name = $this->clean($a->text(''));
            if ('' !== $name && !isset($out[(int) $m[1]])) {
                $out[(int) $m[1]] = $name;
            }
        });

        return $out;
    }

    /**
     * @return array{ids: int[], total: ?int}
     */
    public function parseListing(string $html): array
    {
        $crawler = new Crawler($html);
        $ids = [];
        // the listing HTML is malformed (stray closing tags in side blocks), so the
        // product list is located by the center column, not by its <ul>
        $crawler->filter('#center_column a.product-name')->each(function (Crawler $a) use (&$ids) {
            if (preg_match('/product\.php\?id=(\d+)/', (string) $a->attr('href'), $m)) {
                $ids[(int) $m[1]] = true;
            }
        });
        $total = null;
        $count = $crawler->filter('.product-count')->count() ? $crawler->filter('.product-count')->first()->text('') : '';
        if (preg_match('#/\s*(\d+)\s+items#i', $count, $m) || preg_match('/(\d+)\s+(?:products|items)\b/i', $count, $m)) {
            $total = (int) $m[1];
        }

        return ['ids' => array_keys($ids), 'total' => $total];
    }

    /**
     * @return array{id: int, name: string, sku: ?string, summary: ?string, description: ?string, priceEur: ?float, author: ?string, version: ?string, releasedAt: ?string, dolibarrMin: ?string, dolibarrMax: ?string, phpMin: ?string, phpMax: ?string, updatesAccess: ?string}|null
     */
    public function parseProduct(string $html, int $id): ?array
    {
        $crawler = new Crawler($html);
        $name = $crawler->filter('[itemprop="name"]')->reduce(fn (Crawler $n) => 'h1' === $n->nodeName());
        if (0 === $name->count()) {
            return null;
        }

        $info = [];
        $crawler->filter('ul.info-list-box > li')->each(function (Crawler $li) use (&$info) {
            $label = null;
            foreach ($li->children() as $node) {
                $child = new Crawler($node);
                if ('b' === $node->nodeName) {
                    $label = $this->clean($child->text(''));
                } elseif (null !== $label && 'span' === $node->nodeName) {
                    $info[mb_strtolower($label)] = $this->clean($child->text(''));
                    $label = null;
                }
            }
        });

        [$dolMin, $dolMax] = $this->range($info['compatibility dolibarr'] ?? null);
        [$phpMin, $phpMax] = $this->range($info['php'] ?? null);

        // paid: <span id="our_price_display">20.00 €</span>; free: <span class="our_price_display"> FREE </span>
        // (a class, not the id) and a "_service_download.php?t=free" link
        $price = null;
        foreach (['#our_price_display', 'span.our_price_display'] as $selector) {
            if (null === $price && $crawler->filter($selector)->count()) {
                $price = $this->price($crawler->filter($selector)->text(''));
            }
        }
        if (null === $price && $crawler->filter('a[href*="_service_download.php?t=free"]')->count()) {
            $price = 0.0;
        }

        $description = $crawler->filter('.rte.fulldescription')->count() ? $this->clean($crawler->filter('.rte.fulldescription')->text('')) : null;

        return [
            'id' => $id,
            'name' => $this->clean($name->text('')),
            'sku' => $this->nullIfEmpty($crawler->filter('[itemprop="sku"]')->count() ? $this->clean($crawler->filter('[itemprop="sku"]')->text('')) : null),
            'summary' => $this->nullIfEmpty($crawler->filter('#short_description_content')->count() ? $this->clean($crawler->filter('#short_description_content')->text('')) : null),
            'description' => null === $description ? null : mb_substr($description, 0, 8000),
            'priceEur' => $price,
            'author' => $this->nullIfEmpty($info['author'] ?? null),
            'version' => $this->nullIfEmpty($info['module version'] ?? null),
            'releasedAt' => $this->date($info['release date'] ?? null),
            'dolibarrMin' => $dolMin,
            'dolibarrMax' => $dolMax,
            'phpMin' => $phpMin,
            'phpMax' => $phpMax,
            'updatesAccess' => $this->nullIfEmpty($info['access to download and updates'] ?? null),
        ];
    }

    /** "V18 - V22" → ["18.0", "22.0"] ; "7.4 - 8.4" → ["7.4", "8.4"] ; "V20" → ["20.0", "20.0"] */
    public function range(?string $value): array
    {
        if (null === $value || !preg_match_all('/v?\s*(\d+(?:\.\d+)?)/i', $value, $m)) {
            return [null, null];
        }
        $versions = array_map(static fn (string $v) => str_contains($v, '.') ? $v : $v.'.0', $m[1]);

        return [$versions[0], $versions[count($versions) - 1]];
    }

    /** "20.00 €", "1 250,00 €", "Free" → float|null */
    public function price(string $text): ?float
    {
        $text = $this->clean($text);
        if (preg_match('/^(free|gratuit)/i', $text)) {
            return 0.0;
        }
        if (!preg_match('/(\d[\d\s.,]*)/u', $text, $m)) {
            return null;
        }
        $number = preg_replace('/\s+/u', '', $m[1]);
        if (preg_match('/,\d{1,2}$/', $number)) {
            $number = str_replace(['.', ','], ['', '.'], $number);
        } else {
            $number = str_replace(',', '', $number);
        }

        return round((float) $number, 2);
    }

    /** English page: mm/dd/yyyy → Y-m-d */
    private function date(?string $value): ?string
    {
        if (null !== $value && preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $value, $m) && checkdate((int) $m[1], (int) $m[2], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);
        }

        return null;
    }

    private function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private function nullIfEmpty(?string $value): ?string
    {
        return null === $value || '' === $value ? null : $value;
    }
}

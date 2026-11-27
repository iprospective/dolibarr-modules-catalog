<?php

namespace App\Marketplace;

/**
 * Maps a product of the WooCommerce Store API (/wp-json/wc/store/v1/products)
 * to the store-product shape used by the catalogue (same keys as
 * DolistoreParser::parseProduct()).
 */
final class WooCommerceParser
{
    /** Attribute names (lower-case, accents folded) carrying the Dolibarr compatibility and the version. */
    private const COMPAT_ATTRIBUTES = ['compatibilite dolibarr', 'dolibarr compatibility', 'compatibility', 'compatibilite', 'dolibarr'];
    private const VERSION_ATTRIBUTES = ['version', 'module version', 'version du module'];

    /**
     * @return array<string, mixed> product shape (id, name, sku, summary, description, priceEur, author, version, releasedAt, dolibarrMin, dolibarrMax, phpMin, phpMax, updatesAccess)
     */
    public function parseProduct(array $p, string $defaultAuthor): array
    {
        $attributes = [];
        foreach ($p['attributes'] ?? [] as $attribute) {
            $values = array_map(static fn ($t) => (string) ($t['name'] ?? ''), $attribute['terms'] ?? []);
            $attributes[$this->fold((string) ($attribute['name'] ?? ''))] = implode(', ', array_filter($values));
        }
        $compat = $this->firstOf($attributes, self::COMPAT_ATTRIBUTES);
        [$dolMin, $dolMax] = $this->range($compat);
        $brands = array_values(array_filter(array_map(static fn ($b) => $b['name'] ?? null, $p['brands'] ?? [])));

        $price = null;
        if (isset($p['prices']['price']) && is_numeric($p['prices']['price'])) {
            $price = round((int) $p['prices']['price'] / (10 ** (int) ($p['prices']['currency_minor_unit'] ?? 2)), 2);
            if ('EUR' !== ($p['prices']['currency_code'] ?? 'EUR')) {
                $price = null; // only euros are comparable today
            }
        }

        return [
            'id' => (int) $p['id'],
            'name' => $this->text((string) $p['name']),
            'sku' => '' !== (string) ($p['sku'] ?? '') ? (string) $p['sku'] : null,
            'summary' => $this->nullIfEmpty($this->text((string) ($p['short_description'] ?? ''))),
            'description' => $this->nullIfEmpty(mb_substr($this->text((string) ($p['description'] ?? '')), 0, 8000)),
            'priceEur' => $price,
            'author' => $brands[0] ?? $defaultAuthor,
            'version' => $this->nullIfEmpty($this->firstOf($attributes, self::VERSION_ATTRIBUTES)),
            'releasedAt' => null,
            'dolibarrMin' => $dolMin,
            'dolibarrMax' => $dolMax,
            'phpMin' => null,
            'phpMax' => null,
            'updatesAccess' => null,
            'categories' => array_values(array_map(fn ($c) => $this->text((string) $c['name']), $p['categories'] ?? [])),
            'tags' => array_values(array_map(fn ($t) => $this->text((string) $t['name']), $p['tags'] ?? [])),
        ];
    }

    /** "18.x à 23.x" → ["18.0", "23.0"] ; "v20+" → ["20.0", null] */
    public function range(?string $value): array
    {
        if (null === $value || !preg_match_all('/(?<![\d.])v?(\d{1,2})(?:\.(\d+|x))?/i', $value, $m)) {
            return [null, null];
        }
        $versions = [];
        foreach ($m[1] as $i => $major) {
            $versions[] = $major.'.'.(is_numeric($m[2][$i]) ? $m[2][$i] : '0');
        }
        $open = 1 === count($versions) && preg_match('/\+|et plus|and (above|later)|>=/i', $value);

        return [$versions[0], $open ? null : $versions[count($versions) - 1]];
    }

    private function firstOf(array $attributes, array $names): ?string
    {
        foreach ($names as $name) {
            if (isset($attributes[$name]) && '' !== $attributes[$name]) {
                return $attributes[$name];
            }
        }

        return null;
    }

    private function text(string $html): string
    {
        $html = preg_replace('#<(br|/p|/li|/h\d)\b[^>]*>#i', "\n", $html);

        return trim((string) preg_replace('/[ \t]+/u', ' ', (string) preg_replace("/\n\s*\n+/", "\n", html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    }

    private function fold(string $s): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower(trim($s)));

        return false === $ascii ? mb_strtolower(trim($s)) : $ascii;
    }

    private function nullIfEmpty(?string $v): ?string
    {
        return null === $v || '' === trim($v) ? null : $v;
    }
}

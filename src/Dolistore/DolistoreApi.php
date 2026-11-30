<?php

namespace App\Dolistore;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The REST API of the Dolistore (RM3983), read only: the one Dolibarr itself calls on its page
 * « Find external modules », with the public key it ships (DOLISTORE_API_KEY). Every product of the
 * store, 20 a page (the most the API accepts), 2 s apart like the pages (robots.txt). Holds no
 * category, no PHP version and no download count: the pages still give those that are public.
 */
final class DolistoreApi
{
    private const URL = 'https://www.dolistore.com/api/';
    private const PER_PAGE = 20;
    private const USER_AGENT = 'doli-modules-catalog/0.1 (catalogue of Dolibarr modules; polite crawler)';
    private float $last = 0;

    public function __construct(
        private readonly HttpClientInterface $http,
        #[Autowire('%env(default::DOLISTORE_API_KEY)%')] private readonly ?string $key,
    ) {
    }

    public function available(): bool
    {
        return null !== $this->key && '' !== $this->key;
    }

    /** @return \Generator<int, array> every product, as the API gives it */
    public function products(?int $limit = null): \Generator
    {
        $n = 0;
        for ($page = 1; ; ++$page) {
            $data = $this->call('products', ['limit' => self::PER_PAGE, 'page' => $page]);
            $products = $data['products'] ?? [];
            foreach ($products as $p) {
                yield $p;
                if (null !== $limit && ++$n >= $limit) {
                    return;
                }
            }
            if (\count($products) < self::PER_PAGE || $page * self::PER_PAGE >= (int) ($data['total'] ?? 0)) {
                return;
            }
        }
    }

    /**
     * A product of the API in the form of DolistoreParser::parseProduct(): what the API does not
     * give is left out (not null), so that it does not erase what the pages gave.
     */
    public static function toProduct(array $p, DolistoreParser $parser): array
    {
        [$min] = $parser->range($p['dolibarr_min'] ?? null);
        [, $max] = $parser->range($p['dolibarr_max'] ?? null);
        $clean = static fn ($v) => null === $v || '' === trim((string) $v) ? null : trim(html_entity_decode(strip_tags((string) $v), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return array_filter([
            'id' => (int) $p['id'],
            'name' => $clean($p['label'] ?? null),
            'summary' => $clean($p['description'] ?? null),
            'priceEur' => isset($p['price_ht']) && is_numeric($p['price_ht']) ? round((float) $p['price_ht'], 2) : null,
            'author' => $clean($p['editor'] ?? null),
            'version' => $clean($p['module_version'] ?? null),
            'dolibarrMin' => $min,
            'dolibarrMax' => $max ?? $min,
            'ref' => $clean($p['ref'] ?? null),
            'createdAt' => $clean($p['datec'] ?? null),
            'updatedAt' => $clean($p['tms'] ?? null),
        ], static fn ($v) => null !== $v);
    }

    private function call(string $resource, array $query): array
    {
        $wait = $this->last + 2.0 - microtime(true);
        if ($wait > 0) {
            usleep((int) ($wait * 1_000_000));
        }
        $this->last = microtime(true);
        $response = $this->http->request('GET', self::URL.$resource, [
            'query' => $query + ['apikey' => $this->key],
            'headers' => ['DOLAPIKEY' => (string) $this->key, 'User-Agent' => self::USER_AGENT, 'Accept' => 'application/json'],
            'timeout' => 30,
        ]);
        $data = $response->toArray(false);
        if (200 !== $response->getStatusCode()) {
            throw new \RuntimeException(sprintf('API du Dolistore : %d %s', $response->getStatusCode(), $data['error']['message'] ?? ''));
        }

        return $data;
    }
}

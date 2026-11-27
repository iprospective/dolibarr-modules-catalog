<?php

namespace App\Tests\Dolistore;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Serves the fictional Dolistore pages of tests/fixtures/dolistore and records the requested URLs. */
final class FixtureHttpClient
{
    private const DIR = __DIR__.'/../fixtures/dolistore';

    /** @var string[] */
    public array $requests = [];

    /** @var array<string, int> url pattern => status to answer instead of the fixture */
    public array $statusOverrides = [];

    public function client(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url) {
            $this->requests[] = $url;
            foreach ($this->statusOverrides as $pattern => $status) {
                if (str_contains($url, $pattern)) {
                    return new MockResponse('', ['http_code' => $status]);
                }
            }
            $parts = parse_url($url);
            parse_str($parts['query'] ?? '', $q);
            $file = match (true) {
                str_ends_with($parts['path'], 'robots.txt') => 'robots.txt',
                str_ends_with($parts['path'], 'product.php') => 'product-'.$q['id'].'.html',
                isset($q['cat']) => 'listing-'.$q['cat'].'-p'.($q['p'] ?? 1).'.html',
                default => 'home.html',
            };
            $path = self::DIR.'/'.$file;

            return is_file($path)
                ? new MockResponse((string) file_get_contents($path))
                : new MockResponse('not found', ['http_code' => 404]);
        });
    }
}

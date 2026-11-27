<?php

namespace App\Dolistore;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Polite HTTP access to the public pages of the Dolistore.
 *
 * - waits at least the robots.txt Crawl-delay (2 s today) between two requests;
 * - keeps every fetched page on disk, so pages are re-parsed without being
 *   re-fetched (and an interrupted crawl resumes where it stopped);
 * - generic User-Agent, no cookies, no login.
 */
class DolistoreClient
{
    public const BASE_URL = 'https://www.dolistore.com/';
    private const USER_AGENT = 'doli-modules-catalog/0.1 (catalogue of Dolibarr modules; polite crawler)';

    private float $lastRequestAt = 0.0;
    private ?float $crawlDelay = null;

    /** @var callable(float): void */
    private $sleeper;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%kernel.project_dir%/var/collect/dolistore')]
        private readonly string $cacheDir,
        private readonly float $minDelay = 2.0,
        ?callable $sleeper = null,
    ) {
        $this->sleeper = $sleeper ?? static fn (float $seconds) => usleep((int) ($seconds * 1_000_000));
    }

    /**
     * Returns the HTML of a page, from the cache when it is younger than $maxAge seconds.
     * Returns null on 404 (unknown product).
     */
    public function get(string $path, array $query, int $maxAge): ?string
    {
        $file = $this->cacheFile($path, $query);
        if (is_file($file) && (time() - filemtime($file)) < $maxAge) {
            $content = (string) file_get_contents($file);

            return '' === $content ? null : $content;
        }

        $content = $this->fetch($path, $query);
        if (!is_dir(\dirname($file))) {
            mkdir(\dirname($file), 0775, true);
        }
        file_put_contents($file, $content ?? '');

        return $content;
    }

    public function url(string $path, array $query = []): string
    {
        return self::BASE_URL.ltrim($path, '/').([] === $query ? '' : '?'.http_build_query($query));
    }

    public function crawlDelay(): float
    {
        if (null === $this->crawlDelay) {
            $this->crawlDelay = $this->minDelay;
            try {
                $this->throttle();
                $robots = $this->httpClient->request('GET', $this->url('robots.txt'), ['headers' => ['User-Agent' => self::USER_AGENT]])->getContent(false);
                if (preg_match('/^\s*Crawl-delay:\s*([\d.]+)/mi', $robots, $m)) {
                    $this->crawlDelay = max($this->minDelay, (float) $m[1]);
                }
            } catch (\Throwable) {
                // keep the minimum delay
            }
        }

        return $this->crawlDelay;
    }

    private function fetch(string $path, array $query): ?string
    {
        $attempts = 0;
        while (true) {
            ++$attempts;
            $this->crawlDelay();
            $this->throttle();
            $response = $this->httpClient->request('GET', $this->url($path, $query), [
                'headers' => ['User-Agent' => self::USER_AGENT, 'Accept-Language' => 'en'],
                'timeout' => 30,
            ]);
            $status = $response->getStatusCode();
            if (404 === $status || 410 === $status) {
                return null;
            }
            if ($status >= 200 && $status < 300) {
                return $response->getContent();
            }
            if ($attempts >= 3 || ($status < 500 && 429 !== $status)) {
                throw new \RuntimeException(sprintf('Dolistore answered HTTP %d for %s', $status, $this->url($path, $query)));
            }
            ($this->sleeper)($this->crawlDelay() * 5 * $attempts); // back off on 429 / 5xx
        }
    }

    private function throttle(): void
    {
        $delay = $this->crawlDelay ?? $this->minDelay;
        $wait = $this->lastRequestAt + $delay - microtime(true);
        if ($this->lastRequestAt > 0 && $wait > 0) {
            ($this->sleeper)($wait);
        }
        $this->lastRequestAt = microtime(true);
    }

    private function cacheFile(string $path, array $query): string
    {
        ksort($query);
        $name = preg_replace('/[^a-z0-9]+/i', '-', trim(basename($path, '.php').'-'.http_build_query($query, '', '-'), '-'));

        return $this->cacheDir.'/'.$name.'.html';
    }
}

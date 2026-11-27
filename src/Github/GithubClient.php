<?php

namespace App\Github;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Minimal GitHub REST client for the search API. Works anonymously (10 search
 * requests / minute) or with an optional GITHUB_TOKEN (30 / minute). Waits for
 * the rate-limit reset instead of failing.
 */
class GithubClient
{
    private const API = 'https://api.github.com';
    private const MAX_RESULTS = 1000; // hard limit of the search API per query

    /** @var callable(float): void */
    private $sleeper;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%env(default::GITHUB_TOKEN)%')]
        private readonly ?string $token = null,
        ?callable $sleeper = null,
    ) {
        $this->sleeper = $sleeper ?? static fn (float $seconds) => usleep((int) ($seconds * 1_000_000));
    }

    /**
     * Iterates over all results of a search (repositories or issues), up to the
     * 1000-result limit of the API.
     *
     * @return iterable<array<string, mixed>>
     */
    public function search(string $type, string $query, ?int &$totalCount = null): iterable
    {
        $page = 1;
        do {
            $data = $this->get('/search/'.$type, ['q' => $query, 'per_page' => 100, 'page' => $page]);
            $totalCount = (int) ($data['total_count'] ?? 0);
            $items = $data['items'] ?? [];
            yield from $items;
            ++$page;
        } while (100 === count($items) && ($page - 1) * 100 < min($totalCount, self::MAX_RESULTS));
    }

    public function totalCount(string $type, string $query): int
    {
        return (int) ($this->get('/search/'.$type, ['q' => $query, 'per_page' => 1])['total_count'] ?? 0);
    }

    private function get(string $path, array $query): array
    {
        for ($attempt = 1; ; ++$attempt) {
            $headers = ['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'doli-modules-catalog'];
            if (null !== $this->token && '' !== $this->token) {
                $headers['Authorization'] = 'Bearer '.$this->token;
            }
            $response = $this->httpClient->request('GET', self::API.$path, ['query' => $query, 'headers' => $headers, 'timeout' => 30]);
            $status = $response->getStatusCode();
            $responseHeaders = $response->getHeaders(false);

            if (200 === $status) {
                // spread the requests: wait for the reset when the quota is exhausted
                if ('0' === ($responseHeaders['x-ratelimit-remaining'][0] ?? null)) {
                    $this->waitUntil((int) ($responseHeaders['x-ratelimit-reset'][0] ?? 0));
                }

                return $response->toArray();
            }
            if ((403 === $status || 429 === $status) && $attempt < 5) {
                $retryAfter = (int) ($responseHeaders['retry-after'][0] ?? 0);
                if ($retryAfter > 0) {
                    ($this->sleeper)((float) $retryAfter);
                } else {
                    $this->waitUntil((int) ($responseHeaders['x-ratelimit-reset'][0] ?? time() + 60));
                }
                continue;
            }
            if ($status >= 500 && $attempt < 3) {
                ($this->sleeper)(5.0 * $attempt);
                continue;
            }

            throw new \RuntimeException(sprintf('GitHub API answered HTTP %d for %s', $status, $path));
        }
    }

    private function waitUntil(int $resetTimestamp): void
    {
        $wait = $resetTimestamp - time() + 1;
        ($this->sleeper)((float) max(1, min($wait, 3600)));
    }
}

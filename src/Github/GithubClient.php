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
        // GitHub sometimes returns a short page (99 items) in the MIDDLE of the results: never stop on
        // a short page, only once the announced total is reached or on an empty page
        $page = 1;
        do {
            $data = $this->get('/search/'.$type, ['q' => $query, 'per_page' => 100, 'page' => $page]);
            $totalCount = (int) ($data['total_count'] ?? 0);
            $items = $data['items'] ?? [];
            yield from $items;
            ++$page;
        } while ([] !== $items && ($page - 1) * 100 < min($totalCount, self::MAX_RESULTS));
    }

    /**
     * All results of a search, beyond the 1000-result limit: the creation period is halved
     * until each slice holds at most 1000 results. A single day still over the limit is read up
     * to 1000 and reported in $truncated (it never happens silently).
     *
     * @param list<string> $truncated
     *
     * @return iterable<array<string, mixed>>
     */
    public function searchComplete(string $type, string $query, \DateTimeImmutable $from, \DateTimeImmutable $to, array &$truncated = []): iterable
    {
        $range = static fn (\DateTimeImmutable $a, \DateTimeImmutable $b) => sprintf('%s created:%s..%s', $query, $a->format('Y-m-d'), $b->format('Y-m-d'));
        $count = $this->totalCount($type, $range($from, $to));
        if (0 === $count) {
            return;
        }
        $days = (int) $from->diff($to)->days;
        if ($count <= self::MAX_RESULTS || $days < 1) {
            if ($count > self::MAX_RESULTS) {
                $truncated[] = $range($from, $to).' ('.$count.')';
            }
            yield from $this->search($type, $range($from, $to));

            return;
        }
        $middle = $from->modify(sprintf('+%d days', intdiv($days, 2)));
        yield from $this->searchComplete($type, $query, $from, $middle, $truncated);
        yield from $this->searchComplete($type, $query, $middle->modify('+1 day'), $to, $truncated);
    }

    /** Every repository owned by a user or an organisation (forks included: the caller decides). @return iterable<array<string, mixed>> */
    public function ownerRepositories(string $owner): iterable
    {
        return $this->paginate('/users/'.rawurlencode($owner).'/repos', ['type' => 'owner']);
    }

    /** The public members of an organisation (none for a user account). @return list<string> logins */
    public function publicMembers(string $owner): array
    {
        try {
            return array_values(array_filter(array_map(static fn ($m) => $m['login'] ?? null, iterator_to_array($this->paginate('/orgs/'.rawurlencode($owner).'/public_members', []), false))));
        } catch (\RuntimeException) {
            return []; // 404: a user, not an organisation
        }
    }

    /** The forks of a repository ("owner/name"). @return iterable<array<string, mixed>> */
    public function forks(string $fullName): iterable
    {
        return $this->paginate('/repos/'.$fullName.'/forks', ['sort' => 'newest']);
    }

    /**
     * The GitHub account(s) GitHub itself ties the commits signed $name in $repository to (RM3976):
     * GitHub links a commit to an account by its address — not by a likeness of names. Only the
     * commits whose author name is exactly $name count.
     *
     * @return array<string, int> login => commits (empty: none tied to an account)
     */
    public function commitAccounts(string $repository, string $name): array
    {
        $data = $this->get('/search/commits', ['q' => sprintf('repo:%s author-name:"%s"', $repository, str_replace('"', '', $name)), 'per_page' => 30]);
        $logins = [];
        foreach ($data['items'] ?? [] as $item) {
            $login = $item['author']['login'] ?? null;
            if (null !== $login && 0 === strcasecmp(trim((string) ($item['commit']['author']['name'] ?? '')), trim($name)) && !preg_match('/\[bot\]/', $login)) {
                $logins[mb_strtolower($login)] = ($logins[mb_strtolower($login)] ?? 0) + 1;
            }
        }

        return $logins;
    }

    /**
     * The GitHub account an address is tied to (RM4009): GitHub shows the commits it signed under that
     * account. Read on one commit signed by the address, anywhere on GitHub; null: tied to no account.
     */
    public function emailAccount(string $email): ?string
    {
        $data = $this->get('/search/commits', ['q' => sprintf('author-email:%s', $email), 'per_page' => 5]);
        foreach ($data['items'] ?? [] as $item) {
            $login = $item['author']['login'] ?? null;
            if (null !== $login && 0 === strcasecmp(trim((string) ($item['commit']['author']['email'] ?? '')), $email) && !preg_match('/\[bot\]/', $login)) {
                return mb_strtolower($login);
            }
        }

        return null;
    }

    /**
     * The downloads of the files attached to the releases of a repository (RM4009): what GitHub counts.
     * The source archives GitHub builds itself are not counted. Null: the repository cannot be read.
     */
    public function releaseDownloads(string $fullName): ?int
    {
        try {
            $total = 0;
            foreach ($this->paginate('/repos/'.$fullName.'/releases', []) as $release) {
                foreach ($release['assets'] ?? [] as $asset) {
                    $total += (int) ($asset['download_count'] ?? 0);
                }
            }

            return $total;
        } catch (\RuntimeException) {
            return null;
        }
    }

    public function hasToken(): bool
    {
        return null !== $this->token && '' !== $this->token;
    }

    /** @return iterable<array<string, mixed>> */
    private function paginate(string $path, array $query): iterable
    {
        for ($page = 1; ; ++$page) {
            $items = $this->get($path, $query + ['per_page' => 100, 'page' => $page]);
            yield from $items;
            if (count($items) < 100) {
                return;
            }
        }
    }

    public function totalCount(string $type, string $query): int
    {
        return (int) ($this->get('/search/'.$type, ['q' => $query, 'per_page' => 1])['total_count'] ?? 0);
    }

    private function get(string $path, array $query): array
    {
        $useToken = null !== $this->token && '' !== $this->token;
        for ($attempt = 1; ; ++$attempt) {
            $headers = ['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'doli-modules-catalog'];
            if ($useToken) {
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
            // some organisations (Dolibarr) refuse classic personal access tokens: their public data
            // is read anonymously instead of failing
            if (403 === $status && $useToken && str_contains($response->getContent(false), 'forbids access via a personal access token')) {
                $useToken = false;
                continue;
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

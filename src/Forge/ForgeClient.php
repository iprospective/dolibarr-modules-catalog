<?php

namespace App\Forge;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Lists the public projects of the forges of forges.yaml that may hold Dolibarr modules: GitLab
 * (v4), Gitea / Forgejo (v1), SourceForge (search page + REST), Packagist (packages whose
 * repository is not on GitHub). Anonymous, polite (waits on 429), deduplicated by project URL.
 */
class ForgeClient
{
    private const UA = ['User-Agent' => 'doli-modules-catalog (+https://dolibarr-modules.iprospective.fr)'];

    /** @var callable(float): void */
    private $sleeper;

    public function __construct(private readonly HttpClientInterface $http, ?callable $sleeper = null)
    {
        $this->sleeper = $sleeper ?? static fn (float $s) => usleep((int) ($s * 1_000_000));
    }

    /**
     * @param array{type: string, name: string, url: string} $forge
     *
     * @return iterable<ForgeProject>
     */
    public function projects(string $key, array $forge, array $queries, array $topics): iterable
    {
        $seen = [];
        $all = match ($forge['type']) {
            'gitlab' => $this->gitlab($key, $forge, $queries, $topics),
            'gitea', 'gogs' => $this->gitea($key, $forge, $queries, $topics),
            'sourceforge' => $this->sourceforge($key, $forge, $queries),
            'packagist' => $this->packagist($key, $forge, $queries),
            default => throw new \InvalidArgumentException("Type de forge inconnu : {$forge['type']}"),
        };
        foreach ($all as $project) {
            if (!isset($seen[$project->htmlUrl])) {
                $seen[$project->htmlUrl] = true;
                yield $project;
            }
        }
    }

    private function gitlab(string $key, array $forge, array $queries, array $topics): iterable
    {
        $base = rtrim($forge['url'], '/');
        // "all: true": every public project of the forge (the forge of an editor, whose modules do
        // not all say "dolibarr"); "groups: [owner/group]": every public project of these groups and
        // their subgroups (the space of an editor on a shared instance, never read as a whole)
        $searches = !empty($forge['all']) || !empty($forge['groups']) ? [['visibility' => 'public']]
            : [...array_map(static fn ($q) => ['search' => $q], $queries), ...array_map(static fn ($t) => ['topic' => $t], $topics)];
        $endpoints = !empty($forge['groups'])
            ? array_map(static fn (string $g) => [$base.'/api/v4/groups/'.rawurlencode($g).'/projects', ['include_subgroups' => 'true']], (array) $forge['groups'])
            : [[$base.'/api/v4/projects', []]];
        foreach ($endpoints as [$endpoint, $extra]) {
            foreach ($searches as $criteria) {
                for ($page = 1; $page <= 50; ++$page) {
                    [$items, $headers] = $this->get($endpoint, $criteria + $extra + ['per_page' => 100, 'page' => $page, 'order_by' => 'id', 'sort' => 'asc']);
                    foreach ($items as $p) {
                        yield new ForgeProject($key, $forge['name'], $p['path_with_namespace'], $p['web_url'], $p['http_url_to_repo'] ?? null,
                            stars: (int) ($p['star_count'] ?? 0), forks: $p['forks_count'] ?? null,
                            fork: isset($p['forked_from_project']), forkParent: $p['forked_from_project']['path_with_namespace'] ?? null,
                            pushedAt: $p['last_activity_at'] ?? null, description: $p['description'] ?? null, archived: (bool) ($p['archived'] ?? false),
                            owner: $p['namespace']['full_path'] ?? null);
                    }
                    if (\count($items) < 100 || '' === ($headers['x-next-page'][0] ?? '')) {
                        break;
                    }
                }
            }
        }
    }

    private function gitea(string $key, array $forge, array $queries, array $topics): iterable
    {
        $base = rtrim($forge['url'], '/');
        $searches = !empty($forge['all']) ? [['q' => '']]
            : [...array_map(static fn ($q) => ['q' => $q, 'includeDesc' => 'true'], $queries), ...array_map(static fn ($t) => ['q' => $t, 'topic' => 'true'], $topics)];
        foreach ($searches as $criteria) {
            $seen = [];
            for ($page = 1; $page <= 50; ++$page) {
                [$body] = $this->get($base.'/api/v1/repos/search', $criteria + ['limit' => 50, 'page' => $page]);
                $items = $body['data'] ?? [];
                // an old Gogs ignores "page": the same page again ends the search
                if ([] !== $items && isset($seen[$items[0]['full_name'] ?? ''])) {
                    break;
                }
                foreach ($items as $p) {
                    $seen[$p['full_name'] ?? ''] = true;
                    yield new ForgeProject($key, $forge['name'], $p['full_name'], $p['html_url'], $p['clone_url'] ?? null,
                        stars: (int) ($p['stars_count'] ?? 0), forks: $p['forks_count'] ?? null,
                        fork: (bool) ($p['fork'] ?? false), forkParent: $p['parent']['full_name'] ?? null,
                        pushedAt: $p['updated_at'] ?? null, description: $p['description'] ?? null, archived: (bool) ($p['archived'] ?? false),
                        owner: $p['owner']['login'] ?? $p['owner']['username'] ?? null);
                }
                if (\count($items) < 50) {
                    break;
                }
            }
        }
    }

    /** SourceForge: the search page lists projects; their git repositories are cloned, else their latest .zip is read. */
    private function sourceforge(string $key, array $forge, array $queries): iterable
    {
        $base = rtrim($forge['url'], '/');
        foreach ($queries as $q) {
            for ($page = 1; $page <= 20; ++$page) {
                $html = $this->getText($base.'/directory/', ['q' => $q, 'page' => $page]);
                preg_match_all('#href="/projects/([a-z0-9][a-z0-9._-]*)/"#', $html, $m);
                $names = array_values(array_unique($m[1]));
                if ([] === $names) {
                    break;
                }
                foreach ($names as $name) {
                    [$rest] = $this->get($base.'/rest/p/'.$name, []);
                    if ([] === $rest) {
                        continue;
                    }
                    $html_url = $base.'/projects/'.$name.'/';
                    $description = $rest['short_description'] ?? null;
                    $gits = array_values(array_filter($rest['tools'] ?? [], static fn ($t) => 'git' === ($t['name'] ?? null)));
                    foreach ($gits as $tool) {
                        yield new ForgeProject($key, $forge['name'], $name.'/'.$tool['mount_point'], $html_url.($tool['mount_point'] !== 'code' ? $tool['mount_point'].'/' : ''),
                            'https://git.code.sf.net/p/'.$name.'/'.$tool['mount_point'], description: $description, owner: $name);
                    }
                    if ([] === $gits && null !== ($zip = $this->sourceforgeLatestZip($base, $name))) {
                        yield new ForgeProject($key, $forge['name'], $name, $html_url, null, archiveUrl: $zip, description: $description, owner: $name);
                    }
                }
                if (!str_contains($html, 'page='.($page + 1))) {
                    break;
                }
            }
        }
    }

    private function sourceforgeLatestZip(string $base, string $name): ?string
    {
        $rss = $this->getText($base.'/projects/'.$name.'/rss', ['path' => '/']);
        // items are listed newest first
        if (preg_match_all('#<link>(https://sourceforge\.net/projects/'.preg_quote($name, '#').'/files/[^<]+\.zip/download)</link>#i', $rss, $m)) {
            return $m[1][0];
        }

        return null;
    }

    /** Packagist: packages about Dolibarr whose repository is NOT on GitHub (GitHub is collected apart). */
    private function packagist(string $key, array $forge, array $queries): iterable
    {
        $base = rtrim($forge['url'], '/');
        foreach ($queries as $q) {
            $url = $base.'/search.json?'.http_build_query(['q' => $q, 'per_page' => 100]);
            for ($page = 1; $page <= 20 && null !== $url; ++$page) {
                [$body] = $this->get($url, []);
                foreach ($body['results'] ?? [] as $r) {
                    $repo = (string) ($r['repository'] ?? '');
                    if ('' === $repo || 1 === preg_match('#^https?://(www\.)?github\.com/#i', $repo) || 1 !== preg_match('#^https://#', $repo)) {
                        continue;
                    }
                    $repo = preg_replace('#\.git$#', '', $repo);
                    $host = (string) parse_url($repo, PHP_URL_HOST);
                    yield new ForgeProject($key, $host, trim((string) parse_url($repo, PHP_URL_PATH), '/'), $repo, $repo.'.git',
                        stars: (int) ($r['favers'] ?? 0), description: $r['description'] ?? null);
                }
                $url = $body['next'] ?? null;
            }
        }
    }

    /** @return array{0: array, 1: array<string, list<string>>} decoded JSON (or [] on 404) and headers */
    private function get(string $url, array $query): array
    {
        for ($attempt = 0; ; ++$attempt) {
            $response = $this->http->request('GET', $url, ['query' => $query, 'headers' => self::UA, 'timeout' => 30]);
            $status = $response->getStatusCode();
            if (429 === $status && $attempt < 5) {
                ($this->sleeper)((float) max(5, (int) ($response->getHeaders(false)['retry-after'][0] ?? 30)));
                continue;
            }
            if (404 === $status || 410 === $status) {
                return [[], []];
            }

            return [$response->toArray(), $response->getHeaders()];
        }
    }

    private function getText(string $url, array $query): string
    {
        $response = $this->http->request('GET', $url, ['query' => $query, 'headers' => self::UA, 'timeout' => 30]);

        return 404 === $response->getStatusCode() ? '' : $response->getContent();
    }
}

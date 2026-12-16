<?php

namespace App\Quality\Audit;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The known vulnerabilities of a version of a library, from the public database OSV (osv.dev, RM4135):
 * only the name and the version of the library are sent. Answers are kept for a while: a version of a
 * library does not change, but new advisories are published — an answer older than the time to live is
 * asked again.
 */
final class OsvClient
{
    public const TTL = 30 * 86400;

    /** @var array<string, array{at: int, v: list<array{id: string, summary: string}>}>|null */
    private ?array $cache = null;

    public function __construct(private readonly HttpClientInterface $http, private readonly string $cacheFile, private readonly int $ttl = self::TTL)
    {
    }

    /**
     * @param list<array{ecosystem: string, name: string, version: string}> $libs
     *
     * @return array<string, list<array{id: string, summary: string}>> « ecosystem:name@version » => vulnerabilities
     */
    public function vulnerabilities(array $libs): array
    {
        $this->load();
        $todo = [];
        foreach ($libs as $l) {
            $k = $l['ecosystem'].':'.$l['name'].'@'.$l['version'];
            if (!isset($this->cache[$k]['at']) || $this->cache[$k]['at'] < time() - $this->ttl) {
                $todo[$k] = $l;
            }
        }
        foreach (array_chunk($todo, 500, true) as $chunk) {
            try {
                $r = $this->http->request('POST', 'https://api.osv.dev/v1/querybatch', ['timeout' => 60, 'json' => ['queries' => array_map(
                    static fn ($l) => ['package' => ['ecosystem' => $l['ecosystem'], 'name' => $l['name']], 'version' => $l['version']], array_values($chunk))]])->toArray();
            } catch (\Throwable) {
                continue; // not this time: asked again next time
            }
            foreach (array_keys($chunk) as $i => $k) {
                $this->cache[$k] = ['at' => time(), 'v' => array_map(static fn ($v) => ['id' => (string) ($v['id'] ?? ''), 'summary' => ''], $r['results'][$i]['vulns'] ?? [])];
            }
        }
        $this->save();
        $out = [];
        foreach ($libs as $l) {
            $k = $l['ecosystem'].':'.$l['name'].'@'.$l['version'];
            $out[$k] = $this->cache[$k]['v'] ?? [];
        }

        return $out;
    }

    private function load(): void
    {
        if (null !== $this->cache) {
            return;
        }
        $read = is_file($this->cacheFile) ? (json_decode((string) file_get_contents($this->cacheFile), true) ?: []) : [];
        // an answer without its date (first format of the cache) is asked again
        $this->cache = array_filter($read, static fn ($e) => \is_array($e) && isset($e['at'], $e['v']));
    }

    private function save(): void
    {
        @mkdir(\dirname($this->cacheFile), 0775, true);
        file_put_contents($this->cacheFile.'.tmp', json_encode($this->cache, JSON_UNESCAPED_SLASHES));
        rename($this->cacheFile.'.tmp', $this->cacheFile);
    }
}

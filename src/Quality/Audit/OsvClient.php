<?php

namespace App\Quality\Audit;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The known vulnerabilities of a version of a library, from the public database OSV (osv.dev, RM4135):
 * only the name and the version of the library are sent. Answers are kept (a version of a library does
 * not change; a new advisory is caught when the cache is emptied).
 */
final class OsvClient
{
    /** @var array<string, list<array{id: string, summary: string}>>|null */
    private ?array $cache = null;

    public function __construct(private readonly HttpClientInterface $http, private readonly string $cacheFile)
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
            if (!isset($this->cache[$k])) {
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
                $this->cache[$k] = array_map(static fn ($v) => ['id' => (string) ($v['id'] ?? ''), 'summary' => ''], $r['results'][$i]['vulns'] ?? []);
            }
        }
        $this->save();
        $out = [];
        foreach ($libs as $l) {
            $k = $l['ecosystem'].':'.$l['name'].'@'.$l['version'];
            $out[$k] = $this->cache[$k] ?? [];
        }

        return $out;
    }

    private function load(): void
    {
        $this->cache ??= is_file($this->cacheFile) ? (json_decode((string) file_get_contents($this->cacheFile), true) ?: []) : [];
    }

    private function save(): void
    {
        @mkdir(\dirname($this->cacheFile), 0775, true);
        file_put_contents($this->cacheFile.'.tmp', json_encode($this->cache, JSON_UNESCAPED_SLASHES));
        rename($this->cacheFile.'.tmp', $this->cacheFile);
    }
}

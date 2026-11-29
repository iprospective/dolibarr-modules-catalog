<?php

namespace App\Docs;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The raw store (RM3947): the files fetched from the repositories of the modules (README, changelog…),
 * kept as they were read, with the commit they come from. The catalogue can then be processed again
 * (new parser, new extraction) without fetching anything, and a new collection fetches only the
 * repositories whose commit changed.
 *
 * Layout: <root>/git/<host>/<path of the repository>/{meta.json, files/<path in the repository>}.
 * Data, never in git: RAW_DIR (var/raw by default; outside the releases in production).
 */
final class RawStore
{
    private readonly string $root;

    public function __construct(
        #[Autowire('%env(RAW_DIR)%')] string $rawDir,
        #[Autowire('%kernel.project_dir%')] string $projectDir,
    ) {
        $this->root = rtrim(str_starts_with($rawDir, '/') ? $rawDir : $projectDir.'/'.$rawDir, '/');
    }

    public function root(): string
    {
        return $this->root;
    }

    /** The folder of a repository, from its clone URL (https://host/owner/repo[.git]). */
    public function repoDir(string $url): string
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? 'local');
        $path = preg_replace('/\.git$/', '', trim($parts['path'] ?? '', '/'));
        $segments = array_filter(explode('/', $path), static fn ($s) => '' !== $s);

        return $this->root.'/git/'.self::safe($host).'/'.implode('/', array_map(self::safe(...), $segments ?: ['_']));
    }

    /** @return array{url: string, commit: string, fetched_at: string, files: array<string, int>}|null */
    public function meta(string $url): ?array
    {
        $file = $this->repoDir($url).'/meta.json';
        if (!is_file($file)) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($file), true);

        return is_array($meta) ? $meta : null;
    }

    /**
     * Replaces what is kept of a repository (written aside, then swapped: never half a repository).
     *
     * @param array<string, string> $files path in the repository => content
     */
    public function save(string $url, string $commit, array $files): void
    {
        $fs = new Filesystem();
        $dir = $this->repoDir($url);
        $tmp = $dir.'.tmp-'.bin2hex(random_bytes(4));
        $fs->mkdir($tmp.'/files');
        $sizes = [];
        foreach ($files as $path => $content) {
            $target = $tmp.'/files/'.self::safePath($path);
            $fs->mkdir(\dirname($target));
            file_put_contents($target, $content);
            $sizes[$path] = \strlen($content);
        }
        file_put_contents($tmp.'/meta.json', json_encode(['url' => $url, 'commit' => $commit, 'fetched_at' => date(DATE_ATOM), 'files' => $sizes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if (is_dir($dir)) {
            $fs->remove($dir);
        }
        $fs->rename($tmp, $dir);
    }

    /** Marks a repository as checked now (same commit: nothing else changes but its branches). */
    public function touch(string $url, ?array $branches = null): void
    {
        $meta = $this->meta($url);
        if (null !== $meta) {
            $meta['fetched_at'] = date(DATE_ATOM);
            if (null !== $branches) {
                $meta['branches'] = array_values($branches);
            }
            file_put_contents($this->repoDir($url).'/meta.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }

    public function read(string $url, string $path): ?string
    {
        $file = $this->repoDir($url).'/files/'.self::safePath($path);

        return is_file($file) ? (string) file_get_contents($file) : null;
    }

    private static function safe(string $segment): string
    {
        $segment = preg_replace('/[^A-Za-z0-9._-]/', '_', $segment);

        return '' === trim($segment, '.') ? '_' : $segment;
    }

    private static function safePath(string $path): string
    {
        return implode('/', array_map(self::safe(...), array_filter(explode('/', $path), static fn ($s) => '' !== $s)));
    }
}

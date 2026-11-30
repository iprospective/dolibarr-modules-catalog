<?php

namespace App\Analysis;

use App\Docs\DocsFetcher;
use App\Docs\RawStore;
use App\Entity\Module;
use App\Twig\DocsExtension;

/**
 * What the analysis pipeline looks at for one module (RM3986): the module itself (its record, its
 * descriptor, its listings) and the files of its repositories kept in the raw store (app:collect:docs),
 * read lazily. Only the files of the module folders count: a repository holding several modules
 * gives each one its own folder.
 */
final class ModuleSubject
{
    /**
     * @param array<string, array{commit: string, roots: list<string>, files: list<string>}> $repositories url => what the store keeps
     */
    public function __construct(private readonly Module $module, private readonly array $repositories, private readonly RawStore $store)
    {
    }

    public function module(): Module
    {
        return $this->module;
    }

    /** At least one repository of the module is in the raw store. */
    public function hasRepository(): bool
    {
        return [] !== $this->repositories;
    }

    /** @return list<string> the commits read, "url@commit" */
    public function commits(): array
    {
        return array_map(static fn ($url, $r) => $url.'@'.$r['commit'], array_keys($this->repositories), $this->repositories);
    }

    /**
     * The PHP files of the module folders: url, path in the repository, path in the module folder.
     *
     * @return iterable<array{url: string, path: string, rel: string}>
     */
    public function phpFiles(?string $relPattern = null): iterable
    {
        foreach ($this->codeFiles($relPattern) as $f) {
            if (str_ends_with(strtolower($f['path']), '.php')) {
                yield $f;
            }
        }
    }

    /**
     * The SQL files of the module folders (sql/*.sql, RM4008).
     *
     * @return iterable<array{url: string, path: string, rel: string}>
     */
    public function sqlFiles(): iterable
    {
        foreach ($this->codeFiles('#^sql/[^/]+\.sql$#i') as $f) {
            yield $f;
        }
    }

    /** @return iterable<array{url: string, path: string, rel: string}> */
    private function codeFiles(?string $relPattern): iterable
    {
        foreach ($this->repositories as $url => $repo) {
            $roots = array_map(static fn ($r) => '' === trim($r, '/.') ? '' : trim($r, '/').'/', $repo['roots'] ?: ['']);
            foreach ($repo['files'] as $path) {
                if (null === DocsFetcher::codeRank($path, $roots)) {
                    continue;
                }
                $root = '';
                foreach ($roots as $r) {
                    if (str_starts_with($path, $r) && \strlen($r) >= \strlen($root)) {
                        $root = $r;
                    }
                }
                $rel = substr($path, \strlen($root));
                if (null === $relPattern || preg_match($relPattern, $rel)) {
                    yield ['url' => $url, 'path' => $path, 'rel' => $rel];
                }
            }
        }
    }

    public function read(string $url, string $path): string
    {
        return $this->store->read($url, $path) ?? '';
    }

    /** A link to a file (and a line) at the commit read. */
    public function link(string $url, string $path, ?int $line = null): string
    {
        $commit = $this->repositories[$url]['commit'] ?? 'HEAD';

        return DocsExtension::bases($url, $commit, '')['blob'].$path.(null !== $line ? '#L'.$line : '');
    }
}

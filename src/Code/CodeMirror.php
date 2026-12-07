<?php

namespace App\Code;

use Symfony\Component\Process\Process;

/**
 * Minimal bare mirrors of the repositories of the modules: the last commit only (depth 1), and when the
 * module is a directory of a larger repository (a collection of modules, a copy of Dolibarr), only the
 * contents of that directory (partial clone: the trees come, the blobs of the directory are fetched
 * on purpose). Updating fetches what changed and forgets the previous commit.
 *
 * Never `git archive` on a partial mirror: it fetches every blob of the repository. The files are read
 * with ls-tree and cat-file, which only touch what is asked.
 */
final class CodeMirror
{
    public const MAX_FILE = 1024 * 1024;     // shown as text up to 1 MB
    public const MAX_ZIP = 100 * 1024 * 1024; // a download up to 100 MB

    public function __construct(private readonly string $codeDir)
    {
    }

    /** The mirror of a GitHub repository, or null when the URL is not one. */
    public function dir(string $url): ?string
    {
        if (!preg_match('#^https://github\.com/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?/?$#', $url, $m) || '..' === $m[1] || '..' === $m[2]) {
            return null;
        }

        return $this->codeDir.'/github.com/'.strtolower($m[1]).'/'.strtolower($m[2]).'.git';
    }

    public function has(string $url): bool
    {
        return null !== ($dir = $this->dir($url)) && is_dir($dir);
    }

    /**
     * Clones or updates the mirror; with directories, only their contents are fetched.
     *
     * @param list<string> $paths the directories of the modules ('' = the whole repository)
     *
     * @return array{commit: string, committed_at: ?\DateTimeImmutable, changed: bool}
     */
    public function sync(string $url, array $paths): array
    {
        $dir = $this->dir($url) ?? throw new \InvalidArgumentException('Dépôt non pris en charge : '.$url);
        $whole = \in_array('', $paths, true);
        if (!is_dir($dir)) {
            @mkdir(\dirname($dir), 0775, true);
            $args = ['git', 'clone', '--quiet', '--bare', '--depth', '1', '--single-branch', '--no-tags'];
            if (!$whole) {
                $args[] = '--filter=blob:none';
            }
            try {
                $this->git(array_merge($args, [$url, $dir]), null, 900);
            } catch (\Throwable $e) {
                $this->remove($dir);
                throw $e;
            }
            $old = null;
        } else {
            $old = trim($this->git(['git', 'rev-parse', 'HEAD'], $dir));
            $head = trim($this->git(['git', 'symbolic-ref', 'HEAD'], $dir));
            // a partial mirror keeps its filter (remote.origin.partialclonefilter): no blob comes here
            $this->git(['git', 'fetch', '--quiet', '--depth', '1', '--no-tags', 'origin', '+HEAD:'.$head], $dir, 900);
        }
        $commit = trim($this->git(['git', 'rev-parse', 'HEAD'], $dir));
        if (null !== $old && $old !== $commit) {
            $this->git(['git', 'gc', '--quiet', '--prune=now'], $dir, 900); // the previous commit goes
        }
        if (!$whole) {
            $this->fetchBlobs($dir, $paths);
        }
        $date = trim($this->git(['git', 'log', '-1', '--format=%cI', 'HEAD'], $dir));

        return ['commit' => $commit, 'committed_at' => '' !== $date ? new \DateTimeImmutable($date) : null, 'changed' => $old !== $commit];
    }

    /**
     * The files of a directory at the last commit.
     *
     * @return list<array{path: string, oid: string, size: int}> path relative to the repository
     */
    public function files(string $url, string $path): array
    {
        $dir = $this->existing($url);
        $args = ['git', 'ls-tree', '-r', '-l', '-z', 'HEAD'];
        if ('' !== $path) {
            array_push($args, '--', $path.'/');
        }
        $out = [];
        foreach (explode("\0", $this->git($args, $dir)) as $line) {
            // "<mode> blob <oid> <size>\t<path>" — submodules (commit) and links are left out
            if (preg_match('/^100\d{3} blob ([0-9a-f]{40,64})\s+(\d+)\t(.+)$/s', $line, $m)) {
                $out[] = ['path' => $m[3], 'oid' => $m[1], 'size' => (int) $m[2]];
            }
        }

        return $out;
    }

    /** The contents of one file (by its id, as files() gives it). */
    public function blob(string $url, string $oid): string
    {
        if (!preg_match('/^[0-9a-f]{40,64}$/', $oid)) {
            throw new \InvalidArgumentException('Identifiant de fichier invalide.');
        }

        return $this->git(['git', 'cat-file', 'blob', $oid], $this->existing($url));
    }

    /**
     * A zip of the directory, its files under « $root/ » (written to $target).
     *
     * @param list<array{path: string, oid: string, size: int}> $files as files() gives them
     */
    public function zip(string $url, string $path, array $files, string $root, string $target): void
    {
        if (array_sum(array_column($files, 'size')) > self::MAX_ZIP) {
            throw new \RuntimeException('Trop volumineux pour être téléchargé d\'un bloc.');
        }
        $zip = new \ZipArchive();
        if (true !== $zip->open($target, \ZipArchive::CREATE | \ZipArchive::OVERWRITE)) {
            throw new \RuntimeException('Archive impossible à créer.');
        }
        $dir = $this->existing($url);
        $prefix = '' === $path ? '' : $path.'/';
        // one cat-file for all the files: « <oid> blob <size>\n<contents>\n » each
        $batch = new Process(['git', 'cat-file', '--batch'], $dir, ['GIT_TERMINAL_PROMPT' => '0']);
        $batch->setInput(implode("\n", array_column($files, 'oid'))."\n");
        $batch->setTimeout(300);
        $batch->mustRun();
        $raw = $batch->getOutput();
        $at = 0;
        foreach ($files as $f) {
            $eol = strpos($raw, "\n", $at);
            if (false === $eol || !preg_match('/^[0-9a-f]+ blob (\d+)$/', substr($raw, $at, $eol - $at), $m)) {
                break;
            }
            $size = (int) $m[1];
            $name = str_starts_with($f['path'], $prefix) ? substr($f['path'], \strlen($prefix)) : $f['path'];
            $zip->addFromString($root.'/'.$name, substr($raw, $eol + 1, $size));
            $at = $eol + 1 + $size + 1;
        }
        $zip->close();
    }

    /** The blobs of the directories that are not there yet, in one request. */
    private function fetchBlobs(string $dir, array $paths): void
    {
        $missing = [];
        foreach (explode("\n", $this->git(array_merge(['git', 'rev-list', '--objects', '--missing=print', 'HEAD', '--'], array_map(static fn ($p) => $p.'/', $paths)), $dir)) as $line) {
            if (str_starts_with($line, '?')) {
                $missing[] = substr($line, 1);
            }
        }
        if ([] === $missing) {
            return;
        }
        // what git itself does to fetch missing objects of a partial clone, in one go
        $fetch = new Process(['git', '-c', 'fetch.negotiationAlgorithm=noop', 'fetch', '--quiet', 'origin', '--no-tags', '--no-write-fetch-head', '--recurse-submodules=no', '--filter=blob:none', '--stdin'], $dir, ['GIT_TERMINAL_PROMPT' => '0']);
        $fetch->setInput(implode("\n", $missing)."\n");
        $fetch->setTimeout(900);
        $fetch->mustRun();
    }

    private function existing(string $url): string
    {
        $dir = $this->dir($url);
        if (null === $dir || !is_dir($dir)) {
            throw new \RuntimeException('Code non récupéré pour ce dépôt.');
        }

        return $dir;
    }

    private function git(array $args, ?string $cwd, int $timeout = 120): string
    {
        $p = new Process($args, $cwd, ['GIT_TERMINAL_PROMPT' => '0', 'GIT_ASKPASS' => 'true']);
        $p->setTimeout($timeout);
        $p->mustRun();

        return $p->getOutput();
    }

    private function remove(string $dir): void
    {
        if (is_dir($dir) && str_starts_with($dir, $this->codeDir.'/')) {
            (new Process(['rm', '-rf', '--', $dir]))->run();
        }
    }
}

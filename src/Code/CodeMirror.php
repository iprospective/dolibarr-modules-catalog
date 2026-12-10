<?php

namespace App\Code;

use Symfony\Component\Process\Process;

/**
 * The local copy of the repositories of the modules (RM4065, RM4067): every collection reads the code
 * here instead of cloning from the forge. A mirror is a bare partial clone:
 *   - the whole history of commits and trees (who changed what, when: what the contributors need),
 *     unless it is too heavy (a copy of Dolibarr with its own history): then the last commit only;
 *   - the contents of files only for the last commit, and only what was asked (the directory of the
 *     module, a README, a descriptor): a collection of modules or a copy of Dolibarr is not downloaded.
 * Updating fetches what changed. The names of the branches are noted at each update (a branch « 20.0 »
 * tells the version of Dolibarr a module is maintained for).
 *
 * Never `git archive` on a mirror: it fetches every blob of the repository. Files are read with
 * ls-tree and cat-file, which only touch what is asked.
 */
class CodeMirror
{
    public const MAX_FILE = 1024 * 1024;     // shown as text up to 1 MB
    public const MAX_ZIP = 100 * 1024 * 1024; // a download up to 100 MB
    public const MAX_HISTORY = 300 * 1024 * 1024; // beyond, the history is given up (last commit only)
    private const NO_HISTORY = 'dmc-no-history';
    private const BRANCHES = 'dmc-branches';

    public function __construct(private readonly string $codeDir)
    {
    }

    /** The mirror of a repository (https URL of a forge), or null when the URL is not one. */
    public function dir(string $url): ?string
    {
        if (!preg_match('#^https://([a-z0-9.-]+\.[a-z]{2,})(?::\d+)?/((?:[A-Za-z0-9_.-]+/)+?[A-Za-z0-9_.-]+?)(?:\.git)?/?$#', $url, $m)) {
            return null;
        }
        foreach (explode('/', $m[2]) as $part) {
            if ('' === trim($part, '.')) {
                return null; // « . », « .. »
            }
        }

        return $this->codeDir.'/'.$m[1].'/'.strtolower($m[2]).'.git';
    }

    public function has(string $url): bool
    {
        return null !== ($dir = $this->dir($url)) && is_dir($dir.'/objects');
    }

    /**
     * What a collection needs before reading: the mirror is created when missing, given its history when
     * asked and not given up, and the files of $paths are fetched when missing. No update otherwise:
     * that is app:collect:code's (sync()).
     *
     * @param list<string> $paths directories whose files are wanted ('' = all the repository)
     */
    public function ensure(string $url, array $paths = [], bool $history = true): void
    {
        $dir = $this->dir($url) ?? throw new \InvalidArgumentException('Dépôt non pris en charge : '.$url);
        if (!is_dir($dir.'/objects') || ($history && $this->shallow($dir) && !is_file($dir.'/'.self::NO_HISTORY))) {
            $this->sync($url, $paths, $history);

            return;
        }
        $this->fetchBlobs($dir, $paths);
    }

    /**
     * Clones or updates the mirror, then fetches the files of $paths that are not there yet.
     *
     * @param list<string> $paths directories whose files are wanted ('' = all the repository)
     *
     * @return array{commit: string, committed_at: ?\DateTimeImmutable, changed: bool, history: bool}
     */
    public function sync(string $url, array $paths, bool $history = true): array
    {
        $dir = $this->dir($url) ?? throw new \InvalidArgumentException('Dépôt non pris en charge : '.$url);
        $history = $history && !is_file($dir.'/'.self::NO_HISTORY);
        $old = null;
        if (!is_dir($dir.'/objects')) {
            @mkdir(\dirname($dir), 0775, true);
            $args = ['git', 'clone', '--quiet', '--bare', '--single-branch', '--no-tags', '--filter=blob:none'];
            if (!$history) {
                array_push($args, '--depth', '1');
            }
            try {
                $this->git(array_merge($args, [$url, $dir]), null, 1800);
            } catch (\Throwable $e) {
                $this->remove($dir);
                throw $e;
            }
        } else {
            $old = trim($this->git(['git', 'rev-parse', 'HEAD'], $dir));
            $this->partial($dir);
            $head = trim($this->git(['git', 'symbolic-ref', 'HEAD'], $dir));
            $args = ['git', 'fetch', '--quiet', '--no-tags', '--filter=blob:none', 'origin', '+HEAD:'.$head];
            if ($this->shallow($dir)) {
                // a mirror without history gets it when asked; one with history never loses it here
                array_splice($args, 3, 0, $history ? ['--unshallow'] : ['--depth', '1']);
            }
            $this->git($args, $dir, 1800);
        }
        if ($history && $this->size($dir) > self::MAX_HISTORY) {
            // a copy of Dolibarr with all its history: the last commit is enough
            touch($dir.'/'.self::NO_HISTORY);
            $history = false;
            $head = trim($this->git(['git', 'symbolic-ref', 'HEAD'], $dir));
            $this->git(['git', 'fetch', '--quiet', '--depth', '1', '--no-tags', '--filter=blob:none', 'origin', '+HEAD:'.$head], $dir, 1800);
            $this->git(['git', '-c', 'gc.reflogExpire=now', '-c', 'gc.reflogExpireUnreachable=now', 'gc', '--quiet', '--prune=now'], $dir, 1800);
        }
        $commit = trim($this->git(['git', 'rev-parse', 'HEAD'], $dir));
        $history = !$this->shallow($dir);
        if (!$history && null !== $old && $old !== $commit) {
            $this->git(['git', 'gc', '--quiet', '--prune=now'], $dir, 900); // the previous commit goes
        }
        $this->noteBranches($dir);
        $this->fetchBlobs($dir, $paths);
        $date = trim($this->git(['git', 'log', '-1', '--format=%cI', 'HEAD'], $dir));

        return ['commit' => $commit, 'committed_at' => '' !== $date ? new \DateTimeImmutable($date) : null, 'changed' => $old !== $commit, 'history' => $history];
    }

    /** The commit of HEAD in the mirror (nothing asked to the forge), null without a mirror. */
    public function head(string $url): ?string
    {
        if (!$this->has($url)) {
            return null;
        }
        $p = $this->process(['git', 'rev-parse', '--verify', '-q', 'HEAD'], (string) $this->dir($url));
        $p->run();

        return $p->isSuccessful() ? trim($p->getOutput()) : null;
    }

    /** @return list<string> the branches of the repository at the last update of the mirror */
    public function branches(string $url): array
    {
        $file = $this->dir($url).'/'.self::BRANCHES;

        return is_file($file) ? array_values(array_filter(explode("\n", (string) file_get_contents($file)))) : [];
    }

    /** The local bare repository, for reading it with git (its history, its trees). */
    public function localPath(string $url): string
    {
        return $this->existing($url);
    }

    /** @return list<string> every file path of the repository at its last commit (trees are local) */
    public function paths(string $url): array
    {
        return array_values(array_filter(explode("\0", $this->git(['git', 'ls-tree', '-r', '-z', '--name-only', 'HEAD'], $this->existing($url)))));
    }

    /**
     * The contents of files at the last commit, fetched in one go when they are not there yet.
     *
     * @param list<string> $paths
     *
     * @return array<string, string> path => contents (missing files are left out)
     */
    public function read(string $url, array $paths, int $maxBytes = PHP_INT_MAX): array
    {
        $dir = $this->existing($url);
        $paths = array_values(array_unique(array_filter($paths, static fn ($p) => '' !== $p)));
        if ([] === $paths) {
            return [];
        }
        $this->fetchMissing($dir, $paths, false);
        $batch = $this->process(['git', 'cat-file', '--batch'], $dir, 300);
        $batch->setInput(implode("\n", array_map(static fn ($p) => 'HEAD:'.$p, $paths))."\n");
        $batch->run();
        $raw = $batch->getOutput();
        $out = [];
        $at = 0;
        foreach ($paths as $path) {
            $eol = strpos($raw, "\n", $at);
            if (false === $eol) {
                break;
            }
            $head = substr($raw, $at, $eol - $at);
            if (!preg_match('/^[0-9a-f]+ (\w+) (\d+)$/', $head, $m)) {
                $at = $eol + 1; // « HEAD:x missing »
                continue;
            }
            $size = (int) $m[2];
            if ('blob' === $m[1] && $size <= $maxBytes) {
                $out[$path] = substr($raw, $eol + 1, $size);
            }
            $at = $eol + 1 + $size + 1;
        }

        return $out;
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
        $batch = $this->process(['git', 'cat-file', '--batch'], $dir, 300);
        $batch->setInput(implode("\n", array_column($files, 'oid'))."\n");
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

    /** Deletes a mirror (a repository found to hold no module). */
    public function forget(string $url): void
    {
        if (null !== ($dir = $this->dir($url))) {
            $this->remove($dir);
        }
    }

    /** The blobs of the directories that are not there yet, in one request. */
    private function fetchBlobs(string $dir, array $paths): void
    {
        if ([] !== $paths) {
            $this->fetchMissing($dir, \in_array('', $paths, true) ? [] : array_map(static fn ($p) => rtrim($p, '/').'/', $paths), true);
        }
    }

    /** @param list<string> $pathspecs [] = the whole tree */
    private function fetchMissing(string $dir, array $pathspecs, bool $all): void
    {
        if ([] === $pathspecs && !$all) {
            return;
        }
        // the blobs of the last commit under the paths (trees are local), minus those already there —
        // listed without asking for any object, which would fetch it on demand, one by one
        $wanted = [];
        foreach (explode("\0", $this->git(array_merge(['git', 'ls-tree', '-r', '-z', 'HEAD'], [] === $pathspecs ? [] : ['--', ...$pathspecs]), $dir, 600)) as $line) {
            if (preg_match('/^\d+ blob ([0-9a-f]{40,64})\t/', $line, $m)) {
                $wanted[$m[1]] = true;
            }
        }
        if ([] === $wanted) {
            return;
        }
        foreach (explode("\n", $this->git(['git', 'cat-file', '--batch-all-objects', '--batch-check=%(objecttype) %(objectname)', '--unordered'], $dir, 600)) as $line) {
            if (str_starts_with($line, 'blob ')) {
                unset($wanted[substr($line, 5)]);
            }
        }
        $missing = array_keys($wanted);
        if ([] === $missing) {
            return;
        }
        // what git itself does to fetch missing objects of a partial clone, in one go
        $fetch = $this->process(['git', '-c', 'fetch.negotiationAlgorithm=noop', 'fetch', '--quiet', 'origin', '--no-tags', '--no-write-fetch-head', '--recurse-submodules=no', '--filter=blob:none', '--stdin'], $dir, 1800);
        $fetch->setInput(implode("\n", $missing)."\n");
        $fetch->mustRun();
    }

    /** A mirror made before (complete, last commit) becomes partial: its history can come without the old contents. */
    private function partial(string $dir): void
    {
        $p =$this->process(['git', 'config', '--get', 'remote.origin.promisor'], $dir);
        $p->run();
        if ('true' === trim($p->getOutput())) {
            return;
        }
        foreach ([['core.repositoryformatversion', '1'], ['extensions.partialClone', 'origin'], ['remote.origin.promisor', 'true'], ['remote.origin.partialclonefilter', 'blob:none']] as [$k, $v]) {
            $this->git(['git', 'config', $k, $v], $dir);
        }
    }

    private function noteBranches(string $dir): void
    {
        $p = $this->process(['git', 'ls-remote', '--heads', 'origin'], $dir, 120);
        $p->run();
        if (!$p->isSuccessful()) {
            return;
        }
        $names = [];
        foreach (explode("\n", $p->getOutput()) as $line) {
            if (preg_match('#^[0-9a-f]{40,64}\s+refs/heads/(.+)$#', trim($line), $m)) {
                $names[] = $m[1];
            }
        }
        file_put_contents($dir.'/'.self::BRANCHES, implode("\n", $names)."\n");
    }

    private function shallow(string $dir): bool
    {
        return is_file($dir.'/shallow');
    }

    private function size(string $dir): int
    {
        $bytes = 0;
        foreach (glob($dir.'/objects/pack/*.pack') ?: [] as $pack) {
            $bytes += (int) filesize($pack);
        }

        return $bytes;
    }

    private function existing(string $url): string
    {
        $dir = $this->dir($url);
        if (null === $dir || !is_dir($dir.'/objects')) {
            throw new \RuntimeException('Code non récupéré pour ce dépôt.');
        }

        return $dir;
    }

    private function git(array $args, ?string $cwd, int $timeout = 120): string
    {
        $p = $this->process($args, $cwd, $timeout);
        $p->mustRun();

        return $p->getOutput();
    }

    private function process(array $args, ?string $cwd, int $timeout = 120): Process
    {
        $p = new Process($args, $cwd, ['GIT_TERMINAL_PROMPT' => '0', 'GIT_ASKPASS' => 'true', 'GIT_LFS_SKIP_SMUDGE' => '1']);
        $p->setTimeout($timeout);

        return $p;
    }

    private function remove(string $dir): void
    {
        if (is_dir($dir) && str_starts_with($dir, $this->codeDir.'/')) {
            (new Process(['rm', '-rf', '--', $dir]))->run();
        }
    }
}

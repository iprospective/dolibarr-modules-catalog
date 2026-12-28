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
 * The forks of a repository live in the mirror of their family (RM4121): the repository they all come
 * from, each fork one more remote of it, named after its path (« owner/repo »), its last commit kept as
 * refs/forks/<owner>/<repo>. The history they share is stored once; how far a fork is ahead of or
 * behind its origin is read locally (divergence()). Which family a fork belongs to is noted in
 * forks.json at the top of the mirrors (written by app:collect:code).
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
    /** the tags of the repository and their commits (« name commit » lines), noted with the branches: the mirror itself has no tag */
    private const TAGS = 'dmc-tags';
    private const FAMILIES = 'forks.json';

    /** @var array<string, string>|null fork URL (normalized) => URL of the repository of its family */
    private ?array $families = null;

    public function __construct(private readonly string $codeDir)
    {
    }

    /** The mirror of a repository (https URL of a forge), or null when the URL is not one; a fork: its family's. */
    public function dir(string $url): ?string
    {
        return null !== ($loc = $this->loc($url)) ? $loc['dir'] : null;
    }

    /** Where a repository is read: its own mirror (HEAD), or its family's for a fork (refs/forks/…). */
    public function ref(string $url): string
    {
        return $this->loc($url)['ref'] ?? 'HEAD';
    }

    public function has(string $url): bool
    {
        $loc = $this->loc($url);
        if (null === $loc || !is_dir($loc['dir'].'/objects')) {
            return false;
        }

        return 'HEAD' === $loc['ref'] || $this->process(['git', 'rev-parse', '--verify', '-q', $loc['ref']], $loc['dir'])->run() === 0;
    }

    /**
     * Notes the family of forks (fork URL => URL of the repository they come from) and saves it. A fork
     * of a repository too big to be mirrored with its history (Dolibarr itself) keeps its own mirror.
     *
     * @param array<string, string> $families
     */
    public function setFamilies(array $families): void
    {
        $out = [];
        foreach ($families as $fork => $root) {
            if (null !== ($k = self::key($fork)) && null !== ($r = self::key($root)) && $k !== $r && 'github.com/dolibarr/dolibarr' !== $r) {
                $out[$k] = $root;
            }
        }
        ksort($out);
        @mkdir($this->codeDir, 0775, true);
        file_put_contents($this->codeDir.'/'.self::FAMILIES.'.tmp', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        rename($this->codeDir.'/'.self::FAMILIES.'.tmp', $this->codeDir.'/'.self::FAMILIES);
        $this->families = $out;
    }

    /** The repository a fork comes from (null: not a fork known as such). */
    public function familyOf(string $url): ?string
    {
        return null !== ($k = self::key($url)) ? ($this->families()[$k] ?? null) : null;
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
        $loc = $this->loc($url) ?? throw new \InvalidArgumentException('Dépôt non pris en charge : '.$url);
        $dir = $loc['dir'];
        if (!$this->has($url) || ($history && $this->shallow($dir) && !is_file($dir.'/'.self::NO_HISTORY))) {
            $this->sync($url, $paths, $history);

            return;
        }
        $this->fetchBlobs($loc, $paths);
    }

    /**
     * Clones or updates the mirror, then fetches the files of $paths that are not there yet. A fork is
     * fetched into the mirror of its family (created first when missing).
     *
     * @param list<string> $paths directories whose files are wanted ('' = all the repository)
     *
     * @return array{commit: string, committed_at: ?\DateTimeImmutable, changed: bool, history: bool}
     */
    public function sync(string $url, array $paths, bool $history = true): array
    {
        $loc = $this->loc($url) ?? throw new \InvalidArgumentException('Dépôt non pris en charge : '.$url);
        if ('HEAD' !== $loc['ref']) {
            return $this->syncFork($url, $loc, $paths, $history);
        }
        $dir = $loc['dir'];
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
            $this->partial($dir, 'origin');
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
            $head = trim($this->git(['git', 'symbolic-ref', 'HEAD'], $dir));
            $this->git(['git', 'fetch', '--quiet', '--depth', '1', '--no-tags', '--filter=blob:none', 'origin', '+HEAD:'.$head], $dir, 1800);
            $this->git(['git', '-c', 'gc.reflogExpire=now', '-c', 'gc.reflogExpireUnreachable=now', 'gc', '--quiet', '--prune=now'], $dir, 1800);
        }
        $commit = trim($this->git(['git', 'rev-parse', 'HEAD'], $dir));
        $history = !$this->shallow($dir);
        if (!$history && null !== $old && $old !== $commit && !$this->hasForks($dir)) {
            $this->git(['git', 'gc', '--quiet', '--prune=now'], $dir, 900); // the previous commit goes
        }
        $this->noteBranches($dir, 'origin', $dir.'/'.self::BRANCHES);
        $this->fetchBlobs($loc, $paths);

        return ['commit' => $commit, 'committed_at' => $this->date($dir, 'HEAD'), 'changed' => $old !== $commit, 'history' => $history];
    }

    /**
     * How far a fork is from the repository it comes from, read in the mirror of their family.
     *
     * @return array{ahead: int, behind: int}|null null: not a fork in a family, or not fetched yet
     */
    public function divergence(string $url): ?array
    {
        $loc = $this->loc($url);
        if (null === $loc || 'HEAD' === $loc['ref'] || !$this->has($url)) {
            return null;
        }
        $p = $this->process(['git', 'rev-list', '--left-right', '--count', 'HEAD...'.$loc['ref']], $loc['dir'], 300);
        $p->run();
        if (!$p->isSuccessful() || !preg_match('/^(\d+)\s+(\d+)$/', trim($p->getOutput()), $m)) {
            return null; // no common history (a shallow family)
        }

        return ['behind' => (int) $m[1], 'ahead' => (int) $m[2]];
    }

    /**
     * The commits of a repository that are not in another one of the same family (its own work, not
     * merged into it), merges left out; null when they are not in the same mirror or share no history.
     * A commit merged under another hash (cherry-pick, rebase) still counts: the mirror keeps no blobs
     * to compare patches.
     */
    public function unmerged(string $url, string $into): ?int
    {
        $a = $this->loc($url);
        $b = $this->loc($into);
        if (null === $a || null === $b || $a['dir'] !== $b['dir'] || !$this->has($url) || !$this->has($into)) {
            return null;
        }
        $p = $this->process(['git', 'rev-list', '--count', '--no-merges', $b['ref'].'..'.$a['ref']], $a['dir'], 300);
        $p->run();

        return $p->isSuccessful() && preg_match('/^\d+$/', trim($p->getOutput())) ? (int) trim($p->getOutput()) : null;
    }

    /** The last commit of the repository in the mirror (nothing asked to the forge), null without a mirror. */
    public function head(string $url): ?string
    {
        if (!$this->has($url)) {
            return null;
        }
        $loc = (array) $this->loc($url);
        $p = $this->process(['git', 'rev-parse', '--verify', '-q', $loc['ref'].'^{commit}'], $loc['dir']);
        $p->run();

        return $p->isSuccessful() ? trim($p->getOutput()) : null;
    }

    /** @return list<string> the branches of the repository at the last update of the mirror */
    public function branches(string $url): array
    {
        $loc = $this->loc($url);
        $file = null === $loc ? '' : $loc['dir'].'/'.('HEAD' === $loc['ref'] ? self::BRANCHES : self::BRANCHES.'-'.str_replace('/', '--', (string) $loc['remote']));

        return is_file($file) ? array_values(array_filter(explode("\n", (string) file_get_contents($file)))) : [];
    }

    /** The local bare repository, for reading it with git (its history, its trees) — at ref(). */
    public function localPath(string $url): string
    {
        return $this->existing($url)['dir'];
    }

    /**
     * The commits that touched a directory (all of it: ''), the most recent first, read in the mirror
     * (RM4135): date and subject. Without history (a mirror kept at its last commit): that one only.
     *
     * @return list<array{0: int, 1: string}>
     */
    public function log(string $url, string $path, int $max = 3000): array
    {
        $loc = $this->existing($url);
        $args = ['git', 'log', '-n', (string) $max, '--no-merges', '--format=%ct%x09%s', $loc['ref']];
        if ('' !== $path) {
            array_push($args, '--', $path.'/');
        }
        $out = [];
        foreach (explode("\n", trim($this->git($args, $loc['dir'], 300))) as $line) {
            if (preg_match('/^(\d+)\t(.*)$/', $line, $m)) {
                $out[] = [(int) $m[1], $m[2]];
            }
        }

        return $out;
    }

    /** @return list<string> every file path of the repository at its last commit (trees are local) */
    public function paths(string $url): array
    {
        $loc = $this->existing($url);

        return array_values(array_filter(explode("\0", $this->git(['git', 'ls-tree', '-r', '-z', '--name-only', $loc['ref']], $loc['dir']))));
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
        $loc = $this->existing($url);
        $paths = array_values(array_unique(array_filter($paths, static fn ($p) => '' !== $p)));
        if ([] === $paths) {
            return [];
        }
        $this->fetchMissing($loc, $paths, false);
        $batch = $this->process(['git', 'cat-file', '--batch'], $loc['dir'], 300);
        $batch->setInput(implode("\n", array_map(static fn ($p) => $loc['ref'].':'.$p, $paths))."\n");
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
        $loc = $this->existing($url);
        $args = ['git', 'ls-tree', '-r', '-l', '-z', $loc['ref']];
        if ('' !== $path) {
            array_push($args, '--', $path.'/');
        }
        $out = [];
        foreach (explode("\0", $this->git($args, $loc['dir'])) as $line) {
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

        return $this->git(['git', 'cat-file', 'blob', $oid], $this->existing($url)['dir']);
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
        $dir = $this->existing($url)['dir'];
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

    /** Deletes a mirror (a repository found to hold no module); a fork leaves its family. */
    public function forget(string $url): void
    {
        $loc = $this->loc($url);
        if (null === $loc) {
            return;
        }
        if ('HEAD' === $loc['ref']) {
            $this->remove($loc['dir']);

            return;
        }
        if (is_dir($loc['dir'].'/objects')) {
            $this->process(['git', 'update-ref', '-d', $loc['ref']], $loc['dir'])->run();
            $this->process(['git', 'remote', 'remove', (string) $loc['remote']], $loc['dir'])->run();
        }
    }

    /** The mirror a fork had of its own, before it joined its family (to be removed once it has). */
    public function ownDir(string $url): ?string
    {
        return null !== ($k = self::key($url)) ? $this->codeDir.'/'.$k.'.git' : null;
    }

    /** « host/owner/repo » (lower case), null when the URL is not an https URL of a forge */
    private static function key(string $url): ?string
    {
        if (!preg_match('#^https://([a-z0-9.-]+\.[a-z]{2,})(?::\d+)?/((?:[A-Za-z0-9_.-]+/)+?[A-Za-z0-9_.-]+?)(?:\.git)?/?$#', $url, $m)) {
            return null;
        }
        foreach (explode('/', $m[2]) as $part) {
            if ('' === trim($part, '.')) {
                return null; // « . », « .. »
            }
        }

        return $m[1].'/'.strtolower($m[2]);
    }

    /** @return array{dir: string, ref: string, remote: ?string}|null */
    private function loc(string $url): ?array
    {
        $key = self::key($url);
        if (null === $key) {
            return null;
        }
        $root = $this->families()[$key] ?? null;
        if (null === $root || null === ($rootKey = self::key($root))) {
            return ['dir' => $this->codeDir.'/'.$key.'.git', 'ref' => 'HEAD', 'remote' => 'origin'];
        }
        $name = substr($key, strpos($key, '/') + 1); // owner/repo

        return ['dir' => $this->codeDir.'/'.$rootKey.'.git', 'ref' => 'refs/forks/'.$name, 'remote' => $name, 'root' => $root];
    }

    /** @return array<string, string> */
    private function families(): array
    {
        if (null === $this->families) {
            $file = $this->codeDir.'/'.self::FAMILIES;
            $this->families = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
        }

        return $this->families;
    }

    /**
     * A fork into the mirror of its family: its own remote, its last commit as refs/forks/<owner>/<repo>;
     * only what it does not share with the family comes.
     *
     * @param array{dir: string, ref: string, remote: ?string, root?: string} $loc
     *
     * @return array{commit: string, committed_at: ?\DateTimeImmutable, changed: bool, history: bool}
     */
    private function syncFork(string $url, array $loc, array $paths, bool $history): array
    {
        $dir = $loc['dir'];
        if (!is_dir($dir.'/objects')) {
            $this->sync((string) $loc['root'], [], $history); // the family first
        }
        $remote = (string) $loc['remote'];
        $p = $this->process(['git', 'remote', 'get-url', $remote], $dir);
        if (0 !== $p->run()) {
            $this->git(['git', 'remote', 'add', '--no-tags', $remote, $url], $dir);
        } elseif (trim($p->getOutput()) !== $url) {
            $this->git(['git', 'remote', 'set-url', $remote, $url], $dir);
        }
        $this->partial($dir, $remote);
        $old = $this->head($url);
        $args = ['git', 'fetch', '--quiet', '--no-tags', '--filter=blob:none', $remote, '+HEAD:'.$loc['ref']];
        if ($this->shallow($dir)) {
            array_splice($args, 3, 0, ['--depth', '1']); // a family without history: its forks neither
        }
        $this->git($args, $dir, 1800);
        $commit = (string) $this->head($url);
        $this->noteBranches($dir, $remote, $dir.'/'.self::BRANCHES.'-'.str_replace('/', '--', $remote));
        $this->fetchBlobs($loc, $paths);

        return ['commit' => $commit, 'committed_at' => $this->date($dir, $loc['ref']), 'changed' => $old !== $commit, 'history' => !$this->shallow($dir)];
    }

    /** @param array{dir: string, ref: string, remote: ?string} $loc */
    private function fetchBlobs(array $loc, array $paths): void
    {
        if ([] !== $paths) {
            $this->fetchMissing($loc, \in_array('', $paths, true) ? [] : array_map(static fn ($p) => rtrim($p, '/').'/', $paths), true);
        }
    }

    /**
     * The blobs of the last commit under the paths that are not there yet, in one request to the remote
     * the commit comes from.
     *
     * @param array{dir: string, ref: string, remote: ?string} $loc
     * @param list<string>                                     $pathspecs [] = the whole tree
     */
    private function fetchMissing(array $loc, array $pathspecs, bool $all): void
    {
        if ([] === $pathspecs && !$all) {
            return;
        }
        $dir = $loc['dir'];
        // the blobs under the paths (trees are local), minus those already there — listed without asking
        // for any object, which would fetch it on demand, one by one
        $wanted = [];
        foreach (explode("\0", $this->git(array_merge(['git', 'ls-tree', '-r', '-z', $loc['ref']], [] === $pathspecs ? [] : ['--', ...$pathspecs]), $dir, 600)) as $line) {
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
        $fetch = $this->process(['git', '-c', 'fetch.negotiationAlgorithm=noop', 'fetch', '--quiet', (string) $loc['remote'], '--no-tags', '--no-write-fetch-head', '--recurse-submodules=no', '--filter=blob:none', '--stdin'], $dir, 1800);
        $fetch->setInput(implode("\n", $missing)."\n");
        $fetch->mustRun();
    }

    /** A remote of the mirror becomes partial: its history can come without the old contents. */
    private function partial(string $dir, string $remote): void
    {
        $p = $this->process(['git', 'config', '--get', 'remote.'.$remote.'.promisor'], $dir);
        $p->run();
        if ('true' === trim($p->getOutput())) {
            return;
        }
        $settings = [['remote.'.$remote.'.promisor', 'true'], ['remote.'.$remote.'.partialclonefilter', 'blob:none']];
        if ('origin' === $remote) {
            array_unshift($settings, ['core.repositoryformatversion', '1'], ['extensions.partialClone', 'origin']);
        }
        foreach ($settings as [$k, $v]) {
            $this->git(['git', 'config', $k, $v], $dir);
        }
    }

    private function noteBranches(string $dir, string $remote, string $file): void
    {
        // one ls-remote, no object transferred: the branches, and for the repository itself its tags
        $own = 'origin' === $remote;
        $p = $this->process(['git', 'ls-remote', '--heads', ...($own ? ['--tags'] : []), $remote], $dir, 120);
        $p->run();
        if (!$p->isSuccessful()) {
            return;
        }
        $names = [];
        $tags = [];
        foreach (explode("\n", $p->getOutput()) as $line) {
            if (preg_match('#^([0-9a-f]{40,64})\s+refs/heads/(.+)$#', trim($line), $m)) {
                $names[] = $m[2];
            } elseif (preg_match('#^([0-9a-f]{40,64})\s+refs/tags/(.+?)(\^\{\})?$#', trim($line), $m)) {
                // an annotated tag comes twice: the peeled line (^{}) gives its commit
                if (!isset($tags[$m[2]]) || isset($m[3])) {
                    $tags[$m[2]] = $m[1];
                }
            }
        }
        file_put_contents($file, implode("\n", $names)."\n");
        if ($own) {
            file_put_contents($dir.'/'.self::TAGS, implode("\n", array_map(static fn ($t, $c) => $t.' '.$c, array_keys($tags), $tags))."\n");
        }
    }

    /** @return array<string, string> the tags of the repository at the last update of the mirror, name => commit */
    public function tags(string $url): array
    {
        $loc = $this->loc($url);
        $file = null === $loc || 'HEAD' !== $loc['ref'] ? '' : $loc['dir'].'/'.self::TAGS;
        $out = [];
        foreach (is_file($file) ? explode("\n", (string) file_get_contents($file)) : [] as $line) {
            if (preg_match('#^(\S+) ([0-9a-f]{40,64})$#', $line, $m)) {
                $out[$m[1]] = $m[2];
            }
        }

        return $out;
    }

    /** Notes again the branches and tags of a repository mirrored on its own (one ls-remote), without fetching. */
    public function noteRefs(string $url): bool
    {
        $loc = $this->loc($url);
        if (null === $loc || 'HEAD' !== $loc['ref'] || !is_dir($loc['dir'].'/objects')) {
            return false;
        }
        $this->noteBranches($loc['dir'], 'origin', $loc['dir'].'/'.self::BRANCHES);

        return is_file($loc['dir'].'/'.self::TAGS);
    }

    private function date(string $dir, string $ref): ?\DateTimeImmutable
    {
        $date = trim($this->git(['git', 'log', '-1', '--format=%cI', $ref], $dir));

        return '' !== $date ? new \DateTimeImmutable($date) : null;
    }

    private function hasForks(string $dir): bool
    {
        return '' !== trim($this->git(['git', 'for-each-ref', '--count=1', '--format=%(refname)', 'refs/forks/'], $dir));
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

    /** @return array{dir: string, ref: string, remote: ?string} */
    private function existing(string $url): array
    {
        $loc = $this->loc($url);
        if (null === $loc || !$this->has($url)) {
            throw new \RuntimeException('Code non récupéré pour ce dépôt.');
        }

        return $loc;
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

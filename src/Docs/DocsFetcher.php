<?php

namespace App\Docs;

use App\Code\CodeMirror;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Reads the documentation files of a repository (README, changelog, history…) and the PHP code of its
 * module folders (for the analysis pipeline, RM3986). From the local mirror of the repository (RM4067):
 * its commit and branches as app:collect:code left them, the wanted files fetched into it only when they
 * are not there yet. A repository the mirror does not take (not an https URL) is read as before: the
 * commit of HEAD first (`ls-remote`), then, only when it changed, a partial clone (tree only) and just
 * the wanted files. Nothing is ever executed.
 */
final class DocsFetcher
{
    public function __construct(private readonly ?CodeMirror $mirror = null)
    {
    }

    /** README.md, readme-fr.md, CHANGELOG, ChangeLog.txt, HISTORY.md, NEWS… */
    public const DOC_FILE = '/^(readme|changelog|change_log|changes|history|news)([._-][a-z]{2}([_-][a-z]{2})?)?(\.(md|markdown|txt|rst))?$/i';
    /** class/actions_*.class.php (hooks) and core/triggers/interface_*.class.php (triggers) of a module folder */
    public const CODE_FILE = '#(^|/)(class/actions_[^/]+\.class\.php|core/triggers/interface_[^/]+\.class\.php)$#i';
    /** folders of a module that are not its own code: libraries it ships, tests, build tools */
    public const FOREIGN_DIR = '#(^|/)(vendor|node_modules|includes|external|third_?party|libs?/[^/]+/|tests?|build|dev|docs?)/#i';
    private const MAX_CODE_FILES = 200;
    private const MAX_CODE_BYTES = 4_000_000;
    private const MAX_BYTES = 300_000;
    private const MAX_FILES = 40;

    public function headCommit(string $url): ?string
    {
        return $this->refs($url)['head'] ?? null;
    }

    /**
     * The commit of HEAD and the names of the branches (RM3974: a branch « 20.0 » tells the version of
     * Dolibarr a module is maintained for), in one `ls-remote`: nothing downloaded.
     *
     * @return array{head: ?string, branches: list<string>}|null null when the repository cannot be read
     */
    public function refs(string $url): ?array
    {
        if (null !== $this->mirror && null !== $this->mirror->dir($url)) {
            try {
                $this->mirror->sync($url, []); // what changed since the last update comes, nothing else
            } catch (\Throwable) {
                return null;
            }

            return ['head' => $this->mirror->head($url), 'branches' => $this->mirror->branches($url)];
        }
        $out = $this->git(['ls-remote', $url, 'HEAD', 'refs/heads/*'], null, 60);
        if (null === $out) {
            return null;
        }
        $head = null;
        $branches = [];
        foreach (explode("\n", $out) as $line) {
            if (preg_match('#^([0-9a-f]{40})\s+(HEAD|refs/heads/(.+))$#', trim($line), $m)) {
                'HEAD' === $m[2] ? $head = $m[1] : $branches[] = $m[3];
            }
        }

        return ['head' => $head, 'branches' => $branches];
    }

    /**
     * The documentation files at the given roots (module folders) and at the root of the repository.
     *
     * @param list<string> $roots folders in the repository ('' = its root)
     *
     * @return array{commit: string, files: array<string, string>}|null null when the repository cannot be read
     */
    public function fetch(string $url, array $roots): ?array
    {
        if (null !== $this->mirror && null !== $this->mirror->dir($url)) {
            try {
                $this->mirror->ensure($url);
                [$docs, $code] = $this->select($this->mirror->paths($url), $roots);
                $read = $this->mirror->read($url, [...$docs, ...$code]);
            } catch (\Throwable) {
                return null;
            }
            $files = [];
            foreach ($docs as $path) {
                if (isset($read[$path])) {
                    $files[$path] = substr($read[$path], 0, self::MAX_BYTES);
                }
            }
            $bytes = 0;
            foreach ($code as $path) {
                if (!isset($read[$path]) || ($size = \strlen($read[$path])) > self::MAX_BYTES || $bytes + $size > self::MAX_CODE_BYTES) {
                    continue;
                }
                $files[$path] = $read[$path];
                $bytes += $size;
            }

            return ['commit' => (string) $this->mirror->head($url), 'files' => $files];
        }
        $fs = new Filesystem();
        $dir = sys_get_temp_dir().'/dmc-docs-'.bin2hex(random_bytes(6));
        try {
            if (null === $this->git(['clone', '--quiet', '--depth', '1', '--filter=blob:none', '--no-checkout', '--single-branch', $url, $dir], null, 180)) {
                return null;
            }
            $commit = trim((string) $this->git(['rev-parse', 'HEAD'], $dir));
            [$docs, $code] = $this->select(array_filter(explode("\n", (string) $this->git(['ls-tree', '-r', '--name-only', 'HEAD'], $dir))), $roots);
            // the blobs of all the wanted files in one download (a partial clone fetches them on demand)
            $list = $dir.'/.dmc-wanted';
            file_put_contents($list, implode("\0", [...$docs, ...$code]));
            if ([] !== $docs || [] !== $code) {
                $this->git(['checkout', 'HEAD', '--pathspec-from-file='.$list, '--pathspec-file-nul'], $dir, 300);
            }
            $files = [];
            foreach ($docs as $path) {
                if (is_file($dir.'/'.$path)) {
                    $files[$path] = substr((string) file_get_contents($dir.'/'.$path), 0, self::MAX_BYTES);
                }
            }
            $bytes = 0;
            foreach ($code as $path) {
                if (!is_file($dir.'/'.$path) || ($size = (int) filesize($dir.'/'.$path)) > self::MAX_BYTES || $bytes + $size > self::MAX_CODE_BYTES) {
                    continue;
                }
                $files[$path] = (string) file_get_contents($dir.'/'.$path);
                $bytes += $size;
            }

            return ['commit' => $commit, 'files' => $files];
        } finally {
            $fs->remove($dir);
        }
    }

    /**
     * The files to read among the paths of the repository: its documentation (at the module folders and
     * at the root), the code of its module folders, the most telling first.
     *
     * @param iterable<string> $paths
     * @param list<string>     $roots
     *
     * @return array{list<string>, list<string>} documentation files, code files
     */
    private function select(iterable $paths, array $roots): array
    {
        $wanted = array_flip(array_map(static fn ($r) => '' === trim($r, '/.') ? '' : trim($r, '/').'/', [...$roots, '']));
        // the code of the module folders only (the repository root when it is the module)
        $codeRoots = array_values(array_unique(array_map(static fn ($r) => '' === trim($r, '/.') ? '' : trim($r, '/').'/', $roots ?: [''])));
        $docs = [];
        $code = [];
        foreach ($paths as $path) {
            $folder = str_contains($path, '/') ? substr($path, 0, strrpos($path, '/') + 1) : '';
            if (isset($wanted[$folder]) && preg_match(self::DOC_FILE, basename($path)) && \count($docs) < self::MAX_FILES) {
                $docs[] = $path;
            } elseif (null !== ($rank = self::codeRank($path, $codeRoots))) {
                $code[$path] = $rank;
            }
        }
        asort($code); // the descriptor, hooks and triggers first, then pages, classes, libraries

        return [$docs, \array_slice(array_keys($code), 0, self::MAX_CODE_FILES)];
    }

    /**
     * The order in which the code files of a module folder are kept (null: not kept): its descriptor,
     * hooks, triggers and SQL files (sql/*.sql), its pages, its admin pages, its classes, its
     * libraries, the rest.
     *
     * @param list<string> $roots module folders ("" for the repository root, "htdocs/x/" otherwise)
     */
    public static function codeRank(string $path, array $roots): ?int
    {
        $sql = (bool) preg_match('#(^|/)sql/[^/]+\.sql$#i', $path); // the tables it creates and alters (RM4008)
        if (!$sql && !str_ends_with(strtolower($path), '.php')) {
            return null;
        }
        $root = null;
        foreach ($roots as $r) {
            if (str_starts_with($path, $r) && (null === $root || \strlen($r) > \strlen($root))) {
                $root = $r;
            }
        }
        if (null === $root) {
            return null;
        }
        $rel = substr($path, \strlen($root));
        if (preg_match(self::FOREIGN_DIR, '/'.$rel)) {
            return null;
        }

        return match (true) {
            (bool) preg_match('#^core/modules/mod[^/]+\.class\.php$#i', $rel) => 0,
            $sql => str_starts_with($rel, 'sql/') ? 1 : null,
            (bool) preg_match(self::CODE_FILE, $rel) => 1,
            !str_contains($rel, '/') => 2,
            str_starts_with($rel, 'admin/') => 3,
            str_starts_with($rel, 'class/') => 4,
            str_starts_with($rel, 'lib/') => 5,
            default => 6 + substr_count($rel, '/'),
        };
    }

    private function git(array $args, ?string $cwd = null, int $timeout = 60): ?string
    {
        $process = new Process(['git', ...$args], $cwd, ['GIT_TERMINAL_PROMPT' => '0', 'GIT_ASKPASS' => 'true']);
        $process->setTimeout($timeout);
        $process->run();

        return $process->isSuccessful() ? $process->getOutput() : null;
    }
}

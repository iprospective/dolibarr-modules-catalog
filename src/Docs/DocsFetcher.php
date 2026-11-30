<?php

namespace App\Docs;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Reads the documentation files of a repository (README, changelog, history…) with git: the commit
 * of HEAD first (`ls-remote`, nothing downloaded), then, only when it changed, a partial clone (tree
 * only) and just the wanted files. Git protocol: no GitHub API quota. Nothing is ever executed.
 */
final class DocsFetcher
{
    /** README.md, readme-fr.md, CHANGELOG, ChangeLog.txt, HISTORY.md, NEWS… */
    public const DOC_FILE = '/^(readme|changelog|change_log|changes|history|news)([._-][a-z]{2}([_-][a-z]{2})?)?(\.(md|markdown|txt|rst))?$/i';
    /** class/actions_*.class.php (hooks) and core/triggers/interface_*.class.php (triggers) of a module folder */
    public const CODE_FILE = '#(^|/)(class/actions_[^/]+\.class\.php|core/triggers/interface_[^/]+\.class\.php)$#i';
    private const MAX_CODE_FILES = 20;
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
        $fs = new Filesystem();
        $dir = sys_get_temp_dir().'/dmc-docs-'.bin2hex(random_bytes(6));
        try {
            if (null === $this->git(['clone', '--quiet', '--depth', '1', '--filter=blob:none', '--no-checkout', '--single-branch', $url, $dir], null, 180)) {
                return null;
            }
            $commit = trim((string) $this->git(['rev-parse', 'HEAD'], $dir));
            $wanted = array_flip(array_map(static fn ($r) => '' === trim($r, '/.') ? '' : trim($r, '/').'/', [...$roots, '']));
            $files = [];
            $code = 0;
            foreach (array_filter(explode("\n", (string) $this->git(['ls-tree', '-r', '--name-only', 'HEAD'], $dir))) as $path) {
                $folder = str_contains($path, '/') ? substr($path, 0, strrpos($path, '/') + 1) : '';
                // the hook and trigger classes of a module folder (RM3985)
                if (preg_match(self::CODE_FILE, $path, $m) && isset($wanted[substr($path, 0, \strlen($path) - \strlen($m[2]))]) && $code < self::MAX_CODE_FILES) {
                    if (null !== ($content = $this->git(['show', 'HEAD:'.$path], $dir))) {
                        $files[$path] = substr($content, 0, self::MAX_BYTES);
                        ++$code;
                    }
                    continue;
                }
                if (!isset($wanted[$folder]) || !preg_match(self::DOC_FILE, basename($path))) {
                    continue;
                }
                $content = $this->git(['show', 'HEAD:'.$path], $dir);
                if (null !== $content) {
                    $files[$path] = substr($content, 0, self::MAX_BYTES);
                }
                if (\count($files) - $code >= self::MAX_FILES) {
                    break;
                }
            }

            return ['commit' => $commit, 'files' => $files];
        } finally {
            $fs->remove($dir);
        }
    }

    private function git(array $args, ?string $cwd = null, int $timeout = 60): ?string
    {
        $process = new Process(['git', ...$args], $cwd, ['GIT_TERMINAL_PROMPT' => '0', 'GIT_ASKPASS' => 'true']);
        $process->setTimeout($timeout);
        $process->run();

        return $process->isSuccessful() ? $process->getOutput() : null;
    }
}

<?php

namespace App\Github;

use App\Code\CodeMirror;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Finds the module descriptors of a repository. From its local mirror (RM4067): created when missing
 * (last commit, tree only), the descriptors fetched into it; a repository that holds no module does not
 * keep a mirror. Without a mirror (an URL it does not take): a partial clone (--filter=blob:none, depth 1,
 * no checkout) in a temporary directory, the needed blobs read with `git show`. Git protocol: no GitHub
 * API quota. Nothing from the repository is ever executed.
 */
final class GitCliRepositoryFetcher implements RepositoryFetcher
{
    public function __construct(private readonly ?CodeMirror $mirror = null)
    {
    }

    private const DESCRIPTOR = '#(^|/)core/modules/mod[A-Za-z0-9_]+\.class\.php$#';
    private const MAX_DESCRIPTORS = 60;

    public function fetchDescriptors(string $cloneUrl): array
    {
        if (null !== $this->mirror && null !== $this->mirror->dir($cloneUrl)) {
            $new = !$this->mirror->has($cloneUrl);
            $this->mirror->sync($cloneUrl, [], false); // created without history, or brought up to date
            $found = $this->select($this->mirror->paths($cloneUrl));
            $read = $this->mirror->read($cloneUrl, array_merge(...array_map(static fn ($f) => array_filter([$f['path'], $f['manifest']]), $found)));
            $out = [];
            foreach ($found as $f) {
                $out[] = ['path' => $f['path'], 'descriptor' => $read[$f['path']] ?? '', 'manifest' => null !== $f['manifest'] ? ($read[$f['manifest']] ?? null) : null];
            }
            if ([] === $out && $new) {
                $this->mirror->forget($cloneUrl); // no module there: nothing to keep
            }

            return $out;
        }
        $fs = new Filesystem();
        $dir = sys_get_temp_dir().'/dmc-clone-'.bin2hex(random_bytes(6));
        try {
            $this->git(['clone', '--quiet', '--depth', '1', '--filter=blob:none', '--no-checkout', '--single-branch', $cloneUrl, $dir], null, 180);
            $out = [];
            foreach ($this->select(array_filter(explode("\n", $this->git(['ls-tree', '-r', '--name-only', 'HEAD'], $dir)))) as $f) {
                $out[] = [
                    'path' => $f['path'],
                    'descriptor' => $this->git(['show', 'HEAD:'.$f['path']], $dir),
                    'manifest' => null !== $f['manifest'] ? $this->git(['show', 'HEAD:'.$f['manifest']], $dir) : null,
                ];
            }

            return $out;
        } finally {
            $fs->remove($dir);
        }
    }

    /**
     * The descriptors among the files of a repository (not those of a copy of Dolibarr, nor vendored ones).
     *
     * @param list<string> $files
     *
     * @return list<array{path: string, manifest: ?string}>
     */
    private function select(array $files): array
    {
        $all = array_flip($files);
        $out = [];
        foreach ($files as $path) {
            if (!preg_match(self::DESCRIPTOR, $path)) {
                continue;
            }
            $moduleRoot = \dirname($path, 3);
            $prefix = '.' === $moduleRoot ? '' : $moduleRoot.'/';
            if (isset($all[$prefix.'main.inc.php']) || preg_match('#(^|/)(vendor|node_modules|includes|build|modulebuilder/template)/#', $path)) {
                continue; // copy of Dolibarr core, or vendored code
            }
            $manifest = $prefix.'docs/features.yml';
            $out[] = ['path' => $path, 'manifest' => isset($all[$manifest]) ? $manifest : null];
            if (\count($out) >= self::MAX_DESCRIPTORS) {
                break;
            }
        }

        return $out;
    }

    private function git(array $args, ?string $cwd = null, int $timeout = 60): string
    {
        $process = new Process(['git', ...$args], $cwd, ['GIT_TERMINAL_PROMPT' => '0', 'GIT_LFS_SKIP_SMUDGE' => '1']);
        $process->setTimeout($timeout);
        $process->mustRun();

        return $process->getOutput();
    }
}

<?php

namespace App\Github;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Partial clone (--filter=blob:none, depth 1, no checkout): only the tree is
 * downloaded, then just the needed blobs are read with `git show`. Uses the
 * git protocol, so it does not consume the GitHub API quota. Nothing from the
 * repository is ever executed.
 */
final class GitCliRepositoryFetcher implements RepositoryFetcher
{
    private const DESCRIPTOR = '#(^|/)core/modules/mod[A-Za-z0-9_]+\.class\.php$#';
    private const MAX_DESCRIPTORS = 60;

    public function fetchDescriptors(string $cloneUrl): array
    {
        $fs = new Filesystem();
        $dir = sys_get_temp_dir().'/dmc-clone-'.bin2hex(random_bytes(6));
        try {
            $this->git(['clone', '--quiet', '--depth', '1', '--filter=blob:none', '--no-checkout', '--single-branch', $cloneUrl, $dir], null, 180);
            $files = array_filter(explode("\n", $this->git(['ls-tree', '-r', '--name-only', 'HEAD'], $dir)));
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
                $manifestPath = $prefix.'docs/features.yml';
                $out[] = [
                    'path' => $path,
                    'descriptor' => $this->git(['show', 'HEAD:'.$path], $dir),
                    'manifest' => isset($all[$manifestPath]) ? $this->git(['show', 'HEAD:'.$manifestPath], $dir) : null,
                ];
                if (count($out) >= self::MAX_DESCRIPTORS) {
                    break;
                }
            }

            return $out;
        } finally {
            $fs->remove($dir);
        }
    }

    private function git(array $args, ?string $cwd = null, int $timeout = 60): string
    {
        $process = new Process(['git', ...$args], $cwd, ['GIT_TERMINAL_PROMPT' => '0', 'GIT_LFS_SKIP_SMUDGE' => '1']);
        $process->setTimeout($timeout);
        $process->mustRun();

        return $process->getOutput();
    }
}

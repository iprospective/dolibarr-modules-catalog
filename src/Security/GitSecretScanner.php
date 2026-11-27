<?php

namespace App\Security;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Scans the WHOLE history of a public git repository for leaked credentials: a secret removed
 * in a later commit is still published (and must be rotated all the same).
 *
 * The repository is cloned bare into a temporary directory, read with `git log -p` (added lines
 * only), then removed. Nothing from the repository is executed. Findings are deduplicated per
 * secret (fingerprint): the first commit that added it is kept, and whether it is still in HEAD.
 */
final class GitSecretScanner
{
    /** every place (file, line, commit) where a secret was added, up to this many */
    public const MAX_LOCATIONS = 25;

    public function __construct(private readonly SecretScanner $scanner = new SecretScanner())
    {
    }

    /**
     * @return list<array{rule: string, label: string, confidence: string, masked: string, length: int, fingerprint: string,
     *                    path: string, line: int, commit: string, date: string, authorDate: string, occurrences: int, inHead: bool,
     *                    removedCommit: ?string, removedDate: ?string}>
     *         locations = every place it was added (path, line, commit, date, authorDate), the first one first;
     *         date = committer date of the commit that added it; removed* = last commit that removed it (null when still in HEAD)
     */
    public function scan(string $cloneUrl, int $timeout = 600): array
    {
        $fs = new Filesystem();
        $dir = sys_get_temp_dir().'/dmc-secrets-'.bin2hex(random_bytes(6));
        try {
            $this->git(['clone', '--quiet', '--bare', '--no-tags', $cloneUrl, $dir], null, $timeout);

            return $this->scanRepository($dir, $timeout);
        } finally {
            $fs->remove($dir);
        }
    }

    /** Same, on a repository already on disk (bare or not). */
    public function scanRepository(string $dir, int $timeout = 600): array
    {
        $log = new Process(['git', 'log', '--all', '--reverse', '-p', '-U0', '--no-color', '--no-ext-diff', '--no-renames', '--no-textconv', '--format=%x00%H %cI %aI'], $dir, ['GIT_TERMINAL_PROMPT' => '0']);
        $log->setTimeout($timeout);
        $log->start();

        $findings = [];
        $values = [];   // fingerprint => clear value, in memory only (HEAD check), never returned
        $commit = $date = $authorDate = $path = $oldPath = '';
        $lineNo = 0;
        $buffer = '';
        foreach ($log as $type => $chunk) {
            if (Process::OUT !== $type) {
                continue;
            }
            $buffer .= $chunk;
            while (false !== $nl = strpos($buffer, "\n")) {
                $line = substr($buffer, 0, $nl);
                $buffer = substr($buffer, $nl + 1);
                if (str_starts_with($line, "\0")) {
                    [$commit, $date, $authorDate] = explode(' ', substr($line, 1), 3) + [1 => '', 2 => ''];
                    $path = $oldPath = '';
                } elseif (str_starts_with($line, '--- a/') || '--- /dev/null' === $line) {
                    $oldPath = str_starts_with($line, '--- a/') ? substr($line, 6) : '';
                } elseif (str_starts_with($line, '+++ b/') || '+++ /dev/null' === $line) {
                    $path = str_starts_with($line, '+++ b/') ? substr($line, 6) : '';
                } elseif (str_starts_with($line, '@@') && preg_match('/^@@ -\S+ \+(\d+)/', $line, $m)) {
                    $lineNo = (int) $m[1];
                } elseif ('' !== $path && str_starts_with($line, '+')) {
                    foreach ($this->scanner->scanLine($path, substr($line, 1)) as $f) {
                        $key = $f['fingerprint'];
                        $where = ['path' => $path, 'line' => $lineNo, 'commit' => $commit, 'date' => $date, 'authorDate' => $authorDate];
                        if (isset($findings[$key])) {
                            ++$findings[$key]['occurrences'];
                            $findings[$key]['lastPath'] = $path;
                            if (count($findings[$key]['locations']) < self::MAX_LOCATIONS) {
                                $findings[$key]['locations'][] = $where;
                            }
                            $findings[$key]['removedCommit'] = $findings[$key]['removedDate'] = null; // added again
                        } else {
                            $values[$key] = $f['value'];
                            unset($f['value']);
                            $findings[$key] = $f + ['path' => $path, 'line' => $lineNo, 'commit' => $commit, 'date' => $date, 'authorDate' => $authorDate,
                                'occurrences' => 1, 'lastPath' => $path, 'removedCommit' => null, 'removedDate' => null, 'locations' => [$where]];
                        }
                    }
                    ++$lineNo;
                } elseif ('' !== $oldPath && str_starts_with($line, '-')) {
                    // a removed line: when it held a known secret, remember the (last) commit that removed it
                    foreach ($this->scanner->scanLine($oldPath, substr($line, 1)) as $f) {
                        if (isset($findings[$f['fingerprint']])) {
                            $findings[$f['fingerprint']]['removedCommit'] = $commit;
                            $findings[$f['fingerprint']]['removedDate'] = $date;
                        }
                    }
                }
            }
        }
        $log->wait();
        if (!$log->isSuccessful() && !str_contains($log->getErrorOutput(), 'does not have any commits')) {
            throw new \RuntimeException('git log : '.trim($log->getErrorOutput()));
        }

        // still published in the current version?
        $headFiles = [];
        foreach ($findings as $key => &$f) {
            $p = $f['lastPath'];
            $headFiles[$p] ??= $this->headFile($dir, $p);
            $f['inHead'] = null !== $headFiles[$p] && str_contains($headFiles[$p], $values[$key]);
            if ($f['inHead']) {
                $f['removedCommit'] = $f['removedDate'] = null; // still published, whatever happened in between
            }
            unset($f['lastPath']);
        }
        unset($f, $values);

        return array_values($findings);
    }

    private function headFile(string $dir, string $path): ?string
    {
        $p = new Process(['git', 'show', 'HEAD:'.$path], $dir);
        $p->setTimeout(60);
        $p->run();

        return $p->isSuccessful() ? $p->getOutput() : null;
    }

    private function git(array $args, ?string $cwd, int $timeout): string
    {
        $process = new Process(['git', ...$args], $cwd, ['GIT_TERMINAL_PROMPT' => '0', 'GIT_LFS_SKIP_SMUDGE' => '1']);
        $process->setTimeout($timeout);
        $process->mustRun();

        return $process->getOutput();
    }
}

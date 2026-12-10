<?php

namespace App\Github;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Reads WHO committed in a repository (optionally under one path), from the
 * git history only — no file content is downloaded (partial bare clone).
 * Returns public identities: the author name, the GitHub login when the
 * commit e-mail is GitHub's "noreply" address, and the other addresses that
 * signed the commits with their activity month by month (RM4009: public in
 * the history, kept to tie each commit to the editor it was made for; shown
 * masked only).
 */
class GitHistoryReader
{
    private const BOTS = '/\[bot\]|dependabot|github-actions|renovate|weblate|transifex|scrutinizer|stickler/i';
    private const NOREPLY = '/^(?:\d+\+)?([A-Za-z0-9](?:[A-Za-z0-9-]{0,38}))@users\.noreply\.github\.com$/i';

    /** @var array<string, string> clone URL => local bare clone */
    private array $clones = [];

    public function __construct(private readonly ?\App\Code\CodeMirror $mirror = null)
    {
    }

    /**
     * @param list<string> $paths sub-directories to restrict to (one entry per module); [''] = whole repository
     *
     * @return array<string, list<array{login: ?string, name: string, commits: int, first: string, last: string, emails: array<string, array{commits: int, first: string, last: string, months: array<string, int>}>}>> path => authors
     */
    public function authors(string $repository, array $paths = [''], bool $mirrored = true): array
    {
        $dir = $this->localRepository($repository, $mirrored);
        // a fork is read at its own last commit, in the mirror of its family (RM4121)
        $ref = $mirrored && null !== $this->mirror && !is_dir($repository) && null !== $this->mirror->dir($repository) ? $this->mirror->ref($repository) : 'HEAD';
        $out = [];
        foreach ($paths as $path) {
            $args = ['git', 'log', '--no-merges', '--format=%an%x09%ae%x09%as', $ref];
            if ('' !== $path && '.' !== $path) {
                array_push($args, '--', $path);
            }
            $process = new Process($args, $dir);
            $process->setTimeout(300);
            $process->run();
            $byKey = [];
            foreach (explode("\n", trim($process->getOutput())) as $line) {
                $parts = explode("\t", $line);
                if (3 !== count($parts) || preg_match(self::BOTS, $parts[0].' '.$parts[1])) {
                    continue;
                }
                [$name, $email, $date] = $parts;
                $email = mb_strtolower(trim($email));
                $login = preg_match(self::NOREPLY, $email, $m) ? mb_strtolower($m[1]) : null;
                $name = self::cleanName($name);
                $key = $login ?? 'n:'.mb_strtolower($name);
                $entry = $byKey[$key] ?? ['login' => $login, 'name' => $name, 'commits' => 0, 'first' => $date, 'last' => $date, 'emails' => []];
                ++$entry['commits'];
                $entry['first'] = min($entry['first'], $date);
                $entry['last'] = max($entry['last'], $date);
                // the addresses that signed its commits, month by month (RM4009): which editor each commit is for
                // (a noreply address too: it names the account, which says which editor the commit is for)
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $e = $entry['emails'][$email] ?? ['commits' => 0, 'first' => $date, 'last' => $date, 'months' => []];
                    ++$e['commits'];
                    $e['first'] = min($e['first'], $date);
                    $e['last'] = max($e['last'], $date);
                    $month = substr($date, 0, 7);
                    $e['months'][$month] = ($e['months'][$month] ?? 0) + 1;
                    $entry['emails'][$email] = $e;
                }
                $byKey[$key] = $entry;
            }
            $out[$path] = array_values($byKey);
        }

        return $out;
    }

    /** An author name that is an e-mail address (« jdupont@example.org »): what comes before the @. */
    public static function cleanName(string $name): string
    {
        $name = trim($name);
        if (preg_match('/^\s*([^@\s<>]+)@[^@\s<>]+\.[a-z]{2,}\s*$/i', $name, $m)) {
            return $m[1];
        }

        return trim((string) preg_replace('/\s*<?[^@\s<>]+@[^@\s<>]+\.[a-z]{2,}>?/i', '', $name)) ?: $name;
    }

    public function cleanup(): void
    {
        $fs = new Filesystem();
        foreach ($this->clones as $url => $dir) {
            if (str_starts_with($dir, sys_get_temp_dir())) {
                $fs->remove($dir);
            }
        }
        $this->clones = [];
    }

    /**
     * A local directory → [top of its git repository, its path inside] ('' at the top, or outside git).
     *
     * @return array{string, string}
     */
    public static function splitLocal(string $dir): array
    {
        $top = new Process(['git', 'rev-parse', '--show-toplevel'], $dir);
        $top->run();
        if (!$top->isSuccessful()) {
            return [$dir, ''];
        }
        $root = trim($top->getOutput());
        $real = realpath($dir) ?: $dir;
        $base = realpath($root) ?: $root;

        return [$root, $real === $base ? '' : ltrim(substr($real, \strlen($base)), '/')];
    }

    /**
     * A local path is used as is; a URL is read in its local mirror (RM4067: given its history when it
     * has none yet), else — not mirrored, or the core of Dolibarr, too big for a mirror — cloned in a
     * temporary directory (bare, commits and trees only).
     */
    private function localRepository(string $repository, bool $mirrored = true): string
    {
        if (is_dir($repository)) {
            $top = new Process(['git', 'rev-parse', '--show-toplevel'], $repository);
            $top->run();

            return $top->isSuccessful() ? trim($top->getOutput()) : $repository;
        }
        if ($mirrored && null !== $this->mirror && null !== $this->mirror->dir($repository)) {
            $this->mirror->ensure($repository);

            return $this->mirror->localPath($repository);
        }
        if (!isset($this->clones[$repository])) {
            $dir = sys_get_temp_dir().'/dmc-history-'.bin2hex(random_bytes(6));
            $clone = new Process(['git', 'clone', '--quiet', '--bare', '--filter=blob:none', $repository, $dir], null, ['GIT_TERMINAL_PROMPT' => '0']);
            $clone->setTimeout(600);
            $clone->mustRun();
            $this->clones[$repository] = $dir;
        }

        return $this->clones[$repository];
    }
}

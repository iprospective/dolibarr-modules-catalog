<?php

namespace App\Github;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Reads WHO committed in a repository (optionally under one path), from the
 * git history only — no file content is downloaded (partial bare clone).
 * Returns public identities: the author name, and the GitHub login when the
 * commit e-mail is GitHub's "noreply" address. E-mail addresses are used
 * for that recognition and never returned.
 */
class GitHistoryReader
{
    private const BOTS = '/\[bot\]|dependabot|github-actions|renovate|weblate|transifex|scrutinizer|stickler/i';
    private const NOREPLY = '/^(?:\d+\+)?([A-Za-z0-9](?:[A-Za-z0-9-]{0,38}))@users\.noreply\.github\.com$/i';

    /** @var array<string, string> clone URL => local bare clone */
    private array $clones = [];

    /**
     * @param list<string> $paths sub-directories to restrict to (one entry per module); [''] = whole repository
     *
     * @return array<string, list<array{login: ?string, name: string, commits: int, first: string, last: string}>> path => authors
     */
    public function authors(string $repository, array $paths = ['']): array
    {
        $dir = $this->localRepository($repository);
        $out = [];
        foreach ($paths as $path) {
            $args = ['git', 'log', '--no-merges', '--format=%an%x09%ae%x09%as', 'HEAD'];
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
                $login = preg_match(self::NOREPLY, trim($email), $m) ? mb_strtolower($m[1]) : null;
                $key = $login ?? 'n:'.mb_strtolower(trim($name));
                $entry = $byKey[$key] ?? ['login' => $login, 'name' => trim($name), 'commits' => 0, 'first' => $date, 'last' => $date];
                ++$entry['commits'];
                $entry['first'] = min($entry['first'], $date);
                $entry['last'] = max($entry['last'], $date);
                $byKey[$key] = $entry;
            }
            $out[$path] = array_values($byKey);
        }

        return $out;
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

    /** A local path is used as is; a URL is cloned (bare, commits and trees only). */
    private function localRepository(string $repository): string
    {
        if (is_dir($repository)) {
            $top = new Process(['git', 'rev-parse', '--show-toplevel'], $repository);
            $top->run();

            return $top->isSuccessful() ? trim($top->getOutput()) : $repository;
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

<?php

namespace App\Docs;

use App\Entity\Module;
use App\Enum\SourceType;

/**
 * Gives a module its README and changelog from the raw store (no network): the files of the folder
 * of the module in its own repository (not a fork); the ones at the root of the repository only when
 * the repository holds this module alone (the README of a collection of modules is not the module's).
 */
final class DocsApplier
{
    private const MAX_CHARS = 100_000;

    public function __construct(private readonly RawStore $store)
    {
    }

    /**
     * The repositories (clone URL => module folders) to read for a module: its sources from a repository,
     * not the forks, not the places git cannot clone.
     *
     * @return array<string, list<string>>
     */
    public static function repositories(Module $module): array
    {
        $repos = [];
        foreach ($module->getSources() as $source) {
            if (!\in_array($source->getType(), [SourceType::Github, SourceType::Forge], true) || $source->isFork()) {
                continue;
            }
            [$url, $descriptor] = array_pad(explode('#', $source->getReference(), 2), 2, '');
            if (!preg_match('#^https?://#', $url) || str_contains($url, 'sourceforge.net')) {
                continue;
            }
            $root = '' === $descriptor ? '' : \dirname($descriptor, 3);
            $repos[rtrim($url, '/')][] = '.' === $root ? '' : $root;
        }

        return array_map(static fn ($r) => array_values(array_unique($r)), $repos);
    }

    /**
     * @param array<string, int> $modulesPerRepo how many modules each repository holds (the root files
     *                                           of a repository with several modules are not used)
     *
     * @return bool whether a README or a changelog was found
     */
    public function apply(Module $module, array $modulesPerRepo = []): bool
    {
        $seen = false;
        foreach (self::repositories($module) as $url => $roots) {
            $meta = $this->store->meta($url);
            if (null === $meta) {
                continue;
            }
            $seen = true;
            $paths = array_keys($meta['files'] ?? []);
            foreach ($roots as $root) {
                $alone = '' === $root || ($modulesPerRepo[$url] ?? 1) <= 1;
                $readme = self::best($paths, $root, 'readme', $alone);
                $changelog = self::best($paths, $root, 'changelog', $alone);
                if (null === $readme && null === $changelog) {
                    continue;
                }
                $read = fn (?string $p) => null === $p ? null : self::clean((string) $this->store->read($url, $p));
                $docs = ['repo' => $url, 'commit' => $meta['commit'] ?? null, 'root' => $root, 'readme_path' => $readme, 'changelog_path' => $changelog,
                    // the branches named after a version of Dolibarr (RM3974): what it is maintained for
                    'version_branches' => array_values(array_filter($meta['branches'] ?? [], static fn ($b) => null !== \App\Quality\Compatibility::branchMajor($b))), ];
                $old = $module->getDocs();
                $same = null !== $old && array_intersect_key($old, $docs) == $docs;
                // same files of the same commit (RM3968): nothing written, the date of the check once a week
                if ($same && !\App\Entity\Seen::stale(isset($old['fetched_at']) ? new \DateTimeImmutable($old['fetched_at']) : null)) {
                    return true;
                }
                $module->setDocs($same ? $module->getReadme() : $read($readme), $same ? $module->getChangelog() : $read($changelog), $docs + ['fetched_at' => $meta['fetched_at'] ?? null]);

                return true;
            }
        }
        if ($seen && null !== $module->getDocs()) {
            $module->setDocs(null, null, null); // read again: no README any more
        }

        return false;
    }

    /** The README (or changelog) of a folder: no language suffix first, then French, then Markdown. */
    public static function best(array $paths, string $root, string $kind, bool $repoRootToo): ?string
    {
        $pattern = 'readme' === $kind ? '/^readme/i' : '/^(changelog|change_log|changes|history|news)/i';
        $folders = [$root];
        if ($repoRootToo && '' !== $root) {
            $folders[] = '';
        }
        foreach ($folders as $folder) {
            $prefix = '' === $folder ? '' : rtrim($folder, '/').'/';
            $candidates = array_filter($paths, static fn ($p) => \dirname($p) === ('' === $prefix ? '.' : rtrim($prefix, '/')) && preg_match($pattern, basename($p)));
            if (!$candidates) {
                continue;
            }
            usort($candidates, static function ($a, $b) {
                $rank = static function (string $p): int {
                    $name = strtolower(basename($p));
                    $lang = preg_match('/^[a-z_]+[._-]([a-z]{2})([_-][a-z]{2})?(\.|$)/', $name, $m) && !\in_array($m[1], ['md', 'tx', 'rs'], true) ? $m[1] : null;

                    return (null === $lang ? 0 : ('fr' === $lang ? 10 : 20)) + (preg_match('/\.(md|markdown)$/', $name) ? 0 : 5);
                };

                return $rank($a) <=> $rank($b) ?: strcmp($a, $b);
            });

            return $candidates[0];
        }

        return null;
    }

    private static function clean(string $text): ?string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
        }
        $text = trim(str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $text));

        return '' === $text ? null : mb_substr($text, 0, self::MAX_CHARS);
    }
}

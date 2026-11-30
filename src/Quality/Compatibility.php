<?php

namespace App\Quality;

/**
 * The most recent version of Dolibarr a module is maintained for, when its descriptor declares only
 * a minimum (need_dolibarr_version) — RM3974. Read, by reliability:
 *  1. the branches of its repository named after a version (« 20.0 », « v21 », « dolibarr-19 ») ;
 *  2. its README and changelog (« Dolibarr 20 », « testé sur 21.0 », « compatible 18 à 22 ») ;
 *  3. failing that, its recent activity: a module committed this year is presumed to run on one of
 *     the last versions (current − 2).
 */
final class Compatibility
{
    /** Major version of Dolibarr a branch is named after (« 20.0 », « v21 », « 19.0.x », « dolibarr_18 »), null otherwise. */
    public static function branchMajor(string $branch): ?int
    {
        if (!preg_match('/^(?:v|version[-_]?|dolibarr[-_]?|doli[-_]?|release[-_]?|develop[-_]?)?(\d{1,2})(?:\.\d+){0,2}(?:\.x)?$/i', $branch, $m)) {
            return null;
        }
        $major = (int) $m[1];

        return $major >= 3 && $major <= 40 ? $major : null;
    }

    /**
     * @param list<string> $branches
     *
     * @return array{major: int, source: string}|null
     */
    public static function fromBranches(array $branches, int $current): ?array
    {
        $best = null;
        foreach ($branches as $b) {
            $major = self::branchMajor($b);
            if (null !== $major && $major <= $current + 1 && (null === $best || $major > $best['major'])) {
                $best = ['major' => $major, 'source' => 'branche « '.$b.' » du dépôt'];
            }
        }

        return $best;
    }

    /**
     * Versions of Dolibarr named in a text: just after « Dolibarr » (within a few words), or after
     * « branche ». The highest one, no later than the next version.
     *
     * @return array{major: int, source: string}|null
     */
    /** What announces a work in progress, not a compatibility. */
    private const NOT_YET = '/\b(?:en\s+cours|à\s+venir|a\s+venir|prévue?s?|planned|upcoming|in\s+progress|work\s+in\s+progress|wip|todo|à\s+faire|bientôt|soon|not\s+yet|pas\s+encore|roadmap)\b/iu';

    public static function fromText(?string $text, string $what, int $current): ?array
    {
        if (null === $text || '' === $text) {
            return null;
        }
        $best = null;
        if (preg_match_all('/([^\n]{0,80})\b(?:dolibarr|doli|branche|branch)\b([^\n]{0,50})/iu', $text, $all)) {
            foreach ($all[2] as $i => $after) {
                // a work not finished is not a compatibility (« mise en compatibilité v19 → v22 en cours »)
                if (preg_match(self::NOT_YET, $all[1][$i].' '.$after)) {
                    continue;
                }
                $after = preg_split('/\b(?:php|mysql|mariadb|postgres\w*|module|version\s+du\s+module)\b/i', $after)[0];
                if (!preg_match_all('/(?<![\d.])(?:v)?(\d{1,2})(?:\.(?:\d+|x)){0,2}(?![\d%])/i', $after, $nums)) {
                    continue;
                }
                foreach ($nums[1] as $n) {
                    $major = (int) $n;
                    if ($major >= 3 && $major <= $current + 1 && (null === $best || $major > $best['major'])) {
                        $best = ['major' => $major, 'source' => $what];
                    }
                }
            }
        }

        return $best;
    }
}

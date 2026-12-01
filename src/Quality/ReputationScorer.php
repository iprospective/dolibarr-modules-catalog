<?php

namespace App\Quality;

use App\Account\AppSettings;
use App\Entity\Module;
use App\Entity\StatusDecision;
use Doctrine\DBAL\Connection;

/**
 * The score (0-100) and the activity status of the editors and of the contributors (RM3941),
 * from the modules they made.
 *
 * - Each module counts with its quality score; the BEST modules weigh the most (rank decay), and
 *   the recent, reviewed and popular ones (contribution()); for a contributor, by its share of
 *   the commits.
 * - A module that ended WELL — integrated into the core of Dolibarr, or replaced by a better module
 *   (theirs or a competitor's) — is not held against them: its upkeep and its compatibility are
 *   left out, only the rest of its quality counts. A module integrated into the core even gives a
 *   small bonus, as do the pull requests merged into the core for a contributor.
 * - Few modules weigh little: the average is pulled towards 50 (bayesian), and the number of
 *   modules is kept as the confidence of the score.
 * - The reviews of an editor count for 30 % of its quality when there are some.
 * - For an editor, the size of its catalogue gives up to 15 points (the quality up to 85): with the
 *   same average quality, an editor of 10 modules is ahead of an editor of one module.
 * - Taking part in the community (RM4007): a few points per DevCamp attended (editors and contributors,
 *   capped), and a few for an editor that is a preferred partner of the Dolibarr association.
 * The figures above are the defaults: administration › Configuration › Qualité (AppSettings).
 */
final class ReputationScorer
{
    /** prior: as if every editor had prior_weight (setting, 2 by default) modules of score 50 */
    private const PRIOR = 50.0;

    /** Lifecycles of a module that no longer lives: judged without their obsolescence. */
    public const OBSOLETE = [Activity::ABANDONED, Activity::REPLACED, Activity::CORE, Activity::WITHDRAWN];
    // the n-th best module weighs 1 / (1 + rank_decay × n) (setting): the best modules make the score

    public function __construct(private readonly Connection $db, private readonly \App\People\PeopleLinker $linker)
    {
    }

    /**
     * What a module brings to its authors (RM3941): its score and its weight.
     *
     * - an OBSOLETE module (abandoned, replaced, integrated into the core, withdrawn) is judged
     *   without its obsolescence: its upkeep and compatibility are left out, only the rest of its
     *   quality counts — and it weighs less than a living module;
     * - the recent modules weigh more than the old ones;
     * - a module with reviews (good or bad) weighs more: it is better known;
     * - a popular module weighs more than a test repository.
     * The BEST modules then weigh the most (average()).
     *
     * @param array{total: int, criteria: list<array{key: string, points: float}>} $score
     *
     * @return array{value: float, weight: float, core: bool, rest: float}
     */
    public static function contribution(array $score, Module $module, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $lifecycle = $module->getLifecycle();
        $points = array_column($score['criteria'], 'points', 'key');
        $value = (float) $score['total'];
        $obsolete = \in_array($lifecycle, self::OBSOLETE, true);
        // without its upkeep and popularity, judged for an editor over all its modules (EditorCriteria)
        $w = QualityScorer::weights();
        $out = ['entretien', 'popularite', ...($obsolete ? ['compatibilite'] : [])];
        $left = array_sum($w) - array_sum(array_intersect_key($w, array_flip($out)));
        $rest = $left > 0 ? ($score['total'] - array_sum(array_intersect_key($points, array_flip($out)))) / $left * 100 : 50.0;
        if ($obsolete) {
            $kept = QualityScorer::weights();
            unset($kept['entretien'], $kept['compatibilite']);
            $value = array_sum($kept) > 0 ? ($score['total'] - ($points['entretien'] ?? 0) - ($points['compatibilite'] ?? 0)) / array_sum($kept) * 100 : 50.0;
        }
        $last = $module->getLastActivityAt();
        $months = null !== $last ? Activity::months($last, $now) : null;
        $recency = null === $months ? 0.6 : ($months < 24 ? 1.0 : ($months < 48 ? 0.75 : 0.5));
        $reviewed = 1 + min(1.0, $module->getRatingCount() / 3);
        $weight = (1 + ($points['popularite'] ?? 0) / 5) * $recency * $reviewed * ($obsolete ? (float) AppSettings::value('obsolete_weight') : 1.0);

        return ['value' => $value, 'weight' => $weight, 'core' => Activity::CORE === $lifecycle, 'rest' => max(0.0, min(100.0, $rest))];
    }

    /**
     * Computes and stores the score and the activity of every editor and contributor.
     *
     * @param array<int, array{value: float, weight: float, core: bool}> $modules module id => contribution()
     *
     * @return array{editors: array<string, int>, people: array<string, int>} number per activity status
     */
    public function run(array $modules, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $this->linker->run(); // each account to its person (RM3976), before the scores of the people
        $decisions = [];
        foreach ($this->db->fetchAllAssociative("SELECT target_type, target_key, value, note FROM status_decision WHERE field = 'activity'") as $d) {
            $decisions[$d['target_type']][$d['target_key']] = $d;
        }

        return [
            'editors' => $this->editors($modules, $decisions[StatusDecision::EDITOR] ?? [], $now),
            'people' => $this->people($modules, $decisions[StatusDecision::PERSON] ?? [], $now),
        ];
    }

    private function editors(array $modules, array $decisions, \DateTimeImmutable $now): array
    {
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT e.id, e.slug, m.id AS module_id, m.last_activity_at,
                   (SELECT MAX(c.last_at) FROM module_contribution c WHERE c.module_id = m.id) AS commit_at
            FROM editor e LEFT JOIN module m ON m.editor_id = e.id AND NOT m.core AND NOT m.fork_only
                 AND (m.test_flag IS NULL OR m.test_flag = 'admin:real')
            ORDER BY e.id
            SQL);
        $by = [];
        foreach ($rows as $r) {
            $by[$r['id']]['slug'] = $r['slug'];
            $by[$r['id']]['modules'] ??= [];
            $by[$r['id']]['dates'] ??= [];
            if (null !== $r['module_id']) {
                $by[$r['id']]['modules'][] = (int) $r['module_id'];
                $by[$r['id']]['dates'][] = $r['last_activity_at'];
                $by[$r['id']]['dates'][] = $r['commit_at'];
            }
        }
        $reviews = [];
        foreach ($this->db->fetchAllAssociative('SELECT editor_id, AVG(rating) AS avg, COUNT(*) AS n FROM review WHERE editor_id IS NOT NULL GROUP BY editor_id') as $r) {
            $reviews[$r['editor_id']] = ['avg' => (float) $r['avg'], 'n' => (int) $r['n']];
        }
        $devcamps = $this->db->fetchAllKeyValue('SELECT editor_id, COUNT(*) FROM devcamp_editor GROUP BY editor_id');
        $partners = array_flip(array_map('intval', $this->db->fetchFirstColumn('SELECT id FROM editor WHERE preferred_partner')));
        $team = $this->teams();
        $whole = EditorCriteria::bulk($this->db);
        $w = QualityScorer::weights();
        $share = [($w['entretien'] ?? 0) / max(1, array_sum($w)), ($w['popularite'] ?? 0) / max(1, array_sum($w))];
        $count = [];
        $this->db->beginTransaction();
        foreach ($by as $id => $e) {
            // the quality of its modules without their upkeep and popularity, judged over all of them
            $items = array_map(static fn (int $m) => ['c' => isset($modules[$m]) ? ['value' => $modules[$m]['rest'] ?? $modules[$m]['value']] + $modules[$m] : null, 'share' => 1.0], $e['modules']);
            [$score, $n] = $this->average($items, 0);
            if (null !== $score) {
                $score = (1 - $share[0] - $share[1]) * $score + 100 * ($share[0] * ($whole[$id]['maintenance'] ?? 0.0) + $share[1] * ($whole[$id]['popularity'] ?? 0.0));
            }
            if (null !== $score && isset($reviews[$id])) {
                $rv = $reviews[$id];
                $bayes = (3 * 3 + $rv['avg'] * $rv['n']) / (3 + $rv['n']);
                $share = (int) AppSettings::value('editor_reviews_share') / 100;
                $score = (1 - $share) * $score + $share * (($bayes - 1) / 4 * 100);
            }
            if (null !== $score) {
                $score = min(100, (100 - self::volumeMax()) / 100 * $score + self::volumePoints($n));
                $score = min(100, $score + self::communityPoints((int) ($devcamps[$id] ?? 0), isset($partners[(int) $id])));
                $score = min(100, $score + self::teamPoints($team[$id]['members'] ?? 0, $team[$id]['contributors'] ?? 0));
            }
            [$status, $reason, $decided, $last] = $this->activity($e['dates'], $decisions[$e['slug']] ?? null, $now, 'modules');
            $count[$status] = ($count[$status] ?? 0) + 1;
            $values = [null !== $score ? (int) round($score) : null, $n, $status, $reason, $decided ? 'true' : 'false', $last];
            $this->db->executeStatement(
                // only what changed (RM3968): a computation that changes nothing writes nothing
                'UPDATE editor SET quality_score = ?, scored_modules = ?, activity = ?, activity_reason = ?, activity_decided = ?, last_activity_at = ? WHERE id = ?'
                .' AND (quality_score, scored_modules, activity, activity_reason, activity_decided, last_activity_at) IS DISTINCT FROM (?::int, ?::int, ?, ?, ?::boolean, ?::timestamp)',
                [...$values, $id, ...$values],
            );
        }
        $this->db->commit();

        return $count;
    }

    private function people(array $modules, array $decisions, \DateTimeImmutable $now): array
    {
        $contrib = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT c.person_id, c.module_id, c.commits, c.last_at,
                   SUM(c.commits) OVER (PARTITION BY c.module_id) AS total
            FROM module_contribution c
            SQL);
        $byPerson = [];
        foreach ($contrib as $r) {
            $byPerson[$r['person_id']][] = $r;
        }
        $core = [];
        foreach ($this->db->fetchAllAssociative(<<<'SQL'
            SELECT author_login, COUNT(*) FILTER (WHERE kind = 'pr' AND state = 'merged') AS merged,
                   COUNT(*) FILTER (WHERE kind = 'pr' AND state = 'closed_unmerged') AS unmerged,
                   COUNT(*) FILTER (WHERE kind = 'pr' AND state = 'open') AS open,
                   COUNT(*) FILTER (WHERE kind = 'issue') AS issues,
                   MAX(GREATEST(created_at, COALESCE(closed_at, created_at))) AS last_at
            FROM core_proposal WHERE author_login IS NOT NULL GROUP BY author_login
            SQL) as $r) {
            $core[mb_strtolower($r['author_login'])] = $r;
        }
        // a person groups its accounts (RM3976): their commits and their core items count together
        $groups = [];
        $people = $this->db->fetchAllAssociative('SELECT id, login, name_key, owner_id FROM person');
        foreach ($people as $p) {
            $groups[(int) ($p['owner_id'] ?? $p['id'])][] = $p;
        }
        $devcamps = $this->db->fetchAllKeyValue('SELECT person_id, COUNT(*) FROM devcamp_person GROUP BY person_id');
        $count = [];
        $this->db->beginTransaction();
        foreach ($people as $p) {
            if (null !== $p['owner_id']) {
                // an account of another person: its figures are the person's
                $this->db->executeStatement('UPDATE person SET quality_score = NULL, scored_modules = 0, core_score = NULL, core_detail = NULL WHERE id = ? AND (quality_score IS NOT NULL OR scored_modules <> 0 OR core_score IS NOT NULL)', [$p['id']]);
                continue;
            }
            $perModule = [];
            $dates = [];
            $pr = null;
            foreach ($groups[(int) $p['id']] ?? [$p] as $account) {
                foreach ($byPerson[$account['id']] ?? [] as $c) {
                    $m = $perModule[$c['module_id']] ?? ['commits' => 0, 'total' => (int) $c['total']];
                    $m['commits'] += (int) $c['commits'];
                    $perModule[$c['module_id']] = $m;
                    $dates[] = $c['last_at'];
                }
                $a = null !== $account['login'] ? ($core[mb_strtolower($account['login'])] ?? null) : null;
                if (null !== $a) {
                    $pr ??= ['merged' => 0, 'unmerged' => 0, 'open' => 0, 'issues' => 0, 'last_at' => null];
                    foreach (['merged', 'unmerged', 'open', 'issues'] as $k) {
                        $pr[$k] += (int) $a[$k];
                    }
                    $pr['last_at'] = max((string) $pr['last_at'], (string) $a['last_at']) ?: null;
                }
            }
            $items = [];
            foreach ($perModule as $moduleId => $m) {
                $items[] = ['c' => $modules[$moduleId] ?? null, 'share' => $m['total'] > 0 ? min(1.0, $m['commits'] / $m['total']) : 1.0];
            }
            $dates[] = $pr['last_at'] ?? null;
            [$moduleScore, $n] = $this->average($items, 0);
            $element = null !== $pr ? self::coreElement($pr, $now) : null;
            $score = self::withCore($moduleScore, $element);
            if (null !== $score) {
                $score = min(100, $score + self::communityPoints((int) ($devcamps[$p['id']] ?? 0), false));
            }
            $coreValues = null !== $element ? [(int) round($element['value']), json_encode($element, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)] : [null, null];
            $key = null !== $p['login'] ? 'login:'.$p['login'] : 'name:'.$p['name_key'];
            [$status, $reason, $decided, $last] = $this->activity($dates, $decisions[$key] ?? null, $now, 'commits, contributions au cœur');
            $count[$status] = ($count[$status] ?? 0) + 1;
            $values = [null !== $score ? (int) round($score) : null, $n, $status, $reason, $decided ? 'true' : 'false', $last, ...$coreValues];
            $this->db->executeStatement(
                // only what changed (RM3968): a computation that changes nothing writes nothing
                'UPDATE person SET quality_score = ?, scored_modules = ?, activity = ?, activity_reason = ?, activity_decided = ?, last_activity_at = ?, core_score = ?, core_detail = ? WHERE id = ?'
                .' AND (quality_score, scored_modules, activity, activity_reason, activity_decided, last_activity_at, core_score, core_detail::jsonb) IS DISTINCT FROM (?::int, ?::int, ?, ?, ?::boolean, ?::timestamp, ?::int, ?::jsonb)',
                [...$values, $p['id'], ...$values],
            );
        }
        $this->db->commit();

        return $count;
    }

    /**
     * The element « contributions to the core of Dolibarr » of a contributor (RM3973), 0-100: the pull
     * requests merged (logarithmic, full at core_full_merged), their acceptance rate (cautious with
     * few), the issues opened, the recency; weights core_weight_* (brought back to 100). Null when
     * there is too little to judge (no merged PR and fewer than 3 issues): it then does not count.
     *
     * @param array{merged: int|string, unmerged: int|string, open: int|string, issues: int|string, last_at: ?string} $c
     *
     * @return array{value: float, share: float, merged: int, unmerged: int, open: int, issues: int, last: ?string, points: array<string, float>}|null
     */
    public static function coreElement(array $c, ?\DateTimeImmutable $now = null): ?array
    {
        $now ??= new \DateTimeImmutable();
        [$merged, $unmerged, $open, $issues] = [(int) $c['merged'], (int) $c['unmerged'], (int) $c['open'], (int) $c['issues']];
        if (0 === $merged && $issues < 3) {
            return null;
        }
        $full = max(2, (int) AppSettings::value('core_full_merged'));
        $volume = min(1.0, log(1 + $merged) / log(1 + $full));
        $w = [];
        foreach (['merged', 'acceptance', 'issues', 'recency'] as $k) {
            $w[$k] = max(0.0, (float) AppSettings::value('core_weight_'.$k));
        }
        $sum = array_sum($w) ?: 1.0;
        $months = null !== ($c['last_at'] ?? null) ? Activity::months(new \DateTimeImmutable($c['last_at']), $now) : null;
        $ratio = [
            'merged' => $volume,
            // bayesian: as if 2 PR out of 4 had been accepted
            'acceptance' => $merged + $unmerged > 0 ? ($merged + 2) / ($merged + $unmerged + 4) : 0.0,
            'issues' => min(1.0, log(1 + $issues) / log(51)),
            'recency' => null === $months ? 0.0 : ($months < 12 ? 1.0 : ($months < 36 ? 0.5 : 0.0)),
        ];
        $points = [];
        foreach ($ratio as $k => $r) {
            $points[$k] = round($w[$k] / $sum * 100 * $r, 1);
        }
        $min = (int) AppSettings::value('core_share_min') / 100;
        $max = max($min, (int) AppSettings::value('core_share_max') / 100);

        return [
            'value' => array_sum($points), 'share' => round($min + ($max - $min) * $volume, 3),
            'merged' => $merged, 'unmerged' => $unmerged, 'open' => $open, 'issues' => $issues,
            'last' => null !== ($c['last_at'] ?? null) ? substr((string) $c['last_at'], 0, 10) : null, 'points' => $points,
        ];
    }

    /**
     * The score of a contributor (RM3973): its modules, and its contributions to the core for their
     * share (core_share_min to core_share_max, by their volume). Without module: the core alone;
     * with modules, the core does not lower the score (core_never_lowers).
     */
    public static function withCore(?float $modules, ?array $core): ?float
    {
        if (null === $core) {
            return $modules;
        }
        if (null === $modules) {
            return $core['value'];
        }
        $mixed = (1 - $core['share']) * $modules + $core['share'] * $core['value'];

        return AppSettings::value('core_never_lowers') ? max($modules, $mixed) : $mixed;
    }

    /** Points for taking part in the community (RM4007): per DevCamp attended (capped), preferred partner. */
    public static function communityPoints(int $devcamps, bool $preferredPartner): float
    {
        return min((float) AppSettings::value('devcamp_max'), $devcamps * (float) AppSettings::value('devcamp_points'))
            + ($preferredPartner ? (float) AppSettings::value('partner_points') : 0.0);
    }

    /**
     * The team of each editor (RM4009): its members (not refused by an administrator) and the people who
     * committed in its modules, forks included (accounts of one person counted once).
     *
     * @return array<int, array{members: int, contributors: int}>
     */
    public function teams(): array
    {
        $out = [];
        foreach ($this->db->fetchAllAssociative("SELECT m.editor_id, COUNT(DISTINCT COALESCE(p.owner_id, p.id)) n FROM editor_member m JOIN editor e ON e.id = m.editor_id JOIN person p ON p.id = m.person_id
            WHERE NOT EXISTS (SELECT 1 FROM editor_member_decision d WHERE d.editor_slug = e.slug AND d.login = p.login AND NOT d.member) GROUP BY m.editor_id") as $r) {
            $out[(int) $r['editor_id']]['members'] = (int) $r['n'];
        }
        foreach ($this->db->fetchAllAssociative('SELECT m.editor_id, COUNT(DISTINCT COALESCE(p.owner_id, p.id)) n FROM module_contribution c JOIN module m ON m.id = c.module_id JOIN person p ON p.id = c.person_id WHERE m.editor_id IS NOT NULL AND NOT m.core AND NOT m.fork_only AND (m.test_flag IS NULL OR m.test_flag = \'admin:real\') GROUP BY m.editor_id') as $r) {
            $out[(int) $r['editor_id']]['contributors'] = (int) $r['n'];
        }

        return $out;
    }

    /** Points for the team of an editor (RM4009): its members, the contributors of its modules (logarithmic, capped). */
    public static function teamPoints(int $members, int $contributors): float
    {
        $scale = static fn (int $n, string $max, string $full) => $n <= 0 ? 0.0 : (float) AppSettings::value($max) * min(1.0, log(1 + $n) / log(1 + max(1, (int) AppSettings::value($full))));

        return $scale($members, 'team_members_max', 'team_members_full') + $scale($contributors, 'team_contributors_max', 'team_contributors_full');
    }

    /** 1 module → 3 points, 5 → 7.8, 10 → 10.5, 30 and more → 15 (logarithmic: the first modules count most). */
    public static function volumeMax(): int
    {
        return (int) AppSettings::value('volume_max');
    }

    public static function volumePoints(int $modules): float
    {
        $full = max(2, (int) AppSettings::value('volume_full'));

        return $modules <= 0 ? 0.0 : self::volumeMax() * min(1.0, log(1 + $modules) / log(1 + $full));
    }

    /**
     * @param list<array{c: ?array{value: float, weight: float, core: bool}, share: float}> $items
     *
     * @return array{?float, int} score (null = nothing to judge on), number of modules scored
     */
    private function average(array $items, int $mergedInCore): array
    {
        $items = array_values(array_filter($items, static fn ($i) => null !== $i['c']));
        // the best modules first: they weigh the most
        usort($items, static fn ($a, $b) => $b['c']['value'] <=> $a['c']['value']);
        $sum = 0.0;
        $weights = 0.0;
        $inCore = 0;
        foreach ($items as $rank => $i) {
            $w = $i['c']['weight'] * (0.3 + 0.7 * min(1.0, $i['share'])) / (1 + (float) AppSettings::value('rank_decay') * $rank);
            $sum += $w * $i['c']['value'];
            $weights += $w;
            $inCore += $i['c']['core'] ? 1 : 0;
        }
        $n = \count($items);
        if (0 === $n && 0 === $mergedInCore) {
            return [null, 0]; // a contributor without module: the core alone (withCore())
        }
        $prior = (float) AppSettings::value('prior_weight');
        $score = ($prior * self::PRIOR + $sum) / ($prior + $weights);
        $score += min(9, 3 * $inCore) + min(10, 4 * log10(1 + $mergedInCore));

        return [max(0, min(100, $score)), $n];
    }

    /**
     * @param list<?string> $dates
     *
     * @return array{string, string, bool, ?string} status, reason, decided, last activity (Y-m-d)
     */
    private function activity(array $dates, ?array $decision, \DateTimeImmutable $now, string $what): array
    {
        $dates = array_filter($dates, static fn ($d) => null !== $d && '' !== $d && substr($d, 0, 10) <= $now->format('Y-m-d'));
        $last = [] === $dates ? null : substr(max($dates), 0, 10);
        if (null !== $decision) {
            return [$decision['value'], $decision['note'] ?? 'décision d\'un administrateur', true, $last];
        }
        $status = Activity::actor(null !== $last ? new \DateTimeImmutable($last) : null, $now);

        return [$status, null !== $last ? sprintf('dernier signe de vie (%s) : %s', $what, $last) : 'aucune date connue', false, $last];
    }
}

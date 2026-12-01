<?php

namespace App\Quality;

use App\Analysis\CodeRules;
use App\Entity\Editor;
use Doctrine\DBAL\Connection;

/**
 * The criteria of the score of the modules, brought up to their editor (RM4009), each the way that
 * makes sense for it:
 *  - maintenance: each of its modules neither abandoned nor gone weighs by the age of its last update
 *    (1 within a year, 0.9 at 3 years, 0.5 at 6, 0 at 10), averaged;
 *  - compatibility: shares of its modules (compatible with the current version, with one of the last 3);
 *  - the modules replaced, integrated into the core or withdrawn are left aside;
 *  - popularity: the sums of its stars, forks, public downloads and usage figures, on a log scale;
 *  - collaboration: the distinct people over all its modules, the median per module, the share of
 *    modules made by several people;
 *  - good practices: the average score of the modules analysed, and each rule over all of them (the
 *    share of the modules it applies to that respect it): the rules it most often breaks;
 *  - reviews: the reviews of all its modules pooled (a cautious average), not an average of averages.
 * Plus, for each, the average of the points of the criterion over the modules where it is known.
 */
final class EditorCriteria
{
    private const LEFT_ASIDE = [Activity::REPLACED, Activity::CORE, Activity::WITHDRAWN];
    /** Age of the last update (years) => weight, linear in between. */
    public const MAINTENANCE_CURVE = [1 => 1.0, 3 => 0.9, 6 => 0.5, 10 => 0.0];
    /** Public downloads (or usage figures) worth one star. */
    public const DOWNLOADS_PER_STAR = 20;

    public function __construct(private readonly Connection $db, private readonly QualityScorer $scorer)
    {
    }

    /** @return array<string, array{label: string, average: ?int, known: int, of: int, facts: list<string>}> criterion => what it gives */
    public function of(Editor $editor): array
    {
        $modules = $this->db->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT m.id, m.lifecycle, m.last_activity_at, m.dolibarr_max, m.code_analysis::text AS code
            FROM module m WHERE m.editor_id = ? AND NOT m.core AND NOT m.fork_only AND (m.test_flag IS NULL OR m.test_flag = 'admin:real')
            SQL, [$editor->getId()]);
        if ([] === $modules) {
            return [];
        }
        $ids = array_keys($modules);
        $in = implode(',', array_map('intval', $ids));
        $live = array_filter($modules, static fn ($m) => !\in_array($m['lifecycle'], self::LEFT_ASIDE, true));
        $out = [];

        // the average of the points of each criterion, where known
        $avg = [];
        foreach ($this->db->fetchAllAssociative("SELECT criterion, AVG(raw) a, COUNT(*) n FROM score_item WHERE known AND module_id IN ($in) GROUP BY criterion") as $r) {
            $avg[$r['criterion']] = $r;
        }
        $put = function (string $key, array $facts, int $of, ?int $value = null, ?int $known = null) use (&$out, $avg) {
            $max = QualityScorer::CRITERIA[$key][1];
            $out[$key] = ['label' => QualityScorer::CRITERIA[$key][0], 'average' => $value ?? (isset($avg[$key]) && $max > 0 ? (int) round(100 * $avg[$key]['a'] / $max) : null),
                'known' => $known ?? (int) ($avg[$key]['n'] ?? 0), 'of' => $of, 'facts' => $facts];
        };

        // maintenance: the modules neither abandoned nor gone, by the age of their last update
        $kept = array_filter($live, static fn ($m) => Activity::ABANDONED !== $m['lifecycle']);
        [$share, $byYear] = self::maintenance(array_map(static fn ($m) => null !== $m['last_activity_at'] ? new \DateTimeImmutable($m['last_activity_at']) : null, $kept), new \DateTimeImmutable());
        $last = max(array_map(static fn ($m) => (string) $m['last_activity_at'], $modules));
        $put('entretien', array_filter([
            [] !== $byYear ? 'dernière mise à jour de ses modules non abandonnés — '.self::years($byYear, \count($kept)) : null,
            \count($live) > \count($kept) ? sprintf('%d module(s) abandonné(s) laissé(s) de côté', \count($live) - \count($kept)) : null,
            '' !== $last ? 'dernière activité : '.substr($last, 0, 10) : null,
            \count($modules) > \count($live) ? sprintf('%d module(s) remplacé(s), intégré(s) au cœur ou retiré(s) laissé(s) de côté', \count($modules) - \count($live)) : null,
        ]), \count($kept), null !== $share ? (int) round(100 * $share) : null, array_sum($byYear));

        // compatibility
        $current = $this->scorer->currentMajor();
        $known = array_filter($live, static fn ($m) => null !== $m['dolibarr_max']);
        $now = \count(array_filter($known, static fn ($m) => (int) $m['dolibarr_max'] >= $current));
        $recent = \count(array_filter($known, static fn ($m) => (int) $m['dolibarr_max'] > $current - 3));
        $best = [] !== $known ? max(array_map(static fn ($m) => (int) $m['dolibarr_max'], $known)) : null;
        $put('compatibilite', array_filter([
            [] !== $known ? sprintf('%d %% compatibles avec Dolibarr %d, %d %% avec l\'une des 3 dernières versions (sur %d dont la compatibilité est connue)', round(100 * $now / \count($known)), $current, round(100 * $recent / \count($known)), \count($known)) : 'compatibilité de ses modules inconnue',
            null !== $best ? 'version la plus récente prise en charge : '.$best : null,
        ]), \count($live));

        // popularity: sums, on a log scale
        $p = $this->db->fetchAssociative(<<<SQL
            SELECT COALESCE(SUM(CASE WHEN COALESCE(payload->>'fork', '') NOT IN ('1', 'true') THEN (payload->>'stars')::int END), 0) AS stars,
                   COALESCE(SUM(CASE WHEN COALESCE(payload->>'fork', '') NOT IN ('1', 'true') THEN (payload->>'downloads')::int END), 0) AS downloads,
                   COALESCE(SUM(CASE WHEN COALESCE(payload->>'fork', '') NOT IN ('1', 'true') THEN (payload->>'forks')::int END), 0) AS forks,
                   COUNT(*) FILTER (WHERE COALESCE(payload->>'fork', '') IN ('1', 'true')) AS copies
            FROM module_source WHERE module_id IN ($in) AND type IN ('github', 'forge')
            SQL);
        $usage = (int) $this->db->fetchOne("SELECT COALESCE(SUM(COALESCE(downloads, installs, 0)), 0) FROM module_stat WHERE module_id IN ($in) AND period >= ?", [(new \DateTimeImmutable('first day of this month -12 months'))->format('Y-m-d')]);
        $forks = max((int) $p['forks'], (int) $p['copies']); // the forks GitHub counts, or those found
        $put('popularite', array_filter([
            sprintf('%d étoile(s) en tout', $p['stars']),
            $forks > 0 ? sprintf('%d fork(s) de ses modules', $forks) : null,
            $p['downloads'] > 0 ? sprintf('%d téléchargement(s) publics', $p['downloads']) : null,
            $usage > 0 ? 'chiffres d\'usage transmis par l\'éditeur (privés)' : null,
        ]), \count($modules), (int) round(100 * self::popularity((int) $p['stars'], $forks, (int) $p['downloads'] + $usage, (int) \App\Account\AppSettings::value('editor_pop_full'))));

        // collaboration
        $per = array_map('intval', $this->db->fetchFirstColumn("SELECT COUNT(DISTINCT COALESCE(p.owner_id, p.id)) FROM module_contribution c JOIN person p ON p.id = c.person_id WHERE c.module_id IN ($in) GROUP BY c.module_id"));
        $people = (int) $this->db->fetchOne("SELECT COUNT(DISTINCT COALESCE(p.owner_id, p.id)) FROM module_contribution c JOIN person p ON p.id = c.person_id WHERE c.module_id IN ($in)");
        sort($per);
        $put('collaboration', [] === $per ? ['historique des commits de ses modules inconnu'] : [
            sprintf('%d personne(s) ont commité dans ses modules', $people),
            sprintf('médiane : %s par module', $per[intdiv(\count($per), 2)]),
            sprintf('%d %% de ses modules faits à plusieurs (%d sur %d connus)', round(100 * \count(array_filter($per, static fn ($n) => $n >= 2)) / \count($per)), \count(array_filter($per, static fn ($n) => $n >= 2)), \count($per)),
        ], \count($modules));

        // good practices: each rule over all its modules
        $scores = $rules = [];
        foreach ($modules as $m) {
            $code = null !== $m['code'] ? json_decode($m['code'], true) : null;
            if (!\is_array($code)) {
                continue;
            }
            null !== ($code['score'] ?? null) && $scores[] = (int) $code['score'];
            foreach ($code['checks'] ?? [] as $rule => $c) {
                if (($c['ok'] ?? 0) + ($c['ko'] ?? 0) > 0) {
                    $rules[$rule]['applies'] = ($rules[$rule]['applies'] ?? 0) + 1;
                    $rules[$rule]['met'] = ($rules[$rule]['met'] ?? 0) + (0 === ($c['ko'] ?? 0) ? 1 : 0);
                }
            }
        }
        $worst = [];
        foreach ($rules as $rule => $r) {
            if ($r['met'] < $r['applies'] && isset(CodeRules::RULES[$rule])) {
                $worst[] = [$r['met'] / $r['applies'], sprintf('%s : %d %% des modules (%d sur %d)', CodeRules::RULES[$rule][0], round(100 * $r['met'] / $r['applies']), $r['met'], $r['applies'])];
            }
        }
        usort($worst, static fn ($a, $b) => $a[0] <=> $b[0]);
        $put('pratiques', [] === $scores ? ['code de ses modules non analysé'] : [
            sprintf('note moyenne du code : %d/100 sur %d module(s) analysé(s)', round(array_sum($scores) / \count($scores)), \count($scores)),
            ...([] !== $worst ? ['règles les moins respectées — '.implode(' ; ', array_column(\array_slice($worst, 0, 3), 1))] : ['toutes les règles respectées partout']),
        ], \count($modules));

        // reviews of its modules, pooled
        $r = $this->db->fetchAssociative("SELECT COUNT(*) n, AVG(rating) a FROM review WHERE module_id IN ($in)");
        $put('avis', 0 === (int) $r['n'] ? ['pas encore d\'avis sur ses modules'] : [
            sprintf('%d avis sur ses modules, moyenne %s/5 (prudente : %s/5)', $r['n'], number_format((float) $r['a'], 1, ',', ''), number_format((3 * 3 + (float) $r['a'] * (int) $r['n']) / (3 + (int) $r['n']), 1, ',', '')),
        ], \count($modules));

        // in the order of the score
        return array_replace(array_intersect_key(array_flip(['entretien', 'compatibilite', 'popularite', 'collaboration', 'pratiques', 'avis']), $out), $out);
    }

    /**
     * Maintenance of an editor: each module weighs by the age of its last update along MAINTENANCE_CURVE
     * (1 within a year, 0.9 at 3 years, 0.5 at 6, 0 at 10, linear in between), averaged. All updated
     * within the year: 1; half of them 3 years ago: at least 0.45; half of them 6 years ago: 0.25.
     *
     * @param array<?\DateTimeImmutable> $lasts the last update of each module (null: unknown, weighs 0)
     *
     * @return array{?float, array<int, int>} the score (0-1, null without module), the modules by year
     */
    public static function maintenance(array $lasts, \DateTimeImmutable $now): array
    {
        if ([] === $lasts) {
            return [null, []];
        }
        $byYear = [];
        $sum = 0.0;
        foreach ($lasts as $d) {
            if (null === $d) {
                continue;
            }
            $age = max(0.0, Activity::months($d, $now) / 12);
            $x = max(1, (int) ceil($age));
            $byYear[$x] = ($byYear[$x] ?? 0) + 1;
            $sum += self::weight($age);
        }
        ksort($byYear);

        return [$sum / \count($lasts), $byYear];
    }

    /** The weight of a module last updated $age years ago. */
    public static function weight(float $age): float
    {
        $prevX = $prevY = null;
        foreach (self::MAINTENANCE_CURVE as $x => $y) {
            if ($age <= $x) {
                return null === $prevX ? $y : $prevY + ($y - $prevY) * ($age - $prevX) / ($x - $prevX);
            }
            [$prevX, $prevY] = [$x, $y];
        }

        return (float) $prevY;
    }

    /** Popularity of an editor (0-1): log(1 + stars + forks + downloads / 20) over log(1 + full). */
    public static function popularity(int $stars, int $forks, int $downloads, int $full): float
    {
        return min(1.0, log(1 + $stars + $forks + $downloads / self::DOWNLOADS_PER_STAR) / log(1 + max(2, $full)));
    }

    /** « moins d'un an : 20 %, 1-2 ans : 30 %, …, plus de 4 ans : 10 % ». */
    private static function years(array $byYear, int $of): string
    {
        $out = $older = [];
        foreach ($byYear as $x => $n) {
            $x <= 4 ? $out[] = sprintf('%s : %d %%', 1 === $x ? 'moins d\'un an' : sprintf('%d-%d ans', $x - 1, $x), round(100 * $n / $of)) : $older[] = $n;
        }
        [] !== $older && $out[] = sprintf('plus de 4 ans : %d %%', round(100 * array_sum($older) / $of));

        return implode(', ', $out);
    }

    /**
     * The maintenance and popularity (0-1) of every editor at once, for its score (ReputationScorer).
     *
     * @return array<int, array{maintenance: ?float, popularity: float}>
     */
    public static function bulk(Connection $db): array
    {
        $where = "NOT m.core AND NOT m.fork_only AND (m.test_flag IS NULL OR m.test_flag = 'admin:real')";
        $now = new \DateTimeImmutable();
        $lasts = [];
        foreach ($db->fetchAllAssociative("SELECT m.editor_id, m.last_activity_at FROM module m WHERE m.editor_id IS NOT NULL AND $where AND COALESCE(m.lifecycle, '') NOT IN ('replaced', 'core', 'withdrawn', 'abandoned')") as $r) {
            $lasts[$r['editor_id']][] = null !== $r['last_activity_at'] ? new \DateTimeImmutable($r['last_activity_at']) : null;
        }
        $usage = $db->fetchAllKeyValue("SELECT m.editor_id, SUM(COALESCE(s.downloads, s.installs, 0)) FROM module_stat s JOIN module m ON m.id = s.module_id WHERE m.editor_id IS NOT NULL AND $where AND s.period >= ? GROUP BY 1", [$now->modify('first day of this month -12 months')->format('Y-m-d')]);
        $full = (int) \App\Account\AppSettings::value('editor_pop_full');
        $out = [];
        foreach ($db->fetchAllAssociative(<<<SQL
            SELECT m.editor_id,
                   COALESCE(SUM(CASE WHEN COALESCE(s.payload->>'fork', '') NOT IN ('1', 'true') THEN (s.payload->>'stars')::int END), 0) AS stars,
                   COALESCE(SUM(CASE WHEN COALESCE(s.payload->>'fork', '') NOT IN ('1', 'true') THEN (s.payload->>'downloads')::int END), 0) AS downloads,
                   COALESCE(SUM(CASE WHEN COALESCE(s.payload->>'fork', '') NOT IN ('1', 'true') THEN (s.payload->>'forks')::int END), 0) AS forks,
                   COUNT(s.id) FILTER (WHERE COALESCE(s.payload->>'fork', '') IN ('1', 'true')) AS copies
            FROM module m LEFT JOIN module_source s ON s.module_id = m.id AND s.type IN ('github', 'forge')
            WHERE m.editor_id IS NOT NULL AND $where GROUP BY m.editor_id
            SQL) as $r) {
            $id = (int) $r['editor_id'];
            $out[$id] = [
                'maintenance' => self::maintenance($lasts[$id] ?? [], $now)[0],
                'popularity' => self::popularity((int) $r['stars'], max((int) $r['forks'], (int) $r['copies']), (int) $r['downloads'] + (int) ($usage[$id] ?? 0), $full),
            ];
        }

        return $out;
    }
}

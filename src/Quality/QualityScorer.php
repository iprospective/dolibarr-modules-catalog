<?php

namespace App\Quality;

use App\Entity\Module;
use App\Entity\ModuleStat;
use App\Enum\SourceType;
use App\Repository\ReviewRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The quality score of a module (0-100), always with its explanation: each criterion says how many
 * points it gives and why. Built only from what is known — public signals (activity, declared
 * Dolibarr compatibility, stars, licence…), the reviews of the members, and the PRIVATE figures sent
 * by the editor (downloads / installs, never shown as such). A missing signal gives a neutral
 * value, and lowers the confidence instead of the score.
 */
class QualityScorer
{
    /** @var array<int, int>|null */
    private ?array $codeCompat = null;
    /** @var array<int, array<string, ?int>>|null */
    private ?array $audits = null;

    public const CRITERIA = [
        'entretien' => ['Entretien', 25],
        'compatibilite' => ['Compatibilité Dolibarr', 20],
        'popularite' => ['Popularité', 10],
        'collaboration' => ['Collaboration', 5],
        'pratiques' => ['Bonnes pratiques Dolibarr', 10],
        'avis' => ['Avis des membres', 15],
        'editeur' => ['Éditeur', 10],
        'transparence' => ['Transparence', 5],
    ];

    private ?int $currentMajor = null;

    public function __construct(
        private readonly ReviewRepository $reviews,
        private readonly EntityManagerInterface $em,
        private readonly Connection $db,
    ) {
    }

    /**
     * @return array{total: int, confidence: string, known: int,
     *               criteria: list<array{key: string, label: string, points: float, max: int, why: string, known: bool}>}
     */
    public function score(Module $module, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $criteria = [
            $this->maintenance($module, $now),
            $this->compatibility($module),
            $this->popularity($module, $now),
            $this->collaboration($module),
            $this->practices($module),
            $this->memberReviews($module),
            $this->editor($module),
            $this->transparency($module),
        ];
        $known = \count(array_filter($criteria, static fn ($c) => $c['known']));

        return [
            'total' => self::sum(array_column($criteria, 'raw', 'key')), // the same sum as ScoreRecalculator (RM3975)
            'known' => $known,
            'confidence' => $known >= 5 ? 'bonne' : ($known >= 3 ? 'moyenne' : 'faible'),
            'criteria' => $criteria,
        ];
    }

    /** Recomputes and stores the score and the rating of a module (after a review, a collection…). */
    public function refresh(Module $module): int
    {
        return $this->refreshDetailed($module)['total'];
    }

    /** refresh(), returning the whole explanation of the score. */
    public function refreshDetailed(Module $module): array
    {
        $summary = $this->reviews->summary($module);
        $module->setRating(null === $summary['avg'] ? null : round($summary['avg'], 2), $summary['n']);
        $score = $this->score($module);
        $module->setQualityScore($score['total']);
        $supported = $this->supported($module);
        $module->setCompatibility($this->declaredMin($module), $supported['major'] ?? null, $supported['source'] ?? null);

        return $score;
    }

    /**
     * The weight of each criterion (administration › Configuration › Qualité), brought back to 100 in
     * total; the default weights are CRITERIA.
     *
     * @return array<string, float>
     */
    public static function weights(): array
    {
        $w = [];
        foreach (self::CRITERIA as $key => [, $default]) {
            $w[$key] = max(0.0, (float) \App\Account\AppSettings::value('weight_'.$key));
        }
        $sum = array_sum($w);

        return $sum > 0 ? array_map(static fn ($v) => $v * 100 / $sum, $w) : array_map(static fn ($c) => (float) $c[1], self::CRITERIA);
    }

    /**
     * The total of stored elements (RM3975) with the weights of the configuration.
     *
     * @param array<string, float> $raw criterion => points on its default scale
     */
    public static function sum(array $raw): int
    {
        $w = self::weights();
        $total = 0.0;
        foreach (self::CRITERIA as $key => [, $default]) {
            $total += $default > 0 ? ($raw[$key] ?? 0) * $w[$key] / $default : 0;
        }

        return (int) round($total);
    }

    /** $points on the default scale of the criterion (CRITERIA), brought to its configured weight. */
    private function item(string $key, float $points, string $why, bool $known = true): array
    {
        [$label, $default] = self::CRITERIA[$key];
        $max = self::weights()[$key];
        $raw = max(0, min($default, $points));
        $points = $raw * ($default > 0 ? $max / $default : 0);

        // raw: on the default scale, what is stored (RM3975) — the weights apply at the sum
        return ['key' => $key, 'label' => $label, 'points' => round($points, 1), 'max' => (int) round($max), 'why' => $why, 'known' => $known, 'raw' => round($raw, 3)];
    }

    /**
     * Last sign of life of a module: a release, a push on its own repository (not a fork), a store
     * update. archived = every own repository is archived.
     *
     * @return array{last: ?\DateTimeImmutable, archived: bool, repos: int}
     */
    public function lastActivity(Module $module, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $dates = [];
        foreach ($module->getReleases() as $r) {
            if (null !== $r->getReleasedAt() && $r->getReleasedAt() <= $now) {
                $dates[] = $r->getReleasedAt();
            }
        }
        $repos = 0;
        $archived = 0;
        foreach ($module->getSources() as $s) {
            $p = $s->getPayload();
            if (\in_array($s->getType(), [SourceType::Github, SourceType::Forge], true) && !$s->isFork()) {
                ++$repos;
                $archived += empty($p['archived']) ? 0 : 1;
                if (\is_string($p['pushed_at'] ?? null) && false !== ($d = date_create_immutable($p['pushed_at'])) && $d <= $now) {
                    $dates[] = $d;
                }
            }
            if (\is_string($p['releasedAt'] ?? null) && false !== ($d = date_create_immutable($p['releasedAt'])) && $d <= $now) {
                $dates[] = $d;
            }
        }

        return ['last' => [] === $dates ? null : max($dates), 'archived' => $repos > 0 && $archived === $repos, 'repos' => $repos];
    }

    /** Last sign of life: a release, a push on its repository, a store update. */
    private function maintenance(Module $module, \DateTimeImmutable $now): array
    {
        $life = $this->lastActivity($module, $now);
        if (\in_array($module->getLifecycle(), Activity::GOOD_ENDS, true)) {
            $by = $module->getReplacedBy();

            return $this->item('entretien', 0, Activity::CORE === $module->getLifecycle()
                ? 'intégré au cœur de Dolibarr : utilisez la fonction standard'
                : 'remplacé'.(null !== $by ? ' par '.$by->getName() : '').' : préférez son successeur');
        }
        if ($life['archived']) {
            return $this->item('entretien', 0, 'dépôt archivé : plus maintenu');
        }
        if (null === $life['last']) {
            return $this->item('entretien', 8, 'aucune date connue (ni sortie, ni activité du dépôt)', false);
        }
        $last = $life['last'];
        $months = Activity::months($last, $now);
        $points = match (true) {
            $months < 6 => 25,
            $months < 12 => 20,
            $months < 24 => 12,
            $months < 48 => 5,
            default => 0,
        };

        return $this->item('entretien', $points, sprintf('dernière activité : %s (%s)', $last->format('Y-m-d'), $months < 1 ? 'ce mois-ci' : 'il y a '.self::age($months)));
    }

    /** The most recent major version of Dolibarr a module declares it supports (null = not declared). */
    public function bestSupported(Module $module): ?int
    {
        return $this->supported($module)['major'] ?? null;
    }

    /**
     * The most recent version of Dolibarr the module is known to support, and where it comes from:
     * a declared maximum; else the best of the declared minimum + 2, the branches of its repository,
     * its README and changelog (RM3974); failing those, its recent activity.
     *
     * @return array{major: int, source: string}|null
     */
    public function supported(Module $module): ?array
    {
        $current = $this->currentMajor();
        $best = null;
        $consider = static function (?array $c) use (&$best): void {
            if (null !== $c && (null === $best || $c['major'] > $best['major'])) {
                $best = $c;
            }
        };
        $minimum = null;
        foreach ($module->getReleases() as $r) {
            $max = self::major($r->getDolibarrMax());
            $min = self::major($r->getDolibarrMin());
            if (null !== $max && null !== $min && $max < $min) {
                continue; // « min 24, max 6 »: neither is to be trusted
            }
            $consider(null !== $max ? ['major' => $max, 'source' => 'déclaré'] : null);
            // a minimum counts for a presumption only when that version declares no maximum
            $minimum = null === $max && null !== $min ? max($minimum ?? 0, $min) : $minimum;
        }
        // each source of its own (RM4024): a repository that requires Dolibarr N runs on N
        foreach ($module->getSources() as $s) {
            if ($s->isFork() || null === ($c = Compatibility::ofSource($s->getPayload())) || null === $c['major']) {
                continue;
            }
            if ('max' === $c['how']) {
                $consider(['major' => $c['major'], 'source' => 'déclaré par '.$s->getLabel()]);
            } else {
                $minimum = max($minimum ?? 0, $c['major']);
            }
        }
        $docs = $module->getDocs() ?? [];
        $consider(Compatibility::fromBranches($docs['version_branches'] ?? [], $current));
        $consider(Compatibility::fromText($module->getReadme(), 'README', $current));
        $consider(Compatibility::fromText($module->getChangelog(), 'changelog', $current));
        // presumptions only without a real clue beyond the minimum (RM3987): a branch « 20.0 » says more
        // than « minimum 19, + 2 » ; a README that only repeats the minimum (« Dolibarr >= 11 ») does not
        if (null !== $minimum && (null === $best || $best['major'] <= $minimum)) {
            $best = ['major' => min($current, $minimum + 2), 'source' => sprintf('minimum déclaré %d, + 2 versions', $minimum)];
        }
        $last = $module->getLastActivityAt();
        // a declared minimum is sure in itself, and the floor of what the module supports
        if (null !== $minimum && (null === $best || $best['major'] < $minimum)) {
            $best = ['major' => $minimum, 'source' => sprintf('minimum déclaré %d', $minimum)];
        }
        $weak = null === $best || str_starts_with($best['source'], 'minimum déclaré');
        if ($weak && null !== $last && Activity::months($last, new \DateTimeImmutable()) < 12 && (null === $best || $best['major'] < $current - 2)) {
            $best = ['major' => $current - 2, 'source' => sprintf('présumé : activité récente (%s)', $last->format('m/Y'))];
        }
        // what its code shows (RM4122): it replaces a presumption, and lowers a declaration it proves wrong
        // (something the module uses is gone from the core); it never raises what the author declared
        $code = null !== $module->getId() ? ($this->codeCompat()[$module->getId()] ?? null) : null;
        if (null !== $code) {
            $codeMax = min($current, $code);
            $presumed = null === $best || str_starts_with($best['source'], 'présumé') || str_starts_with($best['source'], 'minimum déclaré');
            if ($presumed) {
                $best = ['major' => $codeMax, 'source' => 'calculé depuis son code'];
            } elseif (null !== $best && $codeMax < $best['major']) {
                $best = ['major' => $codeMax, 'source' => sprintf('calculé depuis son code (déclaré %d, mais ce qu\'il utilise a quitté le cœur)', $best['major'])];
            }
        }

        return $best;
    }

    /** @return array<int, array<string, ?int>> module id => scores of the audit of its code by family (RM4123) */
    private function audits(): array
    {
        return $this->audits ??= array_map(static fn ($j) => json_decode((string) $j, true) ?: [], $this->db->fetchAllKeyValue('SELECT module_id, scores FROM module_code_audit'));
    }

    /** @return array<int, int> module id => the last major version its code can run on (RM4122) */
    private function codeCompat(): array
    {
        return $this->codeCompat ??= array_map('intval', $this->db->fetchAllKeyValue('SELECT module_id, max_major FROM module_core_compat WHERE max_major IS NOT NULL'));
    }

    /**
     * The most recent Dolibarr a fork of the module supports (RM4024), when it goes further than the
     * module itself: shown, not counted (a fork is the work of other people).
     *
     * @return array{major: int, source: string, updated: ?\DateTimeImmutable}|null
     */
    public function forkSupport(Module $module): ?array
    {
        $own = $this->supported($module)['major'] ?? 0;
        $best = null;
        foreach ($module->getSources() as $s) {
            if ($s->isFork() && null !== ($c = Compatibility::ofSource($s->getPayload())) && null !== $c['major'] && $c['major'] > $own && (null === $best || $c['major'] > $best['major'])) {
                $best = ['major' => $c['major'], 'source' => $s->getLabel(), 'updated' => Compatibility::sourceUpdatedAt($s->getPayload())];
            }
        }

        return $best;
    }

    /** The most recent Dolibarr version the module declares it supports, against the current one. */
    private function compatibility(Module $module): array
    {
        $current = $this->currentMajor();
        $supported = $this->supported($module);
        if (null === $supported) {
            return $this->item('compatibilite', 8, 'compatibilité non déclarée', false);
        }
        [$best, $source] = [$supported['major'], $supported['source']];
        $gap = $current - $best;
        // on 20: minus compat_points_per_version (4 by default) per version behind the last stable one
        $points = max(0, 20 - max(0, $gap) * (float) \App\Account\AppSettings::value('compat_points_per_version'));
        $from = 'déclaré' === $source ? '' : ' ('.$source.')';
        $fork = $gap > 0 ? $this->forkSupport($module) : null;
        $forkSays = null !== $fork ? sprintf(' ; un fork va jusqu\'à Dolibarr %d (%s)', $fork['major'], $fork['source']) : '';

        return $this->item('compatibilite', $points, ($gap <= 0 ? sprintf('compatible avec Dolibarr %d%s (version actuelle : %d)', $best, $from, $current) : sprintf('jusqu\'à Dolibarr %d%s, la version actuelle est %d', $best, $from, $current)).$forkSays);
    }

    /** Stars of its own repositories, copies and forks, and the private figures of the editor. */
    private function popularity(Module $module, \DateTimeImmutable $now): array
    {
        $stars = $downloads = 0;
        foreach ($module->getSources() as $s) {
            if (\in_array($s->getType(), [SourceType::Github, SourceType::Forge], true) && !$s->isFork()) {
                $stars += (int) ($s->getPayload()['stars'] ?? 0);
                // public downloads (RM4009): files of the GitHub releases, SourceForge
                $downloads += (int) ($s->getPayload()['downloads'] ?? 0);
            }
        }
        $repos = $module->getRepositoryCount();
        $usage = $this->usage12($module, $now);
        $byStars = 5 * log10(1 + $stars);
        $byUsage = null !== $usage ? 4 * log10(1 + $usage) : 0;
        $byDownloads = 4 * log10(1 + $downloads);
        $points = max($byStars, $byUsage, $byDownloads) + min(3, max(0, $repos - 1));
        $why = [];
        if ($stars > 0) {
            $why[] = $stars.' étoile(s)';
        }
        if ($downloads > 0) {
            $why[] = $downloads.' téléchargement(s) publics (fichiers des versions)';
        }
        if ($repos > 1) {
            $why[] = $repos.' dépôts (copies, forks)';
        }
        if (null !== $usage) {
            $why[] = 'chiffres d\'usage transmis par l\'éditeur (privés)';
        }
        $known = $stars > 0 || $repos > 0 || null !== $usage || $downloads > 0;

        return $this->item('popularite', $known ? $points : 5, [] === $why ? 'aucun signal public (module vendu sur une boutique : pas d\'étoiles ni de téléchargements publiés)' : implode(', ', $why), $known);
    }

    /**
     * How many people committed in it, forks included (RM4009: a collaborative module or the work of one
     * person): 1 → 0, 2 → 1.7, 4 → 3.3, 8 and more → 5. Unknown without its git history.
     */
    private function collaboration(Module $module): array
    {
        $n = (int) $this->db->fetchOne('SELECT COUNT(DISTINCT COALESCE(p.owner_id, p.id)) FROM module_contribution c JOIN person p ON p.id = c.person_id WHERE c.module_id = ?', [$module->getId()]);
        if (0 === $n) {
            return $this->item('collaboration', 2, 'historique des commits inconnu', false);
        }
        $full = max(2, (int) \App\Account\AppSettings::value('collab_full'));

        return $this->item('collaboration', 5 * min(1.0, log($n) / log($full)), 1 === $n ? 'une seule personne a commité' : sprintf('%d personnes ont commité (forks compris)', $n));
    }

    /**
     * The good practices of Dolibarr checked in its code (RM3986: App\Analysis\CodeRules), their score out
     * of 100 brought to the criterion. Neutral when its code is not known (sold only, no public repository).
     */
    private function practices(Module $module): array
    {
        // the audit of its whole code (RM4123, RM4135): security counts double, package and upkeep half
        $audit = null !== $module->getId() ? ($this->audits()[$module->getId()] ?? null) : null;
        if (null !== $audit) {
            $weights = ['sécurité' => 2, 'robustesse' => 1, 'compatibilité PHP' => 1, 'paquet' => 0.5, 'entretien' => 0.5];
            $parts = array_filter(array_map(static fn ($f, $w) => [$audit[$f] ?? null, $w, $f], array_keys($weights), $weights), static fn ($p) => null !== $p[0]);
            if ([] !== $parts) {
                $score = array_sum(array_map(static fn ($p) => $p[0] * $p[1], $parts)) / array_sum(array_column($parts, 1));

                return $this->item('pratiques', $score / 10, 'audit du code : '.implode(', ', array_map(static fn ($p) => $p[2].' '.$p[0].'/100', $parts)));
            }
        }
        $score = $module->getCodeAnalysis()['score'] ?? null;
        if (null === $score) {
            return $this->item('pratiques', 5, 'code non analysé (pas de dépôt public lu)', false);
        }

        return $this->item('pratiques', $score / 10, sprintf('%d/100 aux contrôles du code', $score));
    }

    /** Bayesian average: few reviews weigh little, an average of 5 out of one review is not a 5. */
    private function memberReviews(Module $module): array
    {
        $s = $this->reviews->summary($module);
        if (0 === $s['n']) {
            return $this->item('avis', 0.48 * self::CRITERIA['avis'][1], 'pas encore d\'avis', false);
        }
        $bayes = (3 * 3 + $s['avg'] * $s['n']) / (3 + $s['n']);

        return $this->item('avis', ($bayes - 1) / 4 * self::CRITERIA['avis'][1], sprintf('%s/5 sur %d avis', number_format($s['avg'], 1, ',', ''), $s['n']));
    }

    private function editor(Module $module): array
    {
        $editor = $module->getEditor();
        if (null === $editor) {
            return $this->item('editeur', 4, 'éditeur non identifié', false);
        }
        $s = $this->reviews->summary($editor);
        if (0 === $s['n']) {
            return $editor->isPreferredPartner()
                ? $this->item('editeur', 7, sprintf('%s est partenaire privilégié de Dolibarr (pas encore d\'avis)', $editor->getName()))
                : $this->item('editeur', 5, sprintf('pas encore d\'avis sur %s', $editor->getName()), false);
        }
        $bayes = (3 * 3 + $s['avg'] * $s['n']) / (3 + $s['n']);

        return $this->item('editeur', ($bayes - 1) / 4 * 10, sprintf('%s : %s/5 sur %d avis', $editor->getName(), number_format($s['avg'], 1, ',', ''), $s['n']));
    }

    private function transparency(Module $module): array
    {
        $points = 0;
        $why = [];
        if (null !== $module->getLicense() && '' !== $module->getLicense()) {
            $points += 2;
            $why[] = 'licence '.$module->getLicense();
        }
        foreach ($module->getSources() as $s) {
            if (\in_array($s->getType(), [SourceType::Github, SourceType::Forge], true) && !$s->isFork()) {
                $points += 2;
                $why[] = 'code public';
                break;
            }
        }
        if (mb_strlen(trim(strip_tags((string) $module->getDescription()))) >= 80) {
            ++$points;
            $why[] = 'description détaillée';
        }

        return $this->item('transparence', $points, [] === $why ? 'ni licence, ni code public, ni description détaillée' : implode(', ', $why));
    }

    /** Downloads (else installs) of the last 12 months, sent by the editor; null = none sent. */
    public function usage12(Module $module, ?\DateTimeImmutable $now = null): ?int
    {
        $since = ($now ?? new \DateTimeImmutable())->modify('first day of this month')->modify('-12 months')->setTime(0, 0);
        $stats = $this->em->createQuery('SELECT s FROM '.ModuleStat::class.' s WHERE s.module = :m AND s.period >= :since')
            ->setParameter('m', $module)->setParameter('since', $since)->getResult();
        if ([] === $stats) {
            return null;
        }

        return array_sum(array_map(static fn (ModuleStat $s) => $s->getDownloads() ?? $s->getInstalls() ?? 0, $stats));
    }

    /** "100 à 1 000" — the only public form of the editor figures, when the editor chose it. */
    public static function range(?int $n): ?string
    {
        return match (true) {
            null === $n => null,
            $n < 10 => 'moins de 10',
            $n < 100 => '10 à 100',
            $n < 1000 => '100 à 1 000',
            $n < 10000 => '1 000 à 10 000',
            default => 'plus de 10 000',
        };
    }

    /**
     * The current stable major version of Dolibarr: the core catalogued, or the highest version that
     * at least 20 module releases declare (as minimum or maximum) — a couple of modules already
     * targeting the version in development do not make it current.
     */
    public function currentMajor(): int
    {
        return $this->currentMajor ??= max(
            (int) $this->db->fetchOne("SELECT MAX(CAST(SPLIT_PART(r.version, '.', 1) AS INTEGER)) FROM module_release r JOIN module m ON m.id = r.module_id WHERE m.core AND r.version ~ '^[0-9]+\\.'"),
            (int) $this->db->fetchOne(<<<'SQL'
                SELECT MAX(mj) FROM (
                  SELECT mj FROM (
                    SELECT CAST(SPLIT_PART(v, '.', 1) AS INTEGER) AS mj FROM (
                      SELECT dolibarr_min AS v FROM module_release UNION ALL SELECT dolibarr_max FROM module_release
                    ) x WHERE v ~ '^[0-9]{1,2}(\.|$)'
                  ) y GROUP BY mj HAVING COUNT(*) >= 20
                ) z
                SQL),
        );
    }

    /** « 20.0 », « 20 », « V20 » (Dolistore) → 20. */
    public static function major(?string $v): ?int
    {
        return null !== $v && preg_match('/^\s*v?(\d+)/i', $v, $m) && (int) $m[1] < 100 ? (int) $m[1] : null;
    }

    /** The minimum declared by the most recent version that declares one (RM3982), else by its own sources. */
    private function declaredMin(Module $module): ?int
    {
        $best = null;
        foreach ($module->getReleases() as $r) {
            $min = self::major($r->getDolibarrMin());
            $max = self::major($r->getDolibarrMax());
            if (null !== $min && null !== $max && $max < $min) {
                continue; // incoherent: neither is to be trusted
            }
            if (null !== $min && (null === $best || version_compare($r->getVersion(), $best[0], '>'))) {
                $best = [$r->getVersion(), $min];
            }
        }

        if (null !== $best) {
            return $best[1];
        }
        // no version that says it reliably: what its own sources require (the highest minimum, RM4064)
        $min = null;
        foreach ($module->getSources() as $s) {
            $c = $s->isFork() ? null : Compatibility::ofSource($s->getPayload());
            if (null !== $c && null !== $c['major'] && null !== ($m = $c['min'])) {
                $min = max($min ?? 0, $m);
            }
        }

        return $min;
    }

    private static function age(float $months): string
    {
        return $months < 24 ? sprintf('%d mois', (int) round($months)) : sprintf('%d ans', (int) floor($months / 12));
    }
}

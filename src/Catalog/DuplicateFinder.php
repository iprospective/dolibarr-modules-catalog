<?php

namespace App\Catalog;

use App\Editor\EditorNames;
use App\Entity\DuplicateDecision;
use App\Entity\Module;
use App\Repository\ModuleRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Finds the same module catalogued twice. Used by app:catalog:dedupe (merges the SURE cases) and
 * by the admin page (a human decides the others). A wrong merge hides a module: false positives
 * are worse than leftovers, so "sure" always means the same editor.
 *
 * Sure merges:
 *  - a store listing cited by a descriptor (url_last_version, editor url…);
 *  - a store listing whose full title, or title cut at its first separator ("DoliCRM Pro – The
 *    most complete CRM…"), names one module known by its code only, by the same editor;
 *  - store listings with the same full title (version numbers removed) by the same editor (one
 *    Dolistore listing per Dolibarr version, the same product on two stores).
 * Candidates (never merged automatically): the same names with another or an unknown editor,
 * several matching modules, and, by the same editor, close names or close descriptions
 * ("PropagaDoc" / "PropagateDocument", "Quick entry of salaries" / "MultiSalaryInput").
 * A pair a human declared distinct is never proposed again.
 */
final class DuplicateFinder
{
    /** words too common in module names to tell two modules apart */
    private const GENERIC_STEMS = ['dolib', 'modul', 'manag', 'gesti', 'advan', 'simpl', 'conne', 'integ', 'exten', 'custo', 'plugi', 'addon', 'tools', 'basic', 'premi', 'light', 'multi'];

    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @return array{merges: list<array{from: Module, into: Module, reason: string}>,
     *               candidates: list<array{a: Module, b: Module, reason: string, score: float}>}
     */
    public function find(): array
    {
        $decided = [];
        foreach ($this->em->getRepository(DuplicateDecision::class)->findAll() as $d) {
            $decided[$d->getKeyA().'|'.$d->getKeyB()] = $d->getVerdict();
        }
        $isDistinct = static fn (Module $a, Module $b) => DuplicateDecision::DISTINCT === ($decided[DuplicateDecision::pairKey($a->getModuleKey(), $b->getModuleKey())] ?? null);

        $all = $this->modules->findBy(['core' => false]);
        $store = array_values(array_filter($all, static fn (Module $m) => $m->isStoreOnly()));
        $described = array_values(array_filter($all, static fn (Module $m) => !$m->isStoreOnly()));

        $byName = [];
        foreach ($described as $m) {
            foreach (array_unique([ModuleCatalogUpdater::normalizeName($m->getName()), $m->getModuleKey()]) as $k) {
                if (strlen($k) >= 4) {
                    $byName[$k][spl_object_id($m)] = $m;
                }
            }
        }
        $cited = [];
        foreach ($described as $m) {
            $text = implode(' ', array_filter([$m->getUrl(), $m->getEditorUrl(), ...array_map(static fn ($s) => $s->getPayload()['urlLastVersion'] ?? null, $m->getSources()->toArray())]));
            if (preg_match_all('#dolistore\.com/\S*?(?:[?&]id(?:_product)?=|/)(\d{2,6})\b#i', $text, $mm)) {
                foreach ($mm[1] as $id) {
                    $cited['dolistore-'.$id][spl_object_id($m)] = $m;
                }
            }
        }

        $merges = [];
        $candidates = [];
        $proposed = [];
        $taken = [];
        $propose = function (Module $a, Module $b, string $reason, float $score) use (&$candidates, &$proposed, $isDistinct): void {
            $key = DuplicateDecision::pairKey($a->getModuleKey(), $b->getModuleKey());
            if ($a === $b || isset($proposed[$key]) || $isDistinct($a, $b)) {
                return;
            }
            $proposed[$key] = true;
            $candidates[] = ['a' => $a, 'b' => $b, 'reason' => $reason, 'score' => $score];
        };

        // 1. store listing → module known by its code
        foreach ($store as $s) {
            if (isset($cited[$s->getModuleKey()]) && 1 === count($cited[$s->getModuleKey()])) {
                $into = reset($cited[$s->getModuleKey()]);
                if (!$isDistinct($s, $into)) {
                    $merges[] = ['from' => $s, 'into' => $into, 'reason' => 'le descripteur cite la fiche'];
                    $taken[spl_object_id($s)] = true;
                    continue;
                }
            }
            $full = ModuleCatalogUpdater::normalizeName($s->getName());
            $prefix = ModuleCatalogUpdater::normalizeName(self::titlePrefix($s->getName()));
            foreach ([[$full, 'titre identique'], [$prefix, 'début du titre']] as [$key, $how]) {
                if (strlen($key) < 4 || !isset($byName[$key])) {
                    continue;
                }
                $found = $byName[$key];
                if (count($found) > 1) {
                    foreach ($found as $m) {
                        $propose($s, $m, $how.' : plusieurs modules possibles', 0.6);
                    }
                    break;
                }
                $into = reset($found);
                $same = self::sameEditor($s, $into);
                if (true === $same && !$isDistinct($s, $into)) {
                    $merges[] = ['from' => $s, 'into' => $into, 'reason' => $how.', même éditeur'];
                    $taken[spl_object_id($s)] = true;
                } else {
                    $propose($s, $into, $how.(false === $same ? ', éditeur différent' : ', éditeur inconnu'), false === $same ? 0.5 : 0.7);
                }
                break;
            }
        }

        // 2. several store listings of the same module (versions, two stores)
        $groups = [];
        foreach ($store as $s) {
            if (!isset($taken[spl_object_id($s)]) && strlen($k = ModuleCatalogUpdater::normalizeName($s->getName())) >= 4) {
                $groups[$k][] = $s;
            }
        }
        foreach ($groups as $list) {
            if (count($list) < 2) {
                continue;
            }
            $byEditor = [];
            foreach ($list as $s) {
                $byEditor[EditorNames::key($s->getEditorName()) ?? ('?'.spl_object_id($s))][] = $s;
            }
            foreach ($byEditor as $editorKey => $same) {
                if (count($same) < 2 || str_starts_with((string) $editorKey, '?')) {
                    continue;
                }
                usort($same, static fn (Module $a, Module $b) => self::listingId($a) <=> self::listingId($b));
                $into = array_shift($same);
                foreach ($same as $s) {
                    if ($isDistinct($s, $into)) {
                        continue;
                    }
                    $merges[] = ['from' => $s, 'into' => $into, 'reason' => 'même titre, même éditeur (autre version ou autre boutique)'];
                    $taken[spl_object_id($s)] = true;
                }
            }
            $heads = array_map(static fn (array $l) => $l[0], array_values($byEditor));
            for ($i = 1; $i < count($heads); ++$i) {
                $propose($heads[0], $heads[$i], 'même titre, éditeurs différents', 0.3);
            }
        }

        // 3. same editor, close names or close descriptions: candidates only
        $similarity = $this->similarityScores();
        $byEditor = [];
        foreach ($all as $m) {
            if (!isset($taken[spl_object_id($m)]) && null !== $e = self::editorGroup($m)) {
                $byEditor[$e][] = $m;
            }
        }
        foreach ($byEditor as $list) {
            $n = count($list);
            if ($n < 2 || $n > 400) {
                continue;
            }
            $brands = self::brandPrefixes(array_map(static fn (Module $m) => $m->getName(), $list));
            for ($i = 0; $i < $n; ++$i) {
                for ($j = $i + 1; $j < $n; ++$j) {
                    [$a, $b] = [$list[$i], $list[$j]];
                    if (!$a->isStoreOnly() && !$b->isStoreOnly()) {
                        continue; // two modules with their own code are two modules
                    }
                    $name = self::nameCloseness($a->getName(), $b->getName(), $brands);
                    $text = $similarity[min($a->getId(), $b->getId()).'-'.max($a->getId(), $b->getId())] ?? 0.0;
                    // a name alone must be very close; otherwise names AND descriptions must agree
                    if ($name >= 0.75 || $text >= 0.6 || ($name >= 0.4 && $text >= 0.25)) {
                        $propose($a, $b, sprintf('même éditeur, %s', $name >= $text ? 'noms proches' : 'descriptions proches'), round(max($name, $text) * 0.9, 2));
                    }
                }
            }
        }

        usort($candidates, static fn ($x, $y) => $y['score'] <=> $x['score'] ?: strcmp($x['a']->getName(), $y['a']->getName()));

        return ['merges' => $merges, 'candidates' => $candidates];
    }

    /** "DoliCRM Pro – The Most Complete CRM for Dolibarr" → "DoliCRM Pro" */
    public static function titlePrefix(string $title): string
    {
        return trim((string) preg_split('/\s+[–—\-|:]\s+|\s*[(:|–—]\s*/u', $title, 2)[0]);
    }

    /** Same editor? null when it cannot be told (one side unknown). */
    public static function sameEditor(Module $a, Module $b): ?bool
    {
        if (null !== $a->getEditor() && $a->getEditor() === $b->getEditor()) {
            return true;
        }
        $ka = EditorNames::key($a->getEditorName());
        $kb = EditorNames::key($b->getEditorName());
        if (null === $ka || null === $kb) {
            return null;
        }
        if ($ka === $kb) {
            return true;
        }
        $wa = self::editorWords((string) $a->getEditorName());
        $wb = self::editorWords((string) $b->getEditorName());
        if ([] === $wa || [] === $wb) {
            return false;
        }
        [$small, $large] = count($wa) <= count($wb) ? [$wa, $wb] : [$wb, $wa];

        return [] === array_diff($small, $large) && max(array_map('strlen', $small)) >= 4;
    }

    /** @return list<string> significant words of an editor name, legal forms and stop words removed */
    public static function editorWords(string $name): array
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower(strip_tags($name))) ?: '';
        $ascii = (string) preg_replace('/\b([a-z])\.(?=[a-z]\.)|(?<=\b[a-z])\.(?=\s|$)/', '$1', $ascii);
        $words = preg_split('/[^a-z0-9]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $noise = ['sl', 'sas', 'sasu', 'sarl', 'eurl', 'sa', 'scop', 'sci', 'inc', 'ltd', 'llc', 'gmbh', 'ag', 'bv', 'srl', 'spa', 'sro', 'oy', 'ab',
            'association', 'asso', 'the', 'and', 'et', 'de', 'des', 'du', 'la', 'le', 'les', 'by', 'team', 'company', 'co'];

        return array_values(array_unique(array_diff($words, $noise)));
    }

    /**
     * 0..1: shared word stems ("salaries" / "MultiSalaryInput" share "salar") or a long common
     * beginning ("PropagaDoc" / "PropagateDocument").
     */
    /**
     * Beginnings shared by at least 3 module names of one editor are a brand ("Dolicraft…",
     * "Ultimate…", "InfraS…"), not a sign that two modules are the same.
     *
     * @param list<string> $names
     *
     * @return list<string> normalized prefixes, longest first
     */
    public static function brandPrefixes(array $names): array
    {
        $count = [];
        foreach (array_unique(array_map(static fn ($n) => ModuleCatalogUpdater::normalizeName(self::titlePrefix($n)), $names)) as $n) {
            for ($len = 4; $len <= min(14, strlen($n) - 1); ++$len) {
                $count[substr($n, 0, $len)] = ($count[substr($n, 0, $len)] ?? 0) + 1;
            }
        }
        $brands = array_keys(array_filter($count, static fn ($c) => $c >= 3));
        usort($brands, static fn ($x, $y) => strlen($y) <=> strlen($x));

        return $brands;
    }

    /** @param list<string> $brands normalized prefixes to ignore (brandPrefixes) */
    public static function nameCloseness(string $a, string $b, array $brands = []): float
    {
        $stripBrand = static function (string $normalized) use ($brands): string {
            foreach ($brands as $brand) {
                if (str_starts_with($normalized, $brand)) {
                    return substr($normalized, strlen($brand));
                }
            }

            return $normalized;
        };
        $stems = static function (string $name) use ($brands): array {
            $name = (string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', self::titlePrefix($name));
            $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower($name)) ?: '';
            $words = preg_split('/[^a-z]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            $stems = array_map(static fn ($w) => substr($w, 0, 5), array_filter($words, static fn ($w) => strlen($w) >= 4));
            // the brand is not a shared meaning either
            $stems = array_filter($stems, static fn ($st) => [] === array_filter($brands, static fn ($b) => str_starts_with($b, $st) || str_starts_with($st, substr($b, 0, 5))));

            return array_values(array_unique(array_diff($stems, self::GENERIC_STEMS)));
        };
        $sa = $stems($a);
        $sb = $stems($b);
        $jaccard = [] === $sa || [] === $sb ? 0.0 : count(array_intersect($sa, $sb)) / count(array_unique([...$sa, ...$sb]));
        // a stem shared by both short names counts for at least 0.25
        if ($jaccard > 0 && $jaccard < 0.25) {
            $jaccard = 0.25;
        }
        $na = $stripBrand(ModuleCatalogUpdater::normalizeName(self::titlePrefix($a)));
        $nb = $stripBrand(ModuleCatalogUpdater::normalizeName(self::titlePrefix($b)));
        $common = 0;
        for ($i = 0, $max = min(strlen($na), strlen($nb)); $i < $max && $na[$i] === $nb[$i]; ++$i) {
            ++$common;
        }
        $prefix = $common >= 6 ? $common / max(1, min(strlen($na), strlen($nb))) : 0.0;

        return round(max($jaccard, $prefix), 2);
    }

    public static function listingId(Module $m): int
    {
        return preg_match('/(\d+)$/', $m->getModuleKey(), $mm) ? (int) $mm[1] : PHP_INT_MAX;
    }

    /** @return array<string, float> "minId-maxId" => text similarity (app:compute:similarity) */
    private function similarityScores(): array
    {
        $out = [];
        foreach ($this->em->getConnection()->fetchAllNumeric('SELECT LEAST(module_id, similar_id), GREATEST(module_id, similar_id), MAX(COALESCE(text_score, score)) FROM module_similarity GROUP BY 1, 2') as [$a, $b, $score]) {
            $out[$a.'-'.$b] = (float) $score;
        }

        return $out;
    }

    /** Editor of a module for grouping: its editor entity, else the significant words of its name. */
    private static function editorGroup(Module $m): ?string
    {
        if (null !== $m->getEditor()) {
            return 'e'.$m->getEditor()->getId();
        }
        $words = self::editorWords((string) $m->getEditorName());

        return [] === $words ? null : 'w'.implode(' ', $words);
    }
}

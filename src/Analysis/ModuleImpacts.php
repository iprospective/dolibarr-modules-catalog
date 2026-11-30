<?php

namespace App\Analysis;

use App\Dolibarr\CoreElements;
use App\Entity\Module;
use App\Entity\ModuleImpact;
use Doctrine\DBAL\Connection;

/**
 * The « surface d'impact » of a module as shown (RM4008): the elements of the core it touches — by its
 * tabs, extrafields, menus, rights, tables, models, and by the contexts of its hooks and the triggers it
 * reacts to — and what it brings of its own.
 */
final class ModuleImpacts
{
    private const ZONES = ['card' => 'fiche', 'list' => 'liste', 'dao' => 'données', 'lines' => 'lignes', 'line' => 'lignes', 'index' => 'accueil'];

    public function __construct(private readonly Connection $db, private readonly CoreElements $elements)
    {
    }

    /**
     * @param list<array{method: string, contexts: list<array{name: string}>}> $hooks
     * @param list<array{code: string, action: ?string}>                     $triggers
     *
     * @return array{touched: array<string, array{label: string, kinds: array<string, list<array{name: string, evidence: ?string}>>}>, own: array<string, list<array{name: string, evidence: ?string, detail: ?array}>>}
     */
    public function of(Module $module, array $hooks = [], array $triggers = []): array
    {
        $touched = $own = [];
        foreach ($this->db->fetchAllAssociative('SELECT kind, name, element, detail::text AS detail, evidence FROM module_impact WHERE module_id = ? ORDER BY name', [$module->getId()]) as $r) {
            $item = ['name' => $r['name'], 'evidence' => $r['evidence'], 'detail' => null !== $r['detail'] ? json_decode($r['detail'], true) : null];
            if (null !== $r['element'] && 'setup' !== $r['element']) {
                $touched[$r['element']][ModuleImpact::KINDS[$r['kind']][0] ?? $r['kind']][] = $item;
            } else {
                $own[$r['kind']][] = $item;
            }
        }
        // by context: the hooks implemented there (in the tooltip); « declared »: the module declares the
        // context, its methods do not test it
        $contexts = [];
        foreach ($hooks as $h) {
            foreach ($h['contexts'] as $c) {
                if (null !== ($e = $this->elements->context($c['name']))) {
                    $contexts[$e][$c['name']]['methods'][] = $h['method'];
                    $contexts[$e][$c['name']]['declared'] = ($contexts[$e][$c['name']]['declared'] ?? true) && 'declared' === ($c['origin'] ?? null);
                }
            }
        }
        foreach ($contexts as $e => $list) {
            ksort($list);
            foreach ($list as $name => $c) {
                $zone = preg_match('/(card|list|dao|lines?|index)$/', strtolower($name), $z) ? ' ('.self::ZONES[$z[1]].')' : '';
                $touched[$e]['Hooks (contexte)'][] = ['name' => $name.$zone, 'evidence' => null, 'detail' => null,
                    'title' => implode(', ', $c['methods']).($c['declared'] ? ' — contexte déclaré par le module' : ''), 'muted' => $c['declared']];
            }
        }
        foreach ($triggers as $t) {
            if (null !== ($e = $this->elements->trigger($t['code']))) {
                $touched[$e]['Trigger'][] = ['name' => $t['code'], 'evidence' => null, 'detail' => null];
            }
        }
        $out = [];
        foreach ($touched as $element => $kinds) {
            $out[$element] = ['label' => $this->elements->label($element), 'kinds' => $kinds];
        }
        uasort($out, static fn ($a, $b) => array_sum(array_map('count', $b['kinds'])) <=> array_sum(array_map('count', $a['kinds'])) ?: strcmp($a['label'], $b['label']));
        // the core settings (MAIN_…) and dictionaries of the setup count with what it brings
        $ownSorted = [];
        foreach (array_keys(ModuleImpact::KINDS) as $kind) {
            isset($own[$kind]) && $ownSorted[$kind] = $own[$kind];
        }

        return ['touched' => $out, 'own' => $ownSorted];
    }
}

<?php

namespace App\Graph;

use Doctrine\DBAL\Connection;
use Symfony\Component\Process\Process;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The dependencies between the modules of the core of Dolibarr (RM4161), drawn by Graphviz (`dot`) as an
 * SVG put in the page — the way the graphs of the maths course project are: grouped by family, a node a
 * link to the module, its size the number of third-party modules that depend on it, « depends on »
 * as arrows, conflicts dashed. Rendered once per state of the data (cache), never from what a visitor
 * types: the labels are escaped for Graphviz.
 */
final class CoreGraph
{
    public const FAMILIES = ['base' => 'Base', 'crm' => 'Relation client', 'srm' => 'Fournisseurs', 'financial' => 'Finances', 'products' => 'Produits et stocks',
        'projects' => 'Projets', 'hr' => 'Ressources humaines', 'ecm' => 'Documents', 'portal' => 'Sites et portails', 'interface' => 'Interfaces', 'technic' => 'Technique'];
    private const COLORS = ['base' => '#e8eef7', 'crm' => '#e6f4ea', 'srm' => '#fff4e0', 'financial' => '#fdecea', 'products' => '#efe8f7', 'projects' => '#e0f4f4',
        'hr' => '#f7f0e0', 'ecm' => '#eeeeee', 'portal' => '#e8f0fe', 'interface' => '#f1f8e9', 'technic' => '#f5f5f5'];

    private ?array $currentData = null;

    public function __construct(private readonly Connection $db, private readonly UrlGeneratorInterface $urls, private readonly CacheInterface $cache)
    {
    }

    /**
     * The modules of the core and their links.
     *
     * @return array{nodes: array<string, array{key: string, name: string, family: string, dependents: int}>, edges: list<array{0: string, 1: string, 2: string}>}
     */
    public function data(): array
    {
        return $this->current();
    }

    /** @return array{nodes: array<string, array<string, mixed>>, edges: list<array>} the current data, read once */
    private function current(): array
    {
        if (null !== $this->currentData) {
            return $this->currentData;
        }
        $nodes = [];
        foreach ($this->db->fetchAllAssociative('SELECT module_key, name, family FROM module WHERE core') as $m) {
            $nodes[strtolower($m['module_key'])] = ['key' => $m['module_key'], 'name' => (string) $m['name'], 'family' => (string) ($m['family'] ?? 'technic'), 'dependents' => 0, 'link' => true];
        }
        // how many modules that are not of the core depend on each one
        foreach ($this->db->fetchAllKeyValue("SELECT lower(d.target_key), COUNT(DISTINCT d.module_id) FROM module_dependency d JOIN module m ON m.id = d.module_id AND NOT m.core WHERE d.type = 'depends' GROUP BY 1") as $k => $n) {
            isset($nodes[$k]) && $nodes[$k]['dependents'] = (int) $n;
        }
        $edges = [];
        foreach ($this->db->fetchAllAssociative('SELECT lower(m.module_key) AS src, lower(d.target_key) AS dst, d.type FROM module_dependency d JOIN module m ON m.id = d.module_id WHERE m.core') as $d) {
            if (!isset($nodes[$d['src']], $nodes[$d['dst']]) || $d['src'] === $d['dst']) {
                continue;
            }
            // « required by X » is « X depends on it »
            [$from, $to, $kind] = match ($d['type']) {
                'depends' => [$d['src'], $d['dst'], 'depends'],
                'requiredby' => [$d['dst'], $d['src'], 'depends'],
                'conflictwith' => [min($d['src'], $d['dst']), max($d['src'], $d['dst']), 'conflict'],
                default => [null, null, null],
            };
            null !== $from && $edges[$from.'>'.$to.'>'.$kind] = [$from, $to, $kind];
        }

        return $this->currentData = ['nodes' => $nodes, 'edges' => array_values($edges)];
    }

    /** @return array<string, array{name: string, family: ?string, depends: list<string>, conflicts: list<string>}> the modules of one version */
    private function rows(int $major): array
    {
        $out = [];
        foreach ($this->db->fetchAllAssociative('SELECT module_key, name, family, depends, conflicts FROM core_module_version WHERE major = ?', [$major]) as $r) {
            $out[$r['module_key']] = ['name' => (string) $r['name'], 'family' => $r['family'], 'depends' => json_decode((string) $r['depends'], true) ?: [], 'conflicts' => json_decode((string) $r['conflicts'], true) ?: []];
        }

        return $out;
    }

    private function previous(int $major): ?int
    {
        $before = array_values(array_filter($this->versions(), static fn ($v) => $v < $major));

        return [] === $before ? null : end($before);
    }

    /** @return list<array{0: string, 1: string, 2: string}> the arrows of the rows of one version */
    private static function edgesOf(array $rows): array
    {
        $edges = [];
        foreach ($rows as $k => $r) {
            foreach ($r['depends'] as $d) {
                $edges[$k.'>'.$d.'>depends'] = [$k, $d, 'depends'];
            }
            foreach ($r['conflicts'] as $c) {
                $edges[min($k, $c).'>'.max($k, $c).'>conflict'] = [min($k, $c), max($k, $c), 'conflict'];
            }
        }

        return array_values($edges);
    }

    /** @return list<int> the major versions indexed by app:core:modules-index (the last one is develop) */
    public function versions(): array
    {
        return array_map('intval', $this->db->fetchFirstColumn('SELECT DISTINCT major FROM core_module_version ORDER BY major'));
    }

    /**
     * The modules of the core and their links as one major version declares them (RM4204), what is new
     * since the previous indexed version marked.
     *
     * @return array{nodes: array<string, array{key: string, name: string, family: string, dependents: int, link: bool, new: bool}>, edges: list<array{0: string, 1: string, 2: string, 3: bool}>}
     */
    public function versionData(int $major): array
    {
        $current = $this->current();
        $known = array_fill_keys(array_keys($current['nodes']), true);
        $rows = $this->rows($major);
        $before = $this->rows($this->previous($major) ?? -1);
        $edgesBefore = [] === $before ? [] : array_fill_keys(array_map(static fn ($e) => implode('>', $e), self::edgesOf($before)), true);
        $nodes = [];
        foreach ($rows as $k => $r) {
            $nodes[$k] = ['key' => $k, 'name' => $r['name'], 'family' => (string) ($r['family'] ?? 'technic'), 'dependents' => $current['nodes'][$k]['dependents'] ?? 0,
                'link' => isset($known[$k]), 'new' => [] !== $before && !isset($before[$k])];
        }
        $edges = array_map(static fn ($e) => [...$e, [] !== $before && !isset($edgesBefore[implode('>', $e)])], self::edgesOf($rows));

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    /**
     * What changed in a version since the previous indexed one: modules added and removed, dependencies
     * and conflicts added and removed (names).
     *
     * @return array{previous: ?int, added: list<string>, removed: list<string>, depends_added: list<array{0: string, 1: string}>, depends_removed: list<array{0: string, 1: string}>, conflicts_added: list<array{0: string, 1: string}>, conflicts_removed: list<array{0: string, 1: string}>}
     */
    public function changes(int $major): array
    {
        $previous = $this->previous($major);
        $now = $this->rows($major);
        $before = null === $previous ? [] : $this->rows($previous);
        $name = static fn (string $k) => $now[$k]['name'] ?? $before[$k]['name'] ?? $k;
        $edges = static function (array $rows, string $kind): array {
            $out = [];
            foreach (self::edgesOf($rows) as [$a, $b, $k]) {
                $k === $kind && $out[$a.'>'.$b] = [$a, $b];
            }

            return $out;
        };
        $pairs = static fn (array $list) => array_values(array_map(static fn ($e) => [$name($e[0]), $name($e[1])], $list));
        $out = ['previous' => $previous, 'added' => [], 'removed' => [], 'depends_added' => [], 'depends_removed' => [], 'conflicts_added' => [], 'conflicts_removed' => []];
        if (null === $previous) {
            return $out;
        }
        $out['added'] = array_values(array_map($name, array_keys(array_diff_key($now, $before))));
        $out['removed'] = array_values(array_map($name, array_keys(array_diff_key($before, $now))));
        foreach (['depends', 'conflict'] as $kind) {
            $n = $edges($now, $kind);
            $b = $edges($before, $kind);
            $label = 'depends' === $kind ? 'depends' : 'conflicts';
            $out[$label.'_added'] = $pairs(array_diff_key($n, $b));
            $out[$label.'_removed'] = $pairs(array_diff_key($b, $n));
        }

        return $out;
    }

    /**
     * The SVG of the whole graph (only the modules with a link, unless $all), null without Graphviz;
     * of one major version when $major is given.
     */
    public function svg(bool $all = false, string $rankdir = 'LR', ?int $major = null): ?string
    {
        $data = null === $major ? $this->data() : $this->versionData($major);
        $key = 'core-graph.'.md5(serialize([$data, $all, $rankdir]));

        return $this->cache->get($key, fn () => $this->render($this->dot($data, $all ? null : $this->linked($data), $rankdir)));
    }

    /**
     * The SVG of the neighbourhood of one module of the core: what it depends on, what depends on it, and
     * what activating it brings along (its dependencies, followed).
     *
     * @return array{svg: ?string, needs: list<string>, induced: list<string>, needed_by: list<string>}
     */
    public function around(string $moduleKey): array
    {
        $data = $this->data();
        $k = strtolower($moduleKey);
        if (!isset($data['nodes'][$k])) {
            return ['svg' => null, 'needs' => [], 'induced' => [], 'needed_by' => []];
        }
        $out = $in = [];
        foreach ($data['edges'] as [$a, $b, $kind]) {
            if ('depends' === $kind) {
                $out[$a][] = $b;
                $in[$b][] = $a;
            }
        }
        // what activating it brings along, followed through the dependencies
        $induced = [];
        $todo = $out[$k] ?? [];
        while ([] !== $todo) {
            $n = array_shift($todo);
            if (isset($induced[$n]) || $n === $k) {
                continue;
            }
            $induced[$n] = true;
            array_push($todo, ...($out[$n] ?? []));
        }
        $keep = array_fill_keys([$k, ...array_keys($induced), ...($in[$k] ?? [])], true);
        $sub = ['nodes' => array_intersect_key($data['nodes'], $keep), 'edges' => array_values(array_filter($data['edges'], static fn ($e) => isset($keep[$e[0]], $keep[$e[1]])))];
        $svg = $this->cache->get('core-graph.around.'.md5(serialize([$sub, $k])), fn () => $this->render($this->dot($sub, null, 'LR', $k)));

        return ['svg' => $svg, 'needs' => $out[$k] ?? [], 'induced' => array_values(array_diff(array_keys($induced), $out[$k] ?? [])), 'needed_by' => $in[$k] ?? []];
    }

    /** @return array<string, true> the modules that have at least one link */
    private function linked(array $data): array
    {
        $keep = [];
        foreach ($data['edges'] as [$a, $b]) {
            $keep[$a] = $keep[$b] = true;
        }

        return $keep;
    }

    /** The graph in the language of Graphviz. @param array<string, true>|null $only */
    private function dot(array $data, ?array $only, string $rankdir, ?string $focus = null): string
    {
        $q = static fn (string $s) => '"'.addcslashes($s, "\"\\\n\r").'"';
        $lines = ['digraph core {', sprintf('  graph [rankdir=%s, fontname="Helvetica", fontsize=11, nodesep=0.25, ranksep=0.6, bgcolor="transparent"];', \in_array($rankdir, ['LR', 'TB', 'RL', 'BT'], true) ? $rankdir : 'LR'),
            '  node [shape=box, style="rounded,filled", fontname="Helvetica", fontsize=10, color="#9aa5b1", penwidth=1];', '  edge [color="#6b7785", arrowsize=0.6];'];
        $byFamily = [];
        foreach ($data['nodes'] as $k => $n) {
            if (null === $only || isset($only[$k])) {
                $byFamily[$n['family']][$k] = $n;
            }
        }
        ksort($byFamily);
        foreach ($byFamily as $family => $nodes) {
            $lines[] = sprintf('  subgraph %s {', $q('cluster_'.$family));
            $lines[] = sprintf('    label=%s; style="rounded,filled"; color="#d0d7de"; fillcolor=%s; fontsize=11;', $q(self::FAMILIES[$family] ?? $family), $q(self::COLORS[$family] ?? '#f5f5f5'));
            foreach ($nodes as $k => $n) {
                $size = 10 + min(8, (int) round(log(1 + $n['dependents']) * 1.6));
                $label = $n['name'].($n['dependents'] > 0 ? "\n".$n['dependents'].' module'.($n['dependents'] > 1 ? 's' : '').' tiers' : '');
                $new = $n['new'] ?? false;
                $lines[] = sprintf('    %s [label=%s, fontsize=%d, fillcolor=%s%s, tooltip=%s%s];', $q($k), $q($label), $size,
                    $q($k === $focus ? '#ffe58a' : ($new ? '#d6f5d6' : '#ffffff')),
                    ($n['link'] ?? true) ? ', URL='.$q($this->urls->generate('module_show', ['key' => $n['key']])).', target="_top"' : '',
                    $q($n['name'].' — '.$n['key'].($new ? ' (nouveau dans cette version)' : '')),
                    $k === $focus ? ', penwidth=2, color="#b08800"' : ($new ? ', penwidth=2, color="#2e7d32"' : ''));
            }
            $lines[] = '  }';
        }
        foreach ($data['edges'] as $e) {
            [$a, $b, $kind] = $e;
            if (null !== $only && !(isset($only[$a]) && isset($only[$b]))) {
                continue;
            }
            $new = $e[3] ?? false;
            $lines[] = 'conflict' === $kind
                ? sprintf('  %s -> %s [style=dashed, color="#c0392b", dir=none, tooltip="en conflit"%s];', $q($a), $q($b), $new ? ', penwidth=2' : '')
                : sprintf('  %s -> %s [tooltip=%s%s];', $q($a), $q($b), $q($data['nodes'][$a]['name'].' dépend de '.$data['nodes'][$b]['name'].($new ? ' (nouveau)' : '')), $new ? ', color="#2e7d32", penwidth=2' : '');
        }
        $lines[] = '}';

        return implode("\n", $lines);
    }

    /** `dot -Tsvg`: the SVG without its XML prologue, null when Graphviz is missing or fails. */
    private function render(string $dot): ?string
    {
        $p = new Process(['dot', '-Tsvg']);
        $p->setInput($dot);
        $p->setTimeout(30);
        try {
            $p->run();
        } catch (\Throwable) {
            return null;
        }
        if (!$p->isSuccessful()) {
            return null;
        }
        $svg = $p->getOutput();
        $svg = substr($svg, (int) strpos($svg, '<svg'));

        // scale to the page, keep the drawing's proportions
        return preg_replace('/<svg width="[^"]*" height="[^"]*"/', '<svg class="core-graph" width="100%"', $svg, 1);
    }
}

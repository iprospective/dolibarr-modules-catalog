<?php

namespace App\Analysis\Step;

use App\Analysis\AnalysisReport;
use App\Analysis\AnalysisStep;
use App\Analysis\ModuleSubject;
use App\Dolibarr\CoreElements;
use App\Dolibarr\HookTriggerParser;
use App\Dolibarr\ImpactParser;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The « surface d'impact » of a module (RM4008): what it brings into Dolibarr and what it touches —
 * read in its descriptor, its code and its SQL files, each tied to the element of the core it touches.
 * Some of it is also how well it is done: menus protected by a right, no leftover of the module builder
 * template, no column added to the tables of the core.
 */
#[AsTaggedItem(priority: 80)]
final class ImpactStep implements AnalysisStep
{
    /** what the module builder template writes, and a module keeps when it is not adapted */
    private const BUILDER = '/\b(mymodule|myobject)\b|level1->level2/i';

    public function __construct(private readonly CoreElements $elements, private readonly ImpactParser $parser)
    {
    }

    public function analyse(ModuleSubject $subject, AnalysisReport $report): void
    {
        $rightsClass = null;
        $ownMenus = [];
        $tplOverride = false;
        $leftovers = null;
        foreach ($subject->phpFiles('#^core/modules/mod[^/]+\.class\.php$#i') as $f) {
            $d = $this->parser->descriptor($subject->read($f['url'], $f['path']));
            if (null === $d) {
                continue;
            }
            $at = static fn (int $line) => $subject->link($f['url'], $f['path'], $line);
            $rightsClass ??= null !== $d['rights_class'] ? strtolower($d['rights_class']) : strtolower((string) preg_replace('/^mod/i', '', (string) $d['class']));
            $builder = 0 === strcasecmp((string) $d['class'], 'modMyModule') ? null : self::BUILDER;
            $leftovers ??= false;

            foreach ($d['menu'] as $m) {
                if (\is_array($m['value']) && 'top' === strtolower((string) ($m['value']['type'] ?? '')) && '' !== ($main = (string) ($m['value']['mainmenu'] ?? ''))) {
                    $ownMenus[strtolower($main)] = true;
                }
            }
            foreach ($d['menu'] as $m) {
                $v = $m['value'];
                if (!\is_array($v)) {
                    continue;
                }
                $title = trim((string) ($v['titre'] ?? $v['title'] ?? ''));
                $main = preg_match('/fk_mainmenu=(\w+)/', (string) ($v['fk_menu'] ?? ''), $x) ? strtolower($x[1]) : strtolower((string) ($v['mainmenu'] ?? ''));
                $top = 'top' === strtolower((string) ($v['type'] ?? ''));
                $element = $top || isset($ownMenus[$main]) ? null : $this->elements->resolve($main);
                $name = $top ? ($title ?: $main) : (('' !== $main ? $main.' › ' : '').($title ?: (string) ($v['leftmenu'] ?? $v['url'] ?? '')));
                $report->impact($top ? 'menu_top' : 'menu', $name, $element, array_filter(['url' => $v['url'] ?? null, 'perms' => $v['perms'] ?? null, 'parent' => $v['fk_menu'] ?? null], 'is_scalar'), $at($m['line']));
                if (\array_key_exists('perms', $v) && \is_scalar($v['perms'])) {
                    // a menu shown to everyone, or protected by the right of the template
                    $perms = trim((string) $v['perms']);
                    $report->check('menus_rights', !\in_array(strtolower($perms), ['', '1', 'true'], true), $at($m['line']));
                }
                if (null !== $builder && preg_match($builder, json_encode($v) ?: '')) {
                    $leftovers = true;
                    $report->check('builder_leftovers', false, $at($m['line']));
                }
            }
            foreach ($d['tabs'] as $t) {
                $spec = \is_array($t['value']) ? ($t['value']['data'] ?? null) : $t['value'];
                if (!\is_string($spec) || !preg_match('/^([\w@-]+):([+-])([\w@-]+)(?::([^:]*))?/', $spec, $x)) {
                    continue;
                }
                $type = (string) preg_replace('/@\w+$/', '', $x[1]);
                $report->impact('+' === $x[2] ? 'tab' : 'tab_removed', $type.':'.$x[3], $this->elements->resolve($type), array_filter(['title' => $x[4] ?? null]), $at($t['line']));
                if (null !== $builder && preg_match($builder, $spec)) {
                    $leftovers = true;
                    $report->check('builder_leftovers', false, $at($t['line']));
                }
            }
            foreach ($d['const'] as $c) {
                $name = \is_array($c['value']) ? ($c['value'][0] ?? $c['value']['name'] ?? null) : null;
                if (!\is_string($name) || !preg_match('/^\w+$/', $name)) {
                    continue;
                }
                // a setting of the core (MAIN_…, INVOICE_…), not the module's own (MAIN_MODULE_X_…, X_…)
                $word = strtolower(strtok($name, '_'));
                $core = str_starts_with($name, 'MAIN_') && !str_starts_with($name, 'MAIN_MODULE_') ? 'setup'
                    : (null !== $rightsClass && str_starts_with(strtolower($name), $rightsClass) ? null : $this->elements->resolve($word));
                $report->impact(null !== $core ? 'core_const' : 'const', $name, $core, array_filter(['value' => \is_array($c['value']) && \is_scalar($c['value'][2] ?? null) ? (string) $c['value'][2] : null], static fn ($x) => null !== $x && '' !== $x), $at($c['line']));
            }
            foreach ((array) ($d['dictionaries']['tabname'] ?? []) as $table) {
                if (\is_string($table) && '' !== $table) {
                    $report->impact('dictionary', (string) preg_replace('/^llx_/', '', $table), null, [], $at(1));
                }
            }
            foreach ($d['boxes'] as $b) {
                $file = \is_array($b['value']) ? ($b['value']['file'] ?? null) : $b['value'];
                \is_string($file) && $report->impact('box', $file, null, [], $at($b['line']));
            }
            foreach ($d['cronjobs'] as $c) {
                if (\is_array($v = $c['value'])) {
                    $name = (string) ($v['label'] ?? $v['method'] ?? $v['command'] ?? '');
                    $report->impact('cron', $name, null, array_filter(['type' => $v['jobtype'] ?? null, 'method' => $v['method'] ?? null, 'command' => $v['command'] ?? null], static fn ($x) => \is_string($x) && '' !== $x), $at($c['line']));
                }
            }
            foreach ($d['rights'] as $r) {
                $v = $r['value'];
                $perm = trim(implode('.', array_filter([$v[4] ?? null, $v[5] ?? null], static fn ($x) => \is_string($x) && '' !== $x)));
                $label = \is_string($v[1] ?? null) ? $v[1] : null;
                $report->impact('right', '' !== $perm ? $rightsClass.'.'.$perm : (string) $label, null, array_filter(['label' => $label]), $at($r['line']));
                if (null !== $builder && preg_match($builder, $perm.' '.$label)) {
                    $leftovers = true;
                    $report->check('builder_leftovers', false, $at($r['line']));
                }
            }
            foreach (['export_label' => 'export', 'import_label' => 'import'] as $prop => $kind) {
                foreach ($d[$prop] as $e) {
                    \is_string($e['value']) && $report->impact($kind, $e['value'], null, [], $at($e['line']));
                }
            }
            foreach ($d['module_parts'] as $part => $value) {
                $part = strtolower((string) $part);
                if (\in_array($part, ['css', 'js'], true)) {
                    foreach ((array) $value as $file) {
                        \is_string($file) && '' !== $file && $report->impact($part, $file, null, [], $at(1));
                    }
                } elseif ('tpl' === $part) {
                    $tplOverride = (bool) $value;
                } elseif (!\in_array($part, ['hooks', 'triggers', 'models', 'substitutions'], true) && !empty($value) && !\is_array($value)) {
                    $report->impact('module_part', $part, null, [], $at(1));
                }
            }
        }
        if (false === $leftovers) {
            $report->check('builder_leftovers', true);
        }

        // its code
        $tables = $alters = [];
        foreach ($subject->phpFiles() as $f) {
            $php = $subject->read($f['url'], $f['path']);
            if ('' === $php) {
                continue;
            }
            $code = HookTriggerParser::code($php);
            foreach (ImpactParser::code($f['rel'], $code) as $i) {
                $where = $subject->link($f['url'], $f['path'], substr_count($code, "\n", 0, $i['offset']) + 1);
                match ($i['kind']) {
                    'table' => $tables[$i['name']] ??= $where,
                    'alter' => $alters[] = ['table' => $i['name'], 'op' => $i['detail']['op'], 'where' => $where],
                    'tpl' => $tplOverride && $report->impact('tpl', $i['name'], null, [], $where),
                    'right_used' => $i['name'] !== $rightsClass && null !== ($e = $this->elements->resolve($i['name'])) && $report->impact('right_used', $i['name'], $e, [], $where),
                    default => $report->impact($i['kind'], $i['name'], null !== $i['element'] ? $this->elements->resolve($i['element']) : null, $i['detail'], $where),
                };
            }
        }
        // its SQL files: the tables it creates, those of the core it alters or fills
        $inserts = [];
        $sqlRead = false;
        foreach ($subject->sqlFiles() as $f) {
            $sqlRead = true;
            foreach (ImpactParser::sql($subject->read($f['url'], $f['path'])) as $s) {
                $where = $subject->link($f['url'], $f['path'], $s['line']);
                match ($s['kind']) {
                    'table' => $tables[$s['name']] ??= $where,
                    'alter' => $alters[] = ['table' => $s['name'], 'op' => $s['op'], 'where' => $where],
                    default => $inserts[$s['name']] ??= $where,
                };
            }
        }
        foreach ($tables as $table => $where) {
            $report->impact('table', $table, null, [], $where);
        }
        $coreAlters = 0;
        foreach ($alters as $a) {
            if (isset($tables[$a['table']]) || null === ($element = $this->coreTable($a['table']))) {
                continue; // its own tables (their keys and indexes), or a table we do not know
            }
            $ops = $report->impacts['core_alter'][$a['table']]['detail']['ops'] ?? [];
            unset($report->impacts['core_alter'][$a['table']]);
            $report->impact('core_alter', $a['table'], $element, ['ops' => array_values(array_unique([...$ops, $a['op']]))], $a['where']);
            if ('column' === $a['op']) {
                ++$coreAlters;
                $report->check('core_tables', false, $a['where']);
            }
        }
        foreach ($inserts as $table => $where) {
            if (!isset($tables[$table]) && null !== ($element = $this->coreTable($table))) {
                $report->impact('core_insert', $table, $element, [], $where);
            }
        }
        if (($sqlRead || [] !== $alters) && 0 === $coreAlters) {
            $report->check('core_tables', true);
        }
        foreach ($report->impacts as &$list) {
            ksort($list);
        }
    }

    /** The element of a table of the core (c_…: a dictionary of the setup; null: not a table of the core we know). */
    private function coreTable(string $table): ?string
    {
        if (preg_match('/^(c_\w+|const|menu|rights_def|boxes(_def)?|extrafields|document_model|cronjob|element_element|overwrite_trans)$/', $table)) {
            return $this->elements->resolve($table) ?? 'setup';
        }

        return $this->elements->resolve($table);
    }
}

<?php

namespace App\Quality\CoreApi;

use App\Entity\CoreSymbol;
use Doctrine\DBAL\Connection;

/**
 * The versions of Dolibarr a module can run on, computed from its code (RM4122): each function, class,
 * method and file of the core it uses must exist in the version, and each method it redeclares from a
 * class of the core must keep a signature PHP accepts (not more required parameters, not fewer
 * parameters, a return type when the core declares one) — else PHP 8 refuses to load the class.
 *
 * What the module defines itself, what PHP provides, and what it checks before use (function_exists…)
 * set no constraint. What exists nowhere (neither the core of any indexed version, nor PHP, nor the
 * module) is listed apart: a bug, a dependency on another module, or a PHP extension.
 */
final class CoreCompatibility
{
    /** @var array<string, array<string, array<int, string>>>|null kind => name => major => detail */
    private ?array $index = null;
    /** @var list<int> */
    private array $majors = [];
    /** @var array<string, true> first directories of the files of the core (core/, compta/, …) */
    private array $coreDirs = [];

    public function __construct(private readonly Connection $db)
    {
    }

    /** @return list<int> the indexed major versions (empty: app:core:index not run) */
    public function majors(): array
    {
        $this->load();

        return $this->majors;
    }

    /**
     * @return array{min: ?int, max: ?int, symbols: int, limits_min: list<array{what: string, since: int}>,
     *               limits_max: list<array{what: string, until: int, why: string}>, unknown: list<string>,
     *               php8: list<array{what: string, core: string, from: int, to: int}>}
     */
    public function compute(PhpSymbols $code): array
    {
        $this->load();
        $allowed = array_fill_keys($this->majors, true);
        $first = $last = [];   // what makes the range start or end: what => version
        $why = [];
        $unknown = [];
        $php8 = [];
        $symbols = 0;
        $restrict = function (string $what, array $versions, string $reason = 'absent') use (&$allowed, &$first, &$last, &$why, &$symbols) {
            ++$symbols;
            $versions = array_fill_keys($versions, true);
            foreach (array_keys($allowed) as $v) {
                if (!isset($versions[$v])) {
                    unset($allowed[$v]);
                }
            }
            if ([] !== $versions) {
                $first[$what] = min(array_keys($versions));
                $last[$what] = max(array_keys($versions));
                $why[$what] = $reason;
            }
        };

        foreach (array_keys($code->calls) as $f) {
            // PHP's own first: the core of old versions carried copies of some (json_encode…), since gone
            if (isset($code->functions[$f]) || isset($code->guarded[$f]) || (\function_exists($f) && (new \ReflectionFunction($f))->isInternal())) {
                continue;
            }
            if (isset($this->index[CoreSymbol::FUNCTION][$f])) {
                $restrict($f.'()', array_keys($this->index[CoreSymbol::FUNCTION][$f]));
            } elseif (!\function_exists($f) && !\in_array($f, ['isset', 'empty', 'unset', 'list', 'array', 'exit', 'die', 'eval', 'include', 'require', 'include_once', 'require_once', 'print', 'echo'], true)) {
                $unknown[] = $f.'()';
            }
        }
        foreach (array_keys($code->usedClasses) as $c) {
            if (isset($code->classes[$c]) || isset($code->guarded[$c]) || ((class_exists($c, false) || interface_exists($c, false)) && (new \ReflectionClass($c))->isInternal())) {
                continue;
            }
            if (isset($this->index[CoreSymbol::KLASS][$c])) {
                $restrict('classe '.$c, array_keys($this->index[CoreSymbol::KLASS][$c]));
            } elseif (!class_exists($c, false) && !interface_exists($c, false) && !str_contains($c, '\\')) {
                $unknown[] = 'classe '.$c;
            }
        }
        // methods: of a class of the core, directly or through a class of the module that extends one
        foreach (array_keys($code->usedMethods) as $cm) {
            [$class, $method] = explode('::', $cm, 2);
            [$core, $own] = $this->coreAncestor($code, $class, $method);
            if (null === $core || $own || isset($code->guarded[$method])) {
                continue;
            }
            $versions = array_values(array_filter($this->majors, fn ($v) => null !== $this->coreMethod($core, $method, $v)));
            if ([] === $versions) {
                if (!str_starts_with($method, '__')) {
                    $unknown[] = $core.'::'.$method.'()';
                }
                continue;
            }
            $restrict($core.'::'.$method.'()', $versions);
        }
        // methods it redeclares: their signature must stay compatible with the core's
        foreach ($code->methods as $cm => [$req, $total, $ret]) {
            [$class, $method] = explode('::', $cm, 2);
            if ('__construct' === $method || !isset($code->classes[$class]) || null === ($parent = $code->classes[$class])) {
                continue;
            }
            [$core] = $this->coreAncestor($code, $parent, $method);
            if (null === $core) {
                continue;
            }
            $ok = [];
            $seen = false;
            foreach ($this->majors as $v) {
                $sig = $this->coreMethod($core, $method, $v);
                if (null === $sig) {
                    $ok[] = $v; // not in the core then: nothing to keep compatible with
                    continue;
                }
                $seen = true;
                [$preq, $ptotal, $pret] = array_map('intval', explode(',', $sig)) + [0, 0, 0];
                if ($req <= $preq && $total >= $ptotal && (!$pret || $ret)) {
                    $ok[] = $v;
                }
            }
            // fatal with PHP 8 only (a warning with PHP 7, which older versions of Dolibarr still run on):
            // told apart, no version of Dolibarr is ruled out for it
            if ($seen && \count($ok) < \count($this->majors)) {
                $bad = array_values(array_diff($this->majors, $ok));
                $php8[] = ['what' => $class.'::'.$method.'()', 'core' => $core.'::'.$method.'()', 'from' => min($bad), 'to' => max($bad)];
            }
        }
        foreach (array_keys($code->files) as $file) {
            $top = strtolower(explode('/', $file)[0]);
            if (!isset($this->coreDirs[$top])) {
                continue; // a file of a module (dol_include_once('/mymodule/…'))
            }
            if (isset($this->index[CoreSymbol::FILE][strtolower($file)])) {
                $restrict('fichier '.$file, array_keys($this->index[CoreSymbol::FILE][strtolower($file)]));
            } else {
                $unknown[] = 'fichier '.$file;
            }
        }

        $min = [] !== $allowed ? min(array_keys($allowed)) : null;
        $max = [] !== $allowed ? max(array_keys($allowed)) : null;
        $lowest = min($this->majors ?: [0]);
        $highest = max($this->majors ?: [0]);
        // what sets the bounds: introduced in the first allowed version, gone after the last one
        $limitsMin = $limitsMax = [];
        foreach ($first as $what => $v) {
            if (null !== $min && $v === $min && $min > $lowest) {
                $limitsMin[] = ['what' => $what, 'since' => $v];
            }
        }
        foreach ($last as $what => $v) {
            if (null !== $max && $v === $max && $max < $highest) {
                $limitsMax[] = ['what' => $what, 'until' => $v, 'why' => $why[$what]];
            }
        }
        if ([] === $allowed && [] !== $first) {
            // nothing in common: what appears last, and what is gone first
            $latest = max($first);
            $earliest = min($last);
            foreach ($first as $what => $v) {
                if ($v === $latest) {
                    $limitsMin[] = ['what' => $what, 'since' => $v];
                }
            }
            foreach ($last as $what => $v) {
                if ($v === $earliest) {
                    $limitsMax[] = ['what' => $what, 'until' => $v, 'why' => $why[$what]];
                }
            }
        }
        sort($unknown);

        return ['min' => $min, 'max' => $max, 'symbols' => $symbols, 'limits_min' => \array_slice($limitsMin, 0, 8),
            'limits_max' => \array_slice($limitsMax, 0, 8), 'unknown' => \array_slice(array_values(array_unique($unknown)), 0, 40),
            'php8' => \array_slice($php8, 0, 20)];
    }

    /**
     * The class of the core where a method is looked for: the class itself when it is the core's, else
     * the first ancestor of the core of a class of the module; « own » when the module defines it on the
     * way (then it is no API of the core).
     *
     * @return array{0: ?string, 1: bool}
     */
    private function coreAncestor(PhpSymbols $code, string $class, string $method): array
    {
        for ($i = 0; $i < 10; ++$i) {
            if (isset($code->classes[$class])) {
                if (isset($code->methods[$class.'::'.$method])) {
                    return [null, true];
                }
                foreach ($code->traits[$class] ?? [] as $t) {
                    if (isset($code->methods[$t.'::'.$method])) {
                        return [null, true]; // from a trait of the module
                    }
                }
                $class = $code->classes[$class];
                if (null === $class) {
                    return [null, false];
                }
                continue;
            }

            return isset($this->index[CoreSymbol::KLASS][$class]) ? [$class, false] : [null, false];
        }

        return [null, false];
    }

    /** The signature of a method in a version, from its traits or inherited included (null: no such method then). */
    private function coreMethod(string $class, string $method, int $v): ?string
    {
        for ($i = 0; $i < 10 && '' !== $class; ++$i) {
            if (isset($this->index[CoreSymbol::METHOD][$class.'::'.$method][$v])) {
                return $this->index[CoreSymbol::METHOD][$class.'::'.$method][$v];
            }
            // « parent|trait,trait »
            [$parent, $traits] = explode('|', $this->index[CoreSymbol::KLASS][$class][$v] ?? '', 2) + ['', ''];
            foreach (array_filter(explode(',', $traits)) as $t) {
                if (isset($this->index[CoreSymbol::METHOD][$t.'::'.$method][$v])) {
                    return $this->index[CoreSymbol::METHOD][$t.'::'.$method][$v];
                }
            }
            $class = $parent;
        }

        return null;
    }

    private function load(): void
    {
        if (null !== $this->index) {
            return;
        }
        $this->index = [];
        $majors = [];
        foreach ($this->db->iterateAssociative('SELECT kind, name, detail FROM core_symbol') as $r) {
            $detail = json_decode((string) $r['detail'], true) ?: [];
            foreach ($detail as $v => $d) {
                $this->index[$r['kind']][$r['name']][(int) $v] = (string) $d;
                $majors[(int) $v] = true;
            }
            if (CoreSymbol::FILE === $r['kind']) {
                $this->coreDirs[explode('/', (string) $r['name'])[0]] = true;
            }
        }
        unset($this->coreDirs['custom']);
        ksort($majors);
        $this->majors = array_keys($majors);
    }
}

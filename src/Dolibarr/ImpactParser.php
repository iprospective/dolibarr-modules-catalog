<?php

namespace App\Dolibarr;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * What a module brings into Dolibarr, read statically (RM4008, its « surface d'impact »): never
 * executed. In its descriptor, the literal values given to $this->menu, tabs, const, dictionaries,
 * boxes, cronjobs, rights, exports, imports and module_parts; in its code, its objects, extrafields, API,
 * document and numbering models, substitutions, overridden templates, public pages, the rights of the
 * core it checks and the core tables it alters; in its SQL files, the tables it creates and the tables
 * of the core it alters or fills.
 */
final class ImpactParser
{
    private const NOT_EVALUABLE = "\0not-evaluable";
    /** properties of the descriptor that list things (one entry per statement or per item) */
    private const LISTS = ['menu', 'menus', 'tabs', 'const', 'boxes', 'cronjobs', 'export_label', 'import_label'];
    /** properties of the descriptor that are one array (merged) */
    private const MAPS = ['module_parts', 'dictionaries'];

    /** @var array<string, mixed> simple string properties, for $this->rights_class… in concatenations */
    private array $known = [];

    /**
     * @return array{class: ?string, rights_class: ?string, menu: list<array{value: mixed, line: int}>, tabs: list<array{value: mixed, line: int}>,
     *   const: list<array{value: mixed, line: int}>, boxes: list<array{value: mixed, line: int}>, cronjobs: list<array{value: mixed, line: int}>,
     *   rights: list<array{value: array<string, mixed>, line: int}>, export_label: list<array{value: mixed, line: int}>, import_label: list<array{value: mixed, line: int}>,
     *   module_parts: array<string, mixed>, dictionaries: array<string, mixed>}|null null: not a descriptor
     */
    public function descriptor(string $php): ?array
    {
        if (!mb_check_encoding($php, 'UTF-8')) {
            $php = mb_convert_encoding($php, 'UTF-8', 'Windows-1252');
        }
        try {
            $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($php) ?? [];
        } catch (\PhpParser\Error) {
            return null;
        }
        $finder = new NodeFinder();
        /** @var Node\Stmt\Class_|null $class */
        $class = $finder->findFirst($ast, static fn (Node $n) => $n instanceof Node\Stmt\Class_ && null !== $n->name
            && ((null !== $n->extends && 'DolibarrModules' === $n->extends->getLast()) || preg_match('/^mod[A-Z0-9_]/', $n->name->toString())));
        if (null === $class) {
            return null;
        }
        $out = ['class' => $class->name?->toString(), 'rights_class' => null, 'menu' => [], 'tabs' => [], 'const' => [], 'boxes' => [], 'cronjobs' => [],
            'rights' => [], 'export_label' => [], 'import_label' => [], 'module_parts' => [], 'dictionaries' => []];
        $this->known = [];
        /** @var Expr\Assign[] $assigns */
        $assigns = $finder->findInstanceOf($class->stmts, Expr\Assign::class);
        // the simple properties first ($this->rights_class = 'x'), used in the values of the others
        foreach ($assigns as $a) {
            if ($a->var instanceof Expr\PropertyFetch && $this->isThis($a->var->var) && $a->var->name instanceof Node\Identifier && \is_string($v = $this->evaluate($a->expr)) && self::NOT_EVALUABLE !== $v) {
                $this->known[$a->var->name->toString()] = $v;
            }
        }
        $out['rights_class'] = $this->known['rights_class'] ?? null;
        $groups = []; // rights grouped by their first index: $this->rights[$r][0..5]
        $current = null;
        foreach ($assigns as $a) {
            [$prop, $dims] = $this->target($a->var);
            if (null === $prop) {
                continue;
            }
            $prop = 'menus' === $prop ? 'menu' : $prop;
            $line = $a->getStartLine();
            if ('rights' === $prop) {
                if (\count($dims) >= 2) {
                    [$first, $sub] = [$dims[0], implode('.', \array_slice($dims, 1))];
                    if ('?' === $first) { // $this->rights[$r][1] = …: a new right when a field comes again
                        if (null === $current || isset($groups[$current]['value'][$sub])) {
                            $current = 'v'.\count($groups);
                            $groups[$current] = ['value' => [], 'line' => $line];
                        }
                        $key = $current;
                    } else {
                        $key = 'l'.$first;
                        $groups[$key] ??= ['value' => [], 'line' => $line];
                    }
                    if (self::NOT_EVALUABLE !== ($v = $this->evaluate($a->expr))) {
                        $groups[$key]['value'][$sub] = $v;
                    }
                } elseif (1 === \count($dims) && \is_array($v = $this->evaluate($a->expr))) {
                    $groups['s'.\count($groups)] = ['value' => $v, 'line' => $line];
                }
                continue;
            }
            if (\in_array($prop, self::MAPS, true)) {
                $v = $this->evaluate($a->expr);
                if ([] === $dims && \is_array($v)) {
                    $out[$prop] = $v + $out[$prop];
                } elseif (1 === \count($dims) && '?' !== $dims[0] && null !== $dims[0] && self::NOT_EVALUABLE !== $v) {
                    $out[$prop][$dims[0]] = $v;
                }
                continue;
            }
            if (!\in_array($prop, self::LISTS, true)) {
                continue;
            }
            $v = $this->evaluate($a->expr);
            if (self::NOT_EVALUABLE === $v || null === $v || [] === $v) {
                continue;
            }
            if ([] === $dims) { // $this->menu = array(array(…), …)
                if (\is_array($v)) {
                    foreach ($v as $item) {
                        $out[$prop][] = ['value' => $item, 'line' => $line];
                    }
                }
            } elseif (1 === \count($dims)) { // $this->menu[$r++] = array(…), $this->tabs[] = '…'
                $out[$prop][] = ['value' => $v, 'line' => $line];
            } elseif ('const' === $prop && '0' === (string) end($dims)) { // $this->const[$r][0] = 'NAME'
                $out[$prop][] = ['value' => [$v], 'line' => $line];
            }
        }
        foreach ($groups as $g) {
            if ([] !== $g['value']) {
                $out['rights'][] = $g;
            }
        }

        return $out;
    }

    /**
     * What a PHP file of the module shows (its path in the module folder, its code without comments).
     *
     * @return list<array{kind: string, name: string, element: ?string, detail: array<string, mixed>, offset: int}> element: a name to resolve (App\Dolibarr\CoreElements)
     */
    public static function code(string $rel, string $code): array
    {
        $found = [];
        $add = static function (string $kind, string $name, ?string $element, array $detail, int $offset) use (&$found): void {
            $found[] = ['kind' => $kind, 'name' => $name, 'element' => $element, 'detail' => $detail, 'offset' => $offset];
        };
        // core/modules/facture/doc/pdf_x.modules.php, core/modules/commande/mod_commande_x.php: the element of a model
        $folder = preg_match('#^core/modules/(\w+)/#', $rel, $m) ? $m[1] : null;

        // addExtraField('name', 'label', 'type', pos, size, 'elementtype', …)
        $str = '(?:\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")';
        $arg = '(?:'.$str.'|[^,()\'"]+(?:\([^()]*\))?)';
        if (preg_match_all('/addExtraField\s*\(\s*([\'"])([\w-]+)\1\s*,\s*'.$arg.'\s*,\s*([\'"])(\w+)\3\s*,\s*'.$arg.'\s*,\s*'.$arg.'\s*,\s*([\'"])(\w+)\5/', $code, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $x) {
                $add('extrafield', $x[6][0].'.'.$x[2][0], $x[6][0], ['type' => $x[4][0], 'elementtype' => $x[6][0]], $x[0][1]);
            }
        }
        // (an abstract class is a base of the module's own models, not one more)
        if (preg_match_all('/(?<!abstract\s)\bclass\s+(\w+)\s+extends\s+(\w+)/i', $code, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $x) {
                [$class, $parent, $at] = [$x[1][0], $x[2][0], $x[0][1]];
                if (0 === strcasecmp($parent, 'CommonObject')) {
                    $element = preg_match('/\$element\s*=\s*[\'"](\w+)[\'"]/', $code, $e) ? $e[1] : null;
                    $table = preg_match('/\$table_element\s*=\s*[\'"](\w+)[\'"]/', $code, $t) ? $t[1] : null;
                    $add('object', $class, null, array_filter(['element' => $element, 'table' => $table]), $at);
                } elseif (0 === strcasecmp($parent, 'DolibarrApi')) {
                    $add('api', $class, null, [], $at);
                } elseif (preg_match('/^Modele\w*(PDF|ODT|Doc)(\w*)$|^CommonDocGenerator$/i', $parent, $p)) {
                    $add('pdf_model', $class, $folder ?? rtrim($p[2] ?? '', 's'), ['parent' => $parent], $at);
                } elseif (preg_match('/^ModeleNum(?:Ref|Generic)?(\w*)$/i', $parent, $p)) {
                    $add('numbering', $class, $folder ?? rtrim($p[1], 's'), ['parent' => $parent], $at);
                }
            }
        }
        if (preg_match('/\bfunction\s+(\w+)_completesubstitutionarray(?:_lines)?\s*\(/i', $code, $x, PREG_OFFSET_CAPTURE)) {
            $add('substitution', $x[1][0], null, [], $x[0][1]);
        }
        if (preg_match('#^core/tpl/([\w.-]+\.tpl\.php)$#i', $rel, $x)) {
            $add('tpl', $x[1], null, [], 0);
        }
        if (preg_match('#^public/#i', $rel) && preg_match('/main\.inc\.php/', $code)) {
            $add('public_page', $rel, null, ['nologin' => (bool) preg_match('/define\s*\(\s*[\'"]NOLOGIN[\'"]/', $code)], 0);
        }
        // the rights of the core it checks: $user->rights->facture->lire, $user->hasRight('societe', …)
        if (preg_match_all('/\$user->rights->(\w+)->|\bhasRight\s*\(\s*[\'"](\w+)[\'"]/', $code, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $x) {
                $name = strtolower('' !== ($x[1][0] ?? '') ? $x[1][0] : $x[2][0]);
                $add('right_used', $name, $name, [], $x[0][1]);
            }
        }
        // "ALTER TABLE ".MAIN_DB_PREFIX."societe ADD …"
        if (preg_match_all('/ALTER\s+TABLE\s+(?:llx_|[\'"]\s*\.\s*(?:MAIN_DB_PREFIX|\$(?:this->)?db->prefix\(\))\s*\.\s*[\'"])(\w+)\s+(ADD|DROP|MODIFY|CHANGE|ALTER|RENAME)\b\s*(?:COLUMN\s+)?(\w+)?/i', $code, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $x) {
                $add('alter', strtolower($x[1][0]), strtolower($x[1][0]), ['op' => self::alterOp($x[2][0], $x[3][0] ?? '')], $x[0][1]);
            }
        }
        if (preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:llx_|[\'"]\s*\.\s*(?:MAIN_DB_PREFIX|\$(?:this->)?db->prefix\(\))\s*\.\s*[\'"])(\w+)/i', $code, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $x) {
                $add('table', strtolower($x[1][0]), strtolower($x[1][0]), [], $x[0][1]);
            }
        }

        return $found;
    }

    /**
     * The tables a SQL file creates, alters and fills.
     *
     * @return list<array{kind: string, name: string, op?: string, line: int}> kind: table, alter, insert
     */
    public static function sql(string $sql): array
    {
        $sql = (string) preg_replace(['#/\*.*?\*/#s', '/(^|\s)--[^\n]*/'], ['', '$1'], $sql);
        $found = [];
        $line = static fn (int $o) => substr_count($sql, "\n", 0, $o) + 1;
        if (preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?llx_(\w+)/i', $sql, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $x) {
                $found[] = ['kind' => 'table', 'name' => strtolower($x[1][0]), 'line' => $line($x[0][1])];
            }
        }
        if (preg_match_all('/ALTER\s+TABLE\s+`?llx_(\w+)`?\s+(ADD|DROP|MODIFY|CHANGE|ALTER|RENAME)\b\s*(?:COLUMN\s+)?(\w+)?/i', $sql, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $x) {
                $found[] = ['kind' => 'alter', 'name' => strtolower($x[1][0]), 'op' => self::alterOp($x[2][0], $x[3][0] ?? ''), 'line' => $line($x[0][1])];
            }
        }
        if (preg_match_all('/INSERT\s+(?:IGNORE\s+)?INTO\s+`?llx_(\w+)/i', $sql, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $x) {
                $found[] = ['kind' => 'insert', 'name' => strtolower($x[1][0]), 'line' => $line($x[0][1])];
            }
        }

        return $found;
    }

    /** column (a column added, dropped, changed) or index (an index, a key, a constraint) */
    private static function alterOp(string $verb, string $next): string
    {
        return preg_match('/^(INDEX|UNIQUE|KEY|CONSTRAINT|PRIMARY|FOREIGN|FULLTEXT)$/i', $next) ? 'index' : 'column';
    }

    /** @return array{0: ?string, 1: list<?string>} the property of $this assigned, the indexes ("?" when variable, null for []) */
    private function target(Expr $var): array
    {
        $dims = [];
        while ($var instanceof Expr\ArrayDimFetch) {
            $d = null === $var->dim ? null : $this->evaluate($var->dim);
            array_unshift($dims, null === $var->dim ? null : (\is_int($d) || (\is_string($d) && self::NOT_EVALUABLE !== $d) ? (string) $d : '?'));
            $var = $var->var;
        }
        if ($var instanceof Expr\PropertyFetch && $this->isThis($var->var) && $var->name instanceof Node\Identifier) {
            $prop = $var->name->toString();

            return \in_array($prop, [...self::LISTS, ...self::MAPS, 'rights'], true) ? [$prop, $dims] : [null, []];
        }

        return [null, []];
    }

    private function isThis(Expr $e): bool
    {
        return $e instanceof Expr\Variable && 'this' === $e->name;
    }

    private function evaluate(Node $e): mixed
    {
        return match (true) {
            $e instanceof Scalar\String_ => $e->value,
            $e instanceof Scalar\Int_, $e instanceof Scalar\Float_ => $e->value,
            $e instanceof Expr\UnaryMinus => \is_int($v = $this->evaluate($e->expr)) || \is_float($v) ? -$v : self::NOT_EVALUABLE,
            $e instanceof Expr\ConstFetch => match (strtolower($e->name->toString())) {
                'true' => true, 'false' => false, 'null' => null, 'main_db_prefix' => 'llx_',
                default => self::NOT_EVALUABLE,
            },
            // $this->db->prefix(), $this->rights_class
            $e instanceof Expr\MethodCall && $e->name instanceof Node\Identifier && 'prefix' === $e->name->toString() => 'llx_',
            $e instanceof Expr\PropertyFetch && $this->isThis($e->var) && $e->name instanceof Node\Identifier => $this->known[$e->name->toString()] ?? self::NOT_EVALUABLE,
            $e instanceof Expr\Array_ => $this->evaluateArray($e),
            $e instanceof Expr\BinaryOp\Concat => \is_scalar($l = $this->evaluate($e->left)) && \is_scalar($r = $this->evaluate($e->right)) && self::NOT_EVALUABLE !== $l && self::NOT_EVALUABLE !== $r ? $l.$r : self::NOT_EVALUABLE,
            default => self::NOT_EVALUABLE,
        };
    }

    private function evaluateArray(Expr\Array_ $array): array
    {
        $out = [];
        foreach ($array->items as $item) {
            if (null === $item || $item->unpack || self::NOT_EVALUABLE === ($v = $this->evaluate($item->value))) {
                continue;
            }
            if (null === $item->key) {
                $out[] = $v;
            } elseif (\is_int($k = $this->evaluate($item->key)) || \is_string($k)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }
}

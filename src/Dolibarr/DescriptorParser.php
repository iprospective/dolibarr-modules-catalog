<?php

namespace App\Dolibarr;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * Reads a Dolibarr module descriptor by STATIC ANALYSIS only.
 *
 * Collected modules are untrusted third-party code: the descriptor is never
 * included or executed. Only literal values assigned to $this->… in the class
 * constructor are evaluated; anything dynamic (translations, function calls,
 * constants) evaluates to null and is ignored.
 */
final class DescriptorParser
{
    private const NOT_EVALUABLE = "\0not-evaluable";

    public function parseFile(string $path): ?DescriptorData
    {
        $code = @file_get_contents($path);
        if (false === $code) {
            throw new \RuntimeException(sprintf('Cannot read descriptor %s', $path));
        }

        return $this->parseCode($code);
    }

    /** @return DescriptorData|null null when no module class is found */
    public function parseCode(string $code): ?DescriptorData
    {
        // old descriptors are often saved in Windows-1252 / ISO-8859-1: everything downstream is UTF-8
        if (!mb_check_encoding($code, 'UTF-8')) {
            $code = mb_convert_encoding($code, 'UTF-8', 'Windows-1252');
        }
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        try {
            $ast = $parser->parse($code) ?? [];
        } catch (\PhpParser\Error) {
            return null;
        }

        $finder = new NodeFinder();
        /** @var Node\Stmt\Class_|null $class */
        $class = $finder->findFirst($ast, static fn (Node $n) => $n instanceof Node\Stmt\Class_
            && null !== $n->name
            && (
                (null !== $n->extends && 'DolibarrModules' === $n->extends->getLast())
                || preg_match('/^mod[A-Z0-9_]/', $n->name->toString())
            ));
        if (null === $class) {
            return null;
        }
        $className = $class->name->toString();

        $constructor = $class->getMethod('__construct');
        $props = [];
        $rights = [];
        if (null !== $constructor) {
            /** @var Expr\Assign[] $assigns */
            $assigns = $finder->findInstanceOf($constructor->stmts ?? [], Expr\Assign::class);
            foreach ($assigns as $assign) {
                $var = $assign->var;
                if ($var instanceof Expr\PropertyFetch && $this->isThis($var->var) && $var->name instanceof Node\Identifier) {
                    $value = $this->evaluate($assign->expr);
                    if (self::NOT_EVALUABLE !== $value) {
                        $props[$var->name->toString()] = $value;
                    }
                    continue;
                }
                // $this->rights[$r][1] = 'Label' → one permission per distinct first index
                if ($var instanceof Expr\ArrayDimFetch && null !== ($root = $this->rootProperty($var)) && 'rights' === $root) {
                    $rights[] = $this->printDims($var);
                }
            }
        }

        $name = is_string($props['name'] ?? null) && '' !== $props['name']
            ? $props['name']
            : (string) preg_replace('/^mod/i', '', $className);

        return new DescriptorData(
            className: $className,
            name: $name,
            numero: $this->numero($props['numero'] ?? null),
            family: $this->stringOrNull($props['family'] ?? null),
            description: $this->stringOrNull($props['description'] ?? null),
            editorName: $this->stringOrNull($props['editor_name'] ?? null),
            editorUrl: $this->stringOrNull($props['editor_url'] ?? null),
            version: $this->stringOrNull($props['version'] ?? null),
            depends: $this->classList($props['depends'] ?? []),
            requiredBy: $this->classList($props['requiredby'] ?? []),
            conflictWith: $this->classList($props['conflictwith'] ?? []),
            dolibarrMin: $this->versionArray($props['need_dolibarr_version'] ?? null),
            phpMin: $this->versionArray($props['phpmin'] ?? null),
            moduleParts: is_array($props['module_parts'] ?? null) ? $props['module_parts'] : [],
            rightsCount: $this->countRights($rights),
            urlLastVersion: $this->stringOrNull($props['url_last_version'] ?? null),
        );
    }

    /** Dolibarr module ids are positive 32-bit integers; anything else is noise. */
    private function numero(mixed $value): ?int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            return null;
        }
        $n = (int) $value;

        return $n > 0 && $n <= 2147483647 ? $n : null;
    }

    private function isThis(Expr $expr): bool
    {
        return $expr instanceof Expr\Variable && 'this' === $expr->name;
    }

    private function rootProperty(Expr\ArrayDimFetch $fetch): ?string
    {
        $node = $fetch;
        while ($node instanceof Expr\ArrayDimFetch) {
            $node = $node->var;
        }
        if ($node instanceof Expr\PropertyFetch && $this->isThis($node->var) && $node->name instanceof Node\Identifier) {
            return $node->name->toString();
        }

        return null;
    }

    /** Textual signature of the dims of $this->rights[..][..], to count distinct permissions. */
    private function printDims(Expr\ArrayDimFetch $fetch): string
    {
        $dims = [];
        $node = $fetch;
        while ($node instanceof Expr\ArrayDimFetch) {
            $dims[] = $node->dim;
            $node = $node->var;
        }
        $dims = array_reverse($dims);
        $parts = [];
        foreach ($dims as $dim) {
            $value = null === $dim ? '[]' : $this->evaluate($dim);
            $parts[] = self::NOT_EVALUABLE === $value ? '?' : (is_scalar($value) ? (string) $value : '?');
        }

        return implode('|', $parts);
    }

    /**
     * Counts permissions. Two common styles:
     *  - $this->rights[$r][0] = …; $r++;  (index is a variable → count label assignments)
     *  - $this->rights[1][0] = …;         (literal index → count distinct indexes)
     */
    private function countRights(array $signatures): int
    {
        $labels = 0;
        $literalIndexes = [];
        foreach ($signatures as $sig) {
            $parts = explode('|', $sig);
            if (2 !== count($parts) || '1' !== $parts[1]) {
                continue;
            }
            if ('?' === $parts[0]) {
                ++$labels;
            } else {
                $literalIndexes[$parts[0]] = true;
            }
        }

        return $labels + count($literalIndexes);
    }

    /** @return mixed|string evaluated literal, or self::NOT_EVALUABLE */
    private function evaluate(Node $expr): mixed
    {
        return match (true) {
            $expr instanceof Scalar\String_ => $expr->value,
            $expr instanceof Scalar\Int_ => $expr->value,
            $expr instanceof Scalar\Float_ => $expr->value,
            $expr instanceof Expr\UnaryMinus => is_int($v = $this->evaluate($expr->expr)) || is_float($v) ? -$v : self::NOT_EVALUABLE,
            $expr instanceof Expr\ConstFetch => match (strtolower($expr->name->toString())) {
                'true' => true,
                'false' => false,
                'null' => null,
                default => self::NOT_EVALUABLE,
            },
            $expr instanceof Expr\Array_ => $this->evaluateArray($expr),
            $expr instanceof Expr\BinaryOp\Concat => $this->evaluateConcat($expr),
            default => self::NOT_EVALUABLE,
        };
    }

    private function evaluateArray(Expr\Array_ $array): array
    {
        $out = [];
        foreach ($array->items as $item) {
            if (null === $item || $item->unpack) {
                continue;
            }
            $value = $this->evaluate($item->value);
            if (self::NOT_EVALUABLE === $value) {
                continue;
            }
            if (null === $item->key) {
                $out[] = $value;
                continue;
            }
            $key = $this->evaluate($item->key);
            if (is_int($key) || is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    private function evaluateConcat(Expr\BinaryOp\Concat $concat): string
    {
        $left = $this->evaluate($concat->left);
        $right = $this->evaluate($concat->right);
        if (!is_scalar($left) || !is_scalar($right) || self::NOT_EVALUABLE === $left || self::NOT_EVALUABLE === $right) {
            return self::NOT_EVALUABLE;
        }

        return $left.$right;
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return is_string($value) && '' !== trim($value) ? trim($value) : null;
    }

    /**
     * depends can be ['modA', 'modB'] or ['always1' => 'modA', 'FR' => 'modB']
     * (country-conditional); entries may also be arrays of alternatives.
     *
     * @return string[]
     */
    private function classList(mixed $value): array
    {
        if (is_string($value)) {
            $value = [$value];
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        array_walk_recursive($value, static function ($v) use (&$out) {
            if (is_string($v) && preg_match('/^mod\w+$/i', $v)) {
                $out[] = $v;
            }
        });

        return array_values(array_unique($out));
    }

    /** array(11, -3) → "11.0" ; array(7, 4) → "7.4". Negative parts mean "any". */
    private function versionArray(mixed $value): ?string
    {
        if (is_string($value) && preg_match('/^\d+(\.\d+)*$/', $value)) {
            return $value;
        }
        if (!is_array($value) || [] === $value) {
            return null;
        }
        $parts = [];
        foreach (array_values($value) as $i => $part) {
            if ($i >= 2 || !is_int($part)) {
                break;
            }
            $parts[] = $part < 0 ? 0 : $part;
        }
        if ([] === $parts) {
            return null;
        }
        if (1 === count($parts)) {
            $parts[] = 0;
        }

        return implode('.', $parts);
    }
}

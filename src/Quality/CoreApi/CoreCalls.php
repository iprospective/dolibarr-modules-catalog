<?php

namespace App\Quality\CoreApi;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * The calls of hooks and triggers in one file of the core (RM4205), read with the parser — never run:
 * executeHooks('name'), initHooks(['context', …]) and call_trigger('CODE') with a literal name, each with
 * the function or Class::method that makes it. A name built at run time (strtoupper(get_class($this))…)
 * is not a name: skipped.
 */
final class CoreCalls
{
    private static ?Parser $parser = null;

    /**
     * @return list<array{kind: string, name: string, function: string, line: int, contexts: list<string>}>
     *                                                                                                       hooks carry the contexts the file opens
     */
    public static function parse(string $code): array
    {
        self::$parser ??= (new ParserFactory())->createForNewestSupportedVersion();
        $ast = self::$parser->parse($code, new Collecting());
        if (null === $ast) {
            return [];
        }
        $visitor = new class extends NodeVisitorAbstract {
            /** @var list<array{kind: string, name: string, function: string, line: int}> */
            public array $calls = [];
            /** @var list<string> */
            private array $scope = [];
            private ?string $class = null;

            public function enterNode(Node $node)
            {
                if ($node instanceof Node\Stmt\ClassLike && null !== $node->name) {
                    $this->class = $node->name->toString();
                } elseif ($node instanceof Node\Stmt\ClassMethod) {
                    $this->scope[] = ($this->class ?? '').'::'.$node->name->toString();
                } elseif ($node instanceof Node\Stmt\Function_) {
                    $this->scope[] = $node->name->toString();
                } elseif ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier) {
                    $kind = match (strtolower($node->name->toString())) {
                        'executehooks' => 'hook', 'inithooks' => 'context', 'call_trigger' => 'trigger', default => null,
                    };
                    $arg = $node->args[0] ?? null;
                    if (null === $kind || !$arg instanceof Node\Arg) {
                        return null;
                    }
                    $names = [];
                    if ($arg->value instanceof Node\Scalar\String_) {
                        $names[] = $arg->value->value;
                    } elseif ($arg->value instanceof Node\Expr\Array_ && 'context' === $kind) {
                        foreach ($arg->value->items as $item) {
                            if ($item?->value instanceof Node\Scalar\String_) {
                                $names[] = $item->value->value;
                            }
                        }
                    }
                    foreach ($names as $name) {
                        if (preg_match('/^[A-Za-z0-9_]{1,100}$/', $name)) {
                            $this->calls[] = ['kind' => $kind, 'name' => $name, 'function' => (string) end($this->scope), 'line' => $node->getStartLine()];
                        }
                    }
                }

                return null;
            }

            public function leaveNode(Node $node)
            {
                if ($node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Function_) {
                    array_pop($this->scope);
                } elseif ($node instanceof Node\Stmt\ClassLike) {
                    $this->class = null;
                }

                return null;
            }
        };
        (new NodeTraverser($visitor))->traverse($ast);
        $contexts = array_values(array_unique(array_column(array_filter($visitor->calls, static fn ($c) => 'context' === $c['kind']), 'name')));

        return array_map(static fn ($c) => $c + ['contexts' => 'hook' === $c['kind'] ? $contexts : []], $visitor->calls);
    }
}

<?php

namespace App\Quality\CoreApi;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * What a PHP file defines and what it uses, read with a real parser (RM4122) — never executed.
 *
 * Defined: functions, classes (with their parent), methods (required and total parameters, whether
 * a return type is declared). Used: functions called, classes named (new, extends, static calls,
 * instanceof, constants), static and parent:: methods, the methods a class calls on $this, the files
 * of Dolibarr it includes (DOL_DOCUMENT_ROOT.'/…', dol_include_once('/…')), and the methods it
 * redeclares from the class it extends (their signature must stay compatible: PHP 8 refuses it
 * otherwise). Names are lower case: PHP does not mind their case.
 */
final class PhpSymbols
{
    /** @var array<string, array{0: int, 1: int}> function => [required, total] */
    public array $functions = [];
    /** @var array<string, ?string> class => parent class */
    public array $classes = [];
    /** @var array<string, list<string>> class => the traits it uses (their methods are its own) */
    public array $traits = [];
    /** @var array<string, array{0: int, 1: int, 2: bool}> class::method => [required, total, return type] */
    public array $methods = [];
    /** @var array<string, int> used function => times */
    public array $calls = [];
    /** @var array<string, int> used class => times */
    public array $usedClasses = [];
    /** @var array<string, int> used « class::method » (static, parent::, $this-> in a subclass) => times */
    public array $usedMethods = [];
    /** @var array<string, int> included file of Dolibarr (path under htdocs, no leading slash) => times */
    public array $files = [];
    /** @var array<string, true> names checked before use (function_exists, class_exists, method_exists): no constraint */
    public array $guarded = [];
    public int $errors = 0;

    private static ?Parser $parser = null;

    public static function parse(string $code, ?self $into = null): self
    {
        $out = $into ?? new self();
        self::$parser ??= (new ParserFactory())->createForNewestSupportedVersion();
        $errors = new Collecting();
        $ast = self::$parser->parse($code, $errors);
        if (null === $ast) {
            ++$out->errors;

            return $out;
        }
        if ($errors->hasErrors()) {
            ++$out->errors;
        }
        $traverser = new NodeTraverser(new NameResolver(null, ['replaceNodes' => true]));
        $ast = $traverser->traverse($ast);
        $out->collect($ast);

        return $out;
    }

    /** @param array<Node> $ast */
    private function collect(array $ast): void
    {
        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($ast, Node\Stmt\Function_::class) as $f) {
            $this->functions[strtolower($f->namespacedName?->toString() ?? $f->name->toString())] = self::arity($f->params);
        }
        foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $c) {
            if (null === $c->name) {
                continue;
            }
            $class = strtolower($c->namespacedName?->toString() ?? $c->name->toString());
            $parent = $c instanceof Node\Stmt\Class_ && null !== $c->extends ? strtolower($c->extends->toString()) : null;
            $this->classes[$class] = $parent;
            foreach ($c->getTraitUses() as $use) {
                foreach ($use->traits as $t) {
                    $this->traits[$class][] = strtolower($t->toString());
                }
            }
            if (null !== $parent) {
                $this->usedClasses[$parent] = ($this->usedClasses[$parent] ?? 0) + 1;
            }
            foreach ($c instanceof Node\Stmt\Class_ ? $c->implements : [] as $i) {
                $this->usedClasses[strtolower($i->toString())] = ($this->usedClasses[strtolower($i->toString())] ?? 0) + 1;
            }
            foreach ($c->getMethods() as $m) {
                [$req, $total] = self::arity($m->params);
                $this->methods[$class.'::'.strtolower($m->name->toString())] = [$req, $total, null !== $m->returnType];
            }
            // what a class calls on itself: its own methods, or those it inherits (from Dolibarr)
            foreach ($finder->find($c->stmts, static fn (Node $n) => $n instanceof Node\Expr\MethodCall && $n->var instanceof Node\Expr\Variable && 'this' === $n->var->name && $n->name instanceof Node\Identifier) as $call) {
                $k = $class.'::'.strtolower($call->name->toString());
                $this->usedMethods[$k] = ($this->usedMethods[$k] ?? 0) + 1;
            }
            // parent::x() — a method of the parent class
            if (null !== $parent) {
                foreach ($finder->find($c->stmts, static fn (Node $n) => $n instanceof Node\Expr\StaticCall && $n->class instanceof Node\Name && 'parent' === strtolower($n->class->toString()) && $n->name instanceof Node\Identifier) as $call) {
                    $k = $parent.'::'.strtolower($call->name->toString());
                    $this->usedMethods[$k] = ($this->usedMethods[$k] ?? 0) + 1;
                }
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Expr\FuncCall::class) as $call) {
            if (!$call->name instanceof Node\Name) {
                continue;
            }
            $name = strtolower($call->name->toString());
            $this->calls[$name] = ($this->calls[$name] ?? 0) + 1;
            // if (function_exists('x')) …: the module copes without it
            if (\in_array($name, ['function_exists', 'class_exists', 'method_exists', 'is_callable'], true)) {
                foreach ($call->args as $a) {
                    if ($a instanceof Node\Arg && $a->value instanceof Node\Scalar\String_) {
                        $this->guarded[strtolower(ltrim($a->value->value, '\\'))] = true;
                    }
                }
            }
            // dol_include_once('/core/lib/x.lib.php'), dol_buildpath('/x/…') of a file of Dolibarr
            if (\in_array($name, ['dol_include_once', 'include_once', 'require_once'], true) && isset($call->args[0]) && $call->args[0] instanceof Node\Arg && $call->args[0]->value instanceof Node\Scalar\String_) {
                $this->file($call->args[0]->value->value);
            }
        }
        foreach ($finder->find($ast, static fn (Node $n) => $n instanceof Node\Expr\New_ || $n instanceof Node\Expr\StaticCall || $n instanceof Node\Expr\ClassConstFetch || $n instanceof Node\Expr\Instanceof_ || $n instanceof Node\Expr\StaticPropertyFetch) as $n) {
            if (!$n->class instanceof Node\Name) {
                continue;
            }
            $class = strtolower($n->class->toString());
            if (\in_array($class, ['self', 'static', 'parent'], true)) {
                continue;
            }
            $this->usedClasses[$class] = ($this->usedClasses[$class] ?? 0) + 1;
            if ($n instanceof Node\Expr\StaticCall && $n->name instanceof Node\Identifier) {
                $k = $class.'::'.strtolower($n->name->toString());
                $this->usedMethods[$k] = ($this->usedMethods[$k] ?? 0) + 1;
            }
        }
        // include DOL_DOCUMENT_ROOT.'/core/lib/x.lib.php'
        foreach ($finder->findInstanceOf($ast, Node\Expr\Include_::class) as $inc) {
            $e = $inc->expr;
            if ($e instanceof Node\Expr\BinaryOp\Concat && $e->left instanceof Node\Expr\ConstFetch && 'dol_document_root' === strtolower($e->left->name->toString()) && $e->right instanceof Node\Scalar\String_) {
                $this->file($e->right->value);
            }
        }
    }

    private function file(string $path): void
    {
        $path = ltrim($path, '/');
        if (preg_match('#^[a-z0-9_./-]+\.php$#i', $path) && !str_contains($path, '..')) {
            $this->files[$path] = ($this->files[$path] ?? 0) + 1;
        }
    }

    /**
     * @param array<Node\Param> $params
     *
     * @return array{0: int, 1: int} required, total (a variadic counts as many)
     */
    private static function arity(array $params): array
    {
        $req = 0;
        foreach ($params as $p) {
            if (null === $p->default && !$p->variadic) {
                ++$req;
            }
            if ($p->variadic) {
                return [$req, 255];
            }
        }

        return [$req, \count($params)];
    }
}

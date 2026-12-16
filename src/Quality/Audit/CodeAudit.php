<?php

namespace App\Quality\Audit;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * The audit of the code of a module (RM4123), read with a real parser — never executed.
 *
 * The good practices of Dolibarr (App\Analysis\CodeRules), and the way the values of the request
 * travel: inside each function, a value read from the request (GETPOST with a filter that lets quotes
 * or HTML through, $_GET, $_POST…) is followed through assignments and concatenations until it is
 * made safe (escape(), a cast to a number, dol_escape_htmltag()…) or reaches a place where it is
 * dangerous: an SQL query, what is printed, an include, unserialize(). Each finding has its file and
 * line, for a human to judge: an analysis of the code, not a proof.
 */
final class CodeAudit
{
    /** rule => [label, family, severity, weight] */
    public const RULES = [
        'sql_injection' => ['Requêtes SQL sans valeur de la requête non échappée', 'sécurité', 'critique', 5],
        'xss' => ['Affichage sans valeur de la requête non échappée', 'sécurité', 'important', 3],
        'include_param' => ['Pas d\'inclusion de fichier choisie par la requête', 'sécurité', 'critique', 5],
        'unserialize' => ['Pas d\'unserialize() d\'une valeur de la requête', 'sécurité', 'critique', 4],
        'dangerous' => ['Pas d\'exécution de code ou de commandes', 'sécurité', 'important', 3],
        'superglobals' => ['Paramètres lus par GETPOST', 'sécurité', 'mineur', 2],
        'csrf' => ['Jeton anti-CSRF dans les formulaires', 'sécurité', 'important', 2],
        'rights' => ['Droits vérifiés dans les pages', 'sécurité', 'important', 3],
        'public_post' => ['Page publique sans vérification CSRF qui traite un envoi', 'sécurité', 'important', 2],
        'hooks_return' => ['Hooks qui renvoient une valeur', 'robustesse', 'important', 2],
        'triggers_return' => ['Triggers qui renvoient un entier', 'robustesse', 'important', 2],
        'debug' => ['Pas de code de mise au point', 'robustesse', 'mineur', 1],
        'module_number' => ['Numéro de module choisi (pas celui du ModuleBuilder)', 'robustesse', 'important', 2],
        'module_install' => ['Activation qui crée ce que le module déclare (init() appelle _init())', 'robustesse', 'important', 2],
        'module_remove' => ['Désactivation qui nettoie (remove() appelle _remove())', 'robustesse', 'important', 2],
        'langs' => ['Traductions chargées', 'robustesse', 'mineur', 1],
        'vulnerable_libs' => ['Librairies embarquées sans vulnérabilité connue', 'sécurité', 'critique', 4],
        'sql_prefix' => ['Tables créées avec le préfixe llx_', 'paquet', 'important', 2],
        'translations' => ['Textes traduits présents dans les fichiers de langue', 'paquet', 'mineur', 1],
        'core_copies' => ['Pas de fichier du cœur copié tel quel', 'entretien', 'mineur', 1],
        'php_removed' => ['Rien de ce que PHP a retiré', 'compatibilité PHP', 'critique', 4],
        'php_deprecated' => ['Rien de ce que PHP rend obsolète', 'compatibilité PHP', 'mineur', 1],
    ];

    /** rules counted by the share of places that respect them, not all or nothing */
    private const RATIO = ['translations'];

    /** GETPOST filters that leave nothing dangerous for SQL (no quote) */
    private const SQL_SAFE_FILTERS = ['int', 'intcomma', 'az09', 'aZ', 'aZ09', 'aZ09arobase', 'aZ09comma'];
    /** GETPOST filters that let HTML through */
    private const HTML_UNSAFE_FILTERS = ['none', 'restricthtml', 'restricthtmlallowunvalid', 'restricthtmlallowclass', 'restricthtmlallowlinkscript', 'alphawithlgt', 'array'];
    private const SQL_SANITIZERS = ['escape', 'escapeforlike', 'sanitize', 'idate', 'jdate', 'encrypt', 'decrypt'];
    /** functions whose result carries the taint of their arguments */
    private const PASSTHROUGH = ['trim', 'ltrim', 'rtrim', 'strtolower', 'strtoupper', 'ucfirst', 'str_replace', 'sprintf', 'substr', 'implode', 'join', 'urldecode', 'base64_decode', 'stripslashes', 'nl2br', 'dol_trunc', 'preg_replace'];

    /** @var list<array{rule: string, file: string, line: int, message: string}> */
    public array $findings = [];
    /** @var array<string, array{ok: int, ko: int}> */
    public array $checks = [];
    /** @var list<string> pages reachable without being signed in (NOLOGIN) */
    public array $publicPages = [];
    public int $files = 0;
    public int $errors = 0;
    /** @var array<string, array{file: string, line: int}> the keys it translates ($langs->trans('Key')) => first place (RM4135) */
    public array $transKeys = [];
    /** @var array{below: ?string, removed: array<string, string>, deprecated: array<string, string>} what of PHP it needs gone (RM4135) */
    public array $php = ['below' => null, 'removed' => [], 'deprecated' => []];

    private bool $translates = false;
    private bool $loadsLangs = false;
    private ?array $firstTrans = null;
    private static ?Parser $parser = null;

    /** One file of the module, $rel: its path in the directory of the module. */
    public function file(string $rel, string $code): void
    {
        self::$parser ??= (new ParserFactory())->createForNewestSupportedVersion();
        $errors = new Collecting();
        $ast = self::$parser->parse($code, $errors);
        ++$this->files;
        if (null === $ast) {
            ++$this->errors;

            return;
        }
        $finder = new NodeFinder();
        $isPage = (!str_contains($rel, '/') || str_starts_with($rel, 'admin/') || str_starts_with($rel, 'public/')) && !preg_match('/^(config|conf)[^\/]*\.php$|\.inc\.php$|\.lib\.php$|\.class\.php$/i', basename($rel));
        $loadsMain = [] !== $finder->find($ast, static fn (Node $n) => $n instanceof Node\Expr\Include_ && str_contains(self::literal($n->expr), 'main.inc.php'));
        // a page shows something (a file of configuration included by the pages does not)
        $isPage = $isPage && [] !== $finder->find($ast, static fn (Node $n) => $n instanceof Node\Stmt\Echo_ || $n instanceof Node\Expr\Print_ || $n instanceof Node\Stmt\InlineHTML
            || ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && \in_array(strtolower($n->name->toString()), ['llxheader', 'top_htmlhead', 'top_httphead'], true)));
        $defines = [];
        foreach ($finder->find($ast, static fn (Node $n) => $n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && 'define' === strtolower($n->name->toString())) as $d) {
            if (isset($d->args[0]) && $d->args[0] instanceof Node\Arg && $d->args[0]->value instanceof Node\Scalar\String_) {
                $defines[strtoupper($d->args[0]->value->value)] = true;
            }
        }
        if ($isPage && $loadsMain && isset($defines['NOLOGIN'])) {
            $this->publicPages[] = $rel;
        }

        // the values of the request, followed function by function
        $taint = new class($this, $rel) extends NodeVisitorAbstract {
            /** @var list<array<string, array{sql: bool, html: bool}>> */
            private array $scopes = [[]];

            public function __construct(private readonly CodeAudit $audit, private readonly string $rel)
            {
            }

            public function enterNode(Node $node)
            {
                if ($node instanceof Node\FunctionLike && !$node instanceof Node\Expr\ArrowFunction) {
                    $this->scopes[] = [];

                    return null;
                }
                $vars = &$this->scopes[\count($this->scopes) - 1];
                if ($node instanceof Node\Expr\Assign || $node instanceof Node\Expr\AssignOp\Concat) {
                    $name = CodeAudit::varName($node->var);
                    if (null !== $name) {
                        $t = $this->audit->taint($node->expr, $vars);
                        $vars[$name] = $node instanceof Node\Expr\AssignOp\Concat && isset($vars[$name])
                            ? ['sql' => $vars[$name]['sql'] || $t['sql'], 'html' => $vars[$name]['html'] || $t['html']] : $t;
                    }
                } elseif ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier && \in_array(strtolower($node->name->toString()), ['query', 'execute', 'getrows', 'fetch_object'], true) && isset($node->args[0]) && $node->args[0] instanceof Node\Arg) {
                    if ('fetch_object' !== strtolower($node->name->toString())) {
                        $this->audit->sink('sql_injection', $this->rel, $node, $this->audit->taint($node->args[0]->value, $vars)['sql'], 'une valeur de la requête entre dans une requête SQL sans être échappée ($db->escape(), (int)…)');
                    }
                } elseif ($node instanceof Node\Stmt\Echo_ || $node instanceof Node\Expr\Print_) {
                    $exprs = $node instanceof Node\Stmt\Echo_ ? $node->exprs : [$node->expr];
                    $bad = false;
                    foreach ($exprs as $e) {
                        $bad = $bad || $this->audit->taint($e, $vars)['html'];
                    }
                    $this->audit->sink('xss', $this->rel, $node, $bad, 'une valeur de la requête est affichée sans être échappée (dol_escape_htmltag()…)');
                } elseif ($node instanceof Node\Expr\Include_) {
                    $t = $this->audit->taint($node->expr, $vars);
                    $this->audit->sink('include_param', $this->rel, $node, $t['sql'] || $t['html'], 'un fichier inclus dépend d\'une valeur de la requête');
                } elseif ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && 'unserialize' === strtolower($node->name->toString()) && isset($node->args[0]) && $node->args[0] instanceof Node\Arg) {
                    $t = $this->audit->taint($node->args[0]->value, $vars);
                    $this->audit->sink('unserialize', $this->rel, $node, $t['sql'] || $t['html'], 'unserialize() d\'une valeur de la requête : des objets arbitraires peuvent être créés');
                }

                return null;
            }

            public function leaveNode(Node $node)
            {
                if ($node instanceof Node\FunctionLike && !$node instanceof Node\Expr\ArrowFunction) {
                    array_pop($this->scopes);
                }

                return null;
            }
        };
        (new NodeTraverser($taint))->traverse($ast);

        // what PHP removed or deprecated (RM4135)
        $php = PhpVersionCheck::check($ast);
        foreach (['removed' => 'php_removed', 'deprecated' => 'php_deprecated'] as $kind => $rule) {
            $these = array_values(array_filter($php, static fn ($p) => $kind === $p['kind']));
            $this->checks[$rule] ??= ['ok' => 0, 'ko' => 0];
            ++$this->checks[$rule][[] === $these ? 'ok' : 'ko'];
            foreach ($these as $p) {
                $this->php[$kind][$p['what']] = $p['version'];
                if (\count($this->findings) < 300) {
                    $this->findings[] = ['rule' => $rule, 'file' => $rel, 'line' => $p['line'], 'message' => sprintf('%s : %s en PHP %s%s', $p['what'], 'removed' === $kind ? 'retiré' : 'obsolète', $p['version'], '' !== $p['instead'] ? ' — '.$p['instead'] : '')];
                }
            }
        }

        // the request read directly
        $super = $finder->find($ast, static fn (Node $n) => $n instanceof Node\Expr\ArrayDimFetch && $n->var instanceof Node\Expr\Variable && \in_array($n->var->name, ['_GET', '_POST', '_REQUEST'], true));
        $this->check('superglobals', $rel, $super[0] ?? null, [] === $super, 'paramètre lu dans $_GET/$_POST/$_REQUEST au lieu de GETPOST()');

        // running code or commands, debugging left over
        $danger = $finder->find($ast, static fn (Node $n) => $n instanceof Node\Expr\Eval_ || $n instanceof Node\Expr\ShellExec
            || ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && \in_array(strtolower($n->name->toString()), ['exec', 'shell_exec', 'system', 'passthru', 'popen', 'proc_open', 'pcntl_exec', 'assert'], true)));
        $this->check('dangerous', $rel, $danger[0] ?? null, [] === $danger, 'exécution de code ou de commande (eval, exec, system…)');
        $debug = $finder->find($ast, static fn (Node $n) => $n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && ('var_dump' === strtolower($n->name->toString())
            || ('print_r' === strtolower($n->name->toString()) && \count($n->args) < 2)));
        $this->check('debug', $rel, $debug[0] ?? null, [] === $debug, 'var_dump() ou print_r() laissé dans le code');

        // forms sent by POST carry the token
        $html = implode("\n", array_map(static fn ($n) => $n instanceof Node\Stmt\InlineHTML ? $n->value : (string) $n->value, $finder->find($ast, static fn (Node $n) => $n instanceof Node\Stmt\InlineHTML || $n instanceof Node\Scalar\String_)));
        if (preg_match('/<form\b[^>]*method\s*=\s*["\']?post/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            $token = (bool) preg_match('/name\s*=\s*["\']token/i', $html) || [] !== $finder->find($ast, static fn (Node $n) => $n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && \in_array(strtolower($n->name->toString()), ['newtoken', 'currenttoken'], true));
            $this->check('csrf', $rel, null, $token, 'formulaire envoyé en POST sans jeton (newToken())');
        }

        // pages that load Dolibarr check the rights of the user
        if ($isPage && $loadsMain && !isset($defines['NOLOGIN'])) {
            $rights = [] !== $finder->find($ast, static fn (Node $n) => ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && \in_array(strtolower($n->name->toString()), ['restrictedarea', 'accessforbidden', 'ismodenabled'], true))
                || ($n instanceof Node\Expr\MethodCall && $n->name instanceof Node\Identifier && \in_array(strtolower($n->name->toString()), ['hasright', 'haspermission'], true))
                || ($n instanceof Node\Expr\PropertyFetch && $n->name instanceof Node\Identifier && \in_array($n->name->toString(), ['rights', 'admin'], true)));
            $this->check('rights', $rel, null, $rights, 'page sans vérification des droits de l\'utilisateur');
        }
        // a public page that handles a POST without the CSRF check
        if ($isPage && isset($defines['NOCSRFCHECK']) && isset($defines['NOLOGIN'])) {
            $post = [] !== $finder->find($ast, static fn (Node $n) => $n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name && 'getpost' === strtolower($n->name->toString()) && isset($n->args[0]) && $n->args[0] instanceof Node\Arg && $n->args[0]->value instanceof Node\Scalar\String_ && 'action' === $n->args[0]->value->value);
            $this->check('public_post', $rel, null, !$post, 'page publique qui désactive la vérification CSRF (NOCSRFCHECK) et traite une action');
        }

        // hooks return a value; runTrigger returns an integer on every path
        if (preg_match('#(^|/)class/actions_[^/]+\.class\.php$#i', $rel)) {
            foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassMethod::class) as $m) {
                // a hook: ($parameters, &$object, &$action, $hookmanager)
                $hook = \count($m->params) >= 3 && ('parameters' === ($m->params[0]->var instanceof Node\Expr\Variable ? $m->params[0]->var->name : '') || $m->params[2]->byRef);
                if ($m->isPublic() && !str_starts_with($m->name->toString(), '__') && null !== $m->stmts && $hook) {
                    $this->check('hooks_return', $rel, $m, self::returnsValue($m), 'méthode de hook '.$m->name->toString().'() sans valeur de retour');
                }
            }
        }
        if (preg_match('#(^|/)core/triggers/interface_[^/]+\.class\.php$#i', $rel)) {
            foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassMethod::class) as $m) {
                if ('runtrigger' === strtolower($m->name->toString()) && null !== $m->stmts) {
                    $this->check('triggers_return', $rel, $m, self::returnsValue($m), 'runTrigger() ne renvoie pas un entier sur tous ses chemins');
                }
            }
        }

        // the descriptor of the module: its number, what its activation and deactivation do
        if (preg_match('#(^|/)core/modules/mod[^/]+\.class\.php$#i', $rel)) {
            $this->descriptor($rel, $finder, $ast);
        }

        // translations used, files of translation loaded
        foreach ($finder->find($ast, static fn (Node $n) => $n instanceof Node\Expr\MethodCall && $n->var instanceof Node\Expr\Variable && 'langs' === $n->var->name && $n->name instanceof Node\Identifier) as $call) {
            $name = strtolower($call->name->toString());
            if (\in_array($name, ['trans', 'transnoentities', 'transnoentitiesnoconv'], true) && isset($call->args[0]) && $call->args[0] instanceof Node\Arg && $call->args[0]->value instanceof Node\Scalar\String_) {
                $this->transKeys[$call->args[0]->value->value] ??= ['file' => $rel, 'line' => $call->getStartLine()];
            }
            if ('trans' === $name && !$this->translates) {
                $this->translates = true;
                $this->firstTrans = ['file' => $rel, 'line' => $call->getStartLine()];
            }
            $this->loadsLangs = $this->loadsLangs || \in_array($name, ['load', 'loadlangs'], true);
        }
    }

    /** Number left by the ModuleBuilder in the descriptor it generates, to be replaced by a reserved one. */
    public const BUILDER_NUMBER = 500000;

    /**
     * The descriptor of a module (a class of DolibarrModules): a number of its own, init() and remove()
     * that, when the module overrides them, still call _init() / _remove() — what creates and removes the
     * menus, permissions, constants and tables the module declares — and return their result.
     *
     * @param Node[] $ast
     */
    private function descriptor(string $rel, NodeFinder $finder, array $ast): void
    {
        foreach ($finder->findInstanceOf($ast, Node\Stmt\Class_::class) as $class) {
            if (null === $class->extends || 'dolibarrmodules' !== strtolower($class->extends->getLast())) {
                continue;
            }
            $numero = $finder->findFirst($class->stmts, static fn (Node $n) => $n instanceof Node\Expr\Assign && $n->var instanceof Node\Expr\PropertyFetch
                && $n->var->var instanceof Node\Expr\Variable && 'this' === $n->var->var->name && $n->var->name instanceof Node\Identifier && 'numero' === $n->var->name->toString());
            if ($numero instanceof Node\Expr\Assign) {
                $value = $numero->expr instanceof Node\Scalar\Int_ ? $numero->expr->value : ($numero->expr instanceof Node\Scalar\String_ && ctype_digit($numero->expr->value) ? (int) $numero->expr->value : null);
                if (null !== $value) {
                    $this->check('module_number', $rel, $numero, self::BUILDER_NUMBER !== $value && $value > 0, self::BUILDER_NUMBER === $value
                        ? 'numéro 500000 laissé par le ModuleBuilder : à remplacer par un numéro réservé (liste des numéros de modules du wiki)'
                        : 'numéro de module nul ou négatif');
                }
            }
            foreach (['init' => ['module_install', '_init'], 'remove' => ['module_remove', '_remove']] as $method => [$rule, $inner]) {
                $m = $class->getMethod($method);
                if (null === $m || null === $m->stmts) {
                    continue; // the method of DolibarrModules: nothing to say
                }
                // $this->_init(…), or parent::init(…) which calls it
                $calls = null !== $finder->findFirst($m->stmts, static fn (Node $n) => ($n instanceof Node\Expr\MethodCall && $n->name instanceof Node\Identifier && $inner === strtolower($n->name->toString()))
                    || ($n instanceof Node\Expr\StaticCall && $n->class instanceof Node\Name && 'parent' === strtolower($n->class->toString()) && $n->name instanceof Node\Identifier && \in_array(strtolower($n->name->toString()), [$method, $inner], true)));
                $this->check($rule, $rel, $m, $calls && self::returnsValue($m), $calls
                    ? $method.'() ne renvoie pas le résultat de '.$inner.'()'
                    : $method.'() n\'appelle pas '.$inner.'() : '.('init' === $method ? 'menus, droits, constantes et tables déclarés ne sont pas créés' : 'menus, droits et constantes restent après la désactivation'));
            }
        }
    }

    /** What is left once all the files are read. */
    public function finish(): void
    {
        // the first version of PHP it cannot run on: the earliest that removed something it uses
        $this->php['below'] = [] !== $this->php['removed'] ? array_reduce(array_values($this->php['removed']), static fn ($m, $v) => null === $m || version_compare($v, $m, '<') ? $v : $m) : null;
        if ($this->translates) {
            $this->checks['langs'] = $this->loadsLangs ? ['ok' => 1, 'ko' => 0] : ['ok' => 0, 'ko' => 1];
            if (!$this->loadsLangs && null !== $this->firstTrans) {
                $this->findings[] = ['rule' => 'langs', 'file' => $this->firstTrans['file'], 'line' => $this->firstTrans['line'], 'message' => 'des textes traduits ($langs->trans()) sans fichier de langue chargé'];
            }
        }
        usort($this->findings, static fn ($a, $b) => [self::RULES[$b['rule']][3], $a['file'], $a['line']] <=> [self::RULES[$a['rule']][3], $b['file'], $b['line']]);
    }

    /**
     * The share of the weight of the rules that apply which are met, by family, 0-100.
     *
     * @return array<string, ?int> family => score (null: no rule of the family applies)
     */
    public function scores(): array
    {
        $total = $met = [];
        foreach (self::RULES as $rule => [, $family, , $weight]) {
            if (!isset($this->checks[$rule]) || 0 === $this->checks[$rule]['ok'] + $this->checks[$rule]['ko']) {
                continue;
            }
            $total[$family] = ($total[$family] ?? 0) + $weight;
            $c = $this->checks[$rule];
            $met[$family] = ($met[$family] ?? 0) + (\in_array($rule, self::RATIO, true) ? $weight * $c['ok'] / ($c['ok'] + $c['ko']) : (0 === $c['ko'] ? $weight : 0));
        }
        $out = [];
        foreach (array_unique(array_column(self::RULES, 1)) as $family) {
            $out[$family] = isset($total[$family]) ? (int) round(100 * $met[$family] / $total[$family]) : null;
        }

        return $out;
    }

    /**
     * Whether an expression carries a value of the request, unsafe for SQL, for HTML.
     *
     * @param array<string, array{sql: bool, html: bool}> $vars
     *
     * @return array{sql: bool, html: bool}
     */
    public function taint(Node\Expr $e, array $vars): array
    {
        $none = ['sql' => false, 'html' => false];
        $or = static fn (array ...$ts) => ['sql' => \in_array(true, array_column($ts, 'sql'), true), 'html' => \in_array(true, array_column($ts, 'html'), true)];
        switch (true) {
            case $e instanceof Node\Expr\Variable:
                return \is_string($e->name) ? ($vars[$e->name] ?? $none) : $none;
            case $e instanceof Node\Expr\ArrayDimFetch:
                if ($e->var instanceof Node\Expr\Variable && \in_array($e->var->name, ['_GET', '_POST', '_REQUEST', '_COOKIE'], true)) {
                    return ['sql' => true, 'html' => true];
                }

                return null !== ($n = self::varName($e)) && isset($vars[$n]) ? $vars[$n] : $this->taint($e->var, $vars);
            case $e instanceof Node\Expr\PropertyFetch:
                return null !== ($n = self::varName($e)) && isset($vars[$n]) ? $vars[$n] : $none;
            case $e instanceof Node\Expr\BinaryOp\Concat:
                return $or($this->taint($e->left, $vars), $this->taint($e->right, $vars));
            case $e instanceof Node\Scalar\InterpolatedString:
                return $or($none, ...array_map(fn ($p) => $p instanceof Node\Expr ? $this->taint($p, $vars) : $none, $e->parts));
            case $e instanceof Node\Expr\Ternary:
                return $or(null !== $e->if ? $this->taint($e->if, $vars) : $this->taint($e->cond, $vars), $this->taint($e->else, $vars));
            case $e instanceof Node\Expr\BinaryOp\Coalesce:
                return $or($this->taint($e->left, $vars), $this->taint($e->right, $vars));
            case $e instanceof Node\Expr\Cast\Int_ || $e instanceof Node\Expr\Cast\Double || $e instanceof Node\Expr\Cast\Bool_:
                return $none;
            case $e instanceof Node\Expr\MethodCall:
                $m = $e->name instanceof Node\Identifier ? strtolower($e->name->toString()) : '';
                if (\in_array($m, self::SQL_SANITIZERS, true)) {
                    return ['sql' => false, 'html' => $or($none, ...array_map(fn ($a) => $a instanceof Node\Arg ? $this->taint($a->value, $vars) : $none, $e->args))['html']];
                }

                return $none;
            case $e instanceof Node\Expr\FuncCall:
                if (!$e->name instanceof Node\Name) {
                    return $none;
                }
                $f = strtolower($e->name->toString());
                if (\in_array($f, ['getpost', 'getpostisarray'], true)) {
                    $filter = isset($e->args[1]) && $e->args[1] instanceof Node\Arg && $e->args[1]->value instanceof Node\Scalar\String_ ? $e->args[1]->value->value : 'alphanohtml';

                    return ['sql' => !\in_array($filter, self::SQL_SAFE_FILTERS, true), 'html' => \in_array($filter, self::HTML_UNSAFE_FILTERS, true)];
                }
                $args = $or($none, ...array_map(fn ($a) => $a instanceof Node\Arg ? $this->taint($a->value, $vars) : $none, $e->args));
                if (\in_array($f, self::PASSTHROUGH, true)) {
                    return $args;
                }

                // any other function: its result is taken as a new value (fewer false alarms than certainty)
                return $none;
            default:
                return $none;
        }
    }

    /** A result found outside the PHP files (the package, the history: RM4135). */
    public function external(string $rule, bool $ok, string $file = '', int $line = 1, string $message = ''): void
    {
        $this->check($rule, $file, null, $ok, $message);
        if (!$ok && '' !== $file && $line > 1) {
            $this->findings[\count($this->findings) - 1]['line'] = $line;
        }
    }

    /** A place where a value may be dangerous: met, or not (a finding). */
    public function sink(string $rule, string $rel, Node $node, bool $bad, string $message): void
    {
        $this->check($rule, $rel, $node, !$bad, $message);
    }

    /** « $x », « $x['a'] », « $this->x » as a name to follow, null for anything else */
    public static function varName(Node\Expr $e): ?string
    {
        if ($e instanceof Node\Expr\Variable && \is_string($e->name)) {
            return $e->name;
        }
        if ($e instanceof Node\Expr\ArrayDimFetch && null !== ($base = self::varName($e->var))) {
            return $base.'['.($e->dim instanceof Node\Scalar\String_ || $e->dim instanceof Node\Scalar\Int_ ? $e->dim->value : '?').']';
        }
        if ($e instanceof Node\Expr\PropertyFetch && null !== ($base = self::varName($e->var)) && $e->name instanceof Node\Identifier) {
            return $base.'->'.$e->name->toString();
        }

        return null;
    }

    private function check(string $rule, string $rel, ?Node $node, bool $ok, string $message): void
    {
        $this->checks[$rule] ??= ['ok' => 0, 'ko' => 0];
        ++$this->checks[$rule][$ok ? 'ok' : 'ko'];
        if (!$ok && \count($this->findings) < 300) {
            $this->findings[] = ['rule' => $rule, 'file' => $rel, 'line' => $node?->getStartLine() ?? 1, 'message' => $message];
        }
    }

    private static function returnsValue(Node\Stmt\ClassMethod $m): bool
    {
        $returns = (new NodeFinder())->find($m->stmts ?? [], static fn (Node $n) => $n instanceof Node\Stmt\Return_ || $n instanceof Node\FunctionLike);
        $own = array_filter($returns, static fn ($n) => $n instanceof Node\Stmt\Return_);
        if ([] === $own) {
            return false;
        }
        foreach ($own as $r) {
            if (null === $r->expr) {
                return false;
            }
        }

        return self::endsWithReturn($m->stmts ?? []);
    }

    /** Every path through these statements ends with a return (or a throw). @param array<Node\Stmt> $stmts */
    private static function endsWithReturn(array $stmts): bool
    {
        $last = end($stmts);

        return match (true) {
            false === $last => false,
            $last instanceof Node\Stmt\Return_ => true,
            $last instanceof Node\Stmt\Expression && $last->expr instanceof Node\Expr\Throw_ => true,
            $last instanceof Node\Stmt\If_ => null !== $last->else && self::endsWithReturn($last->stmts) && self::endsWithReturn($last->else->stmts)
                && array_reduce($last->elseifs, static fn ($ok, $e) => $ok && self::endsWithReturn($e->stmts), true),
            $last instanceof Node\Stmt\TryCatch => self::endsWithReturn($last->stmts) && array_reduce($last->catches, static fn ($ok, $c) => $ok && self::endsWithReturn($c->stmts), true),
            default => false,
        };
    }

    private static function literal(Node\Expr $e): string
    {
        return match (true) {
            $e instanceof Node\Scalar\String_ => $e->value,
            $e instanceof Node\Expr\BinaryOp\Concat => self::literal($e->left).self::literal($e->right),
            default => '',
        };
    }
}

<?php

namespace App\Quality\Audit;

use PhpParser\Node;
use PhpParser\NodeFinder;

/**
 * What a file uses that PHP removed (a fatal error from that version on) or deprecated (a warning)
 * between PHP 7.0 and 8.5 (RM4135) — read in the syntax tree, never executed.
 */
final class PhpVersionCheck
{
    /** function => [removed or deprecated, version, what to use instead] */
    private const FUNCTIONS = [
        'each' => ['removed', '8.0', 'foreach'],
        'create_function' => ['removed', '8.0', 'une fonction anonyme'],
        'money_format' => ['removed', '8.0', 'NumberFormatter'],
        'get_magic_quotes_gpc' => ['removed', '8.0', 'rien : toujours faux'],
        'get_magic_quotes_runtime' => ['removed', '8.0', 'rien : toujours faux'],
        'restore_include_path' => ['removed', '8.0', 'ini_restore()'],
        'fgetss' => ['removed', '8.0', 'strip_tags(fgets())'],
        'image2wbmp' => ['removed', '8.0', 'imagewbmp()'],
        'hebrevc' => ['removed', '8.0', 'nl2br(hebrev())'],
        'convert_cyr_string' => ['removed', '8.0', 'mb_convert_encoding()'],
        'ezmlm_hash' => ['removed', '8.0', ''],
        'ldap_sort' => ['removed', '8.0', ''],
        'ereg' => ['removed', '7.0', 'preg_match()'],
        'eregi' => ['removed', '7.0', 'preg_match()'],
        'ereg_replace' => ['removed', '7.0', 'preg_replace()'],
        'eregi_replace' => ['removed', '7.0', 'preg_replace()'],
        'split' => ['removed', '7.0', 'explode() ou preg_split()'],
        'spliti' => ['removed', '7.0', 'preg_split()'],
        'mysql_connect' => ['removed', '7.0', 'mysqli ou $db'],
        'mysql_query' => ['removed', '7.0', 'mysqli ou $db'],
        'mysql_fetch_array' => ['removed', '7.0', 'mysqli ou $db'],
        'mysql_fetch_assoc' => ['removed', '7.0', 'mysqli ou $db'],
        'mysql_real_escape_string' => ['removed', '7.0', '$db->escape()'],
        'mysql_escape_string' => ['removed', '7.0', '$db->escape()'],
        'mcrypt_encrypt' => ['removed', '7.2', 'openssl_encrypt()'],
        'mcrypt_decrypt' => ['removed', '7.2', 'openssl_decrypt()'],
        'utf8_encode' => ['deprecated', '8.2', 'mb_convert_encoding()'],
        'utf8_decode' => ['deprecated', '8.2', 'mb_convert_encoding()'],
        'strftime' => ['deprecated', '8.1', 'dol_print_date() ou IntlDateFormatter'],
        'gmstrftime' => ['deprecated', '8.1', 'dol_print_date() ou IntlDateFormatter'],
        'date_sunrise' => ['deprecated', '8.1', 'date_sun_info()'],
        'date_sunset' => ['deprecated', '8.1', 'date_sun_info()'],
        'mhash' => ['deprecated', '8.1', 'hash()'],
        'strptime' => ['deprecated', '8.1', 'date_parse_from_format()'],
        'odbc_result_all' => ['deprecated', '8.1', ''],
        'mysqli_ping' => ['deprecated', '8.4', ''],
        'lcg_value' => ['deprecated', '8.4', 'random_int()'],
        'mt_rand' => ['ok', '', ''],
    ];
    /** constant => [removed or deprecated, version] */
    private const CONSTANTS = [
        'FILTER_SANITIZE_STRING' => ['deprecated', '8.1'],
        'FILTER_SANITIZE_STRIPPED' => ['deprecated', '8.1'],
        'FILTER_FLAG_SCHEME_REQUIRED' => ['removed', '8.0'],
        'FILTER_FLAG_HOST_REQUIRED' => ['removed', '8.0'],
        'E_STRICT' => ['deprecated', '8.4'],
    ];

    /**
     * @param array<Node> $ast
     *
     * @return list<array{kind: string, version: string, what: string, line: int, instead: string}>
     */
    public static function check(array $ast): array
    {
        $out = [];
        $finder = new NodeFinder();
        foreach ($finder->find($ast, static fn (Node $n) => $n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name) as $call) {
            $f = strtolower($call->name->toString());
            if (isset(self::FUNCTIONS[$f]) && 'ok' !== self::FUNCTIONS[$f][0]) {
                [$kind, $v, $instead] = self::FUNCTIONS[$f];
                $out[] = ['kind' => $kind, 'version' => $v, 'what' => $f.'()', 'line' => $call->getStartLine(), 'instead' => $instead];
            } elseif (str_starts_with($f, 'mysql_')) {
                $out[] = ['kind' => 'removed', 'version' => '7.0', 'what' => $f.'()', 'line' => $call->getStartLine(), 'instead' => 'mysqli ou $db'];
            } elseif (str_starts_with($f, 'mcrypt_')) {
                $out[] = ['kind' => 'removed', 'version' => '7.2', 'what' => $f.'()', 'line' => $call->getStartLine(), 'instead' => 'openssl_*()'];
            } elseif ('get_class' === $f && [] === $call->args) {
                $out[] = ['kind' => 'deprecated', 'version' => '8.3', 'what' => 'get_class() sans argument', 'line' => $call->getStartLine(), 'instead' => 'static::class'];
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Expr\ConstFetch::class) as $c) {
            $name = strtoupper($c->name->toString());
            if (isset(self::CONSTANTS[$name])) {
                $out[] = ['kind' => self::CONSTANTS[$name][0], 'version' => self::CONSTANTS[$name][1], 'what' => $name, 'line' => $c->getStartLine(), 'instead' => ''];
            }
        }
        // casts: (real) is gone, (boolean) (integer) (double) (binary) are deprecated in 8.5
        foreach ($finder->findInstanceOf($ast, Node\Expr\Cast::class) as $cast) {
            $kind = $cast->getAttribute('kind');
            $old = match (true) {
                $cast instanceof Node\Expr\Cast\Double && Node\Expr\Cast\Double::KIND_REAL === $kind => ['removed', '8.0', '(real)'],
                $cast instanceof Node\Expr\Cast\Double && Node\Expr\Cast\Double::KIND_DOUBLE === $kind => ['deprecated', '8.5', '(double)'],
                $cast instanceof Node\Expr\Cast\Int_ && Node\Expr\Cast\Int_::KIND_INTEGER === $kind => ['deprecated', '8.5', '(integer)'],
                $cast instanceof Node\Expr\Cast\Bool_ && Node\Expr\Cast\Bool_::KIND_BOOLEAN === $kind => ['deprecated', '8.5', '(boolean)'],
                $cast instanceof Node\Expr\Cast\String_ && Node\Expr\Cast\String_::KIND_BINARY === $kind => ['deprecated', '8.5', '(binary)'],
                default => null,
            };
            if (null !== $old) {
                $out[] = ['kind' => $old[0], 'version' => $old[1], 'what' => 'cast '.$old[2], 'line' => $cast->getStartLine(), 'instead' => '(float) (int) (bool) (string)'];
            }
        }
        foreach ($finder->findInstanceOf($ast, Node\Expr\ShellExec::class) as $n) {
            $out[] = ['kind' => 'deprecated', 'version' => '8.5', 'what' => 'opérateur `…`', 'line' => $n->getStartLine(), 'instead' => 'shell_exec()'];
        }
        // parameters: « Type $x = null » (implicitly nullable, 8.4), an optional one before a required one (8.0)
        foreach ($finder->findInstanceOf($ast, Node\FunctionLike::class) as $fn) {
            $params = $fn->getParams();
            foreach ($params as $i => $p) {
                if (null !== $p->type && !$p->type instanceof Node\NullableType && !$p->type instanceof Node\UnionType
                    && !($p->type instanceof Node\Identifier && \in_array(strtolower($p->type->toString()), ['mixed', 'null'], true))
                    && $p->default instanceof Node\Expr\ConstFetch && 'null' === strtolower($p->default->name->toString())) {
                    $out[] = ['kind' => 'deprecated', 'version' => '8.4', 'what' => 'paramètre implicitement nullable ($'.($p->var instanceof Node\Expr\Variable && \is_string($p->var->name) ? $p->var->name : '?').')', 'line' => $p->getStartLine(), 'instead' => '?Type'];
                }
                if (null !== $p->default && !$p->variadic && !($p->default instanceof Node\Expr\ConstFetch && 'null' === strtolower($p->default->name->toString()) && null !== $p->type)) {
                    foreach (\array_slice($params, $i + 1) as $next) {
                        if (null === $next->default && !$next->variadic) {
                            $out[] = ['kind' => 'deprecated', 'version' => '8.0', 'what' => 'paramètre optionnel avant un paramètre requis', 'line' => $p->getStartLine(), 'instead' => 'le rendre requis'];
                            break;
                        }
                    }
                }
            }
        }

        return $out;
    }
}

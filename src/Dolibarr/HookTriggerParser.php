<?php

namespace App\Dolibarr;

/**
 * What a module implements (RM3985), read in its PHP code without running it (tokenizer):
 * - hooks: the methods of class/actions_*.class.php with the signature of a hook
 *   ($parameters, &$object, &$action, $hookmanager);
 * - triggers: the codes its core/triggers/interface_*.class.php reacts to — `case 'ORDER_VALIDATE':`,
 *   `$action == 'ORDER_VALIDATE'`, `in_array($action, [...])`, or a method named after the code
 *   (orderValidate(), the module builder way).
 * Comments are ignored, and so are the untouched methods of the module builder template (a hook
 * that only returns 0, or still tests 'somecontext1').
 */
final class HookTriggerParser
{
    private const CODE = '[A-Z][A-Z0-9]*(?:_[A-Z0-9]+)+';
    private const NOT_TRIGGERS = ['runtrigger', 'getname', 'getdesc', 'getversion', '__construct'];

    /** @return list<string> hook methods actually implemented */
    public static function hooks(string $php): array
    {
        return array_keys(self::hookMethods($php));
    }

    /**
     * The hook methods actually implemented, with the contexts they test ($parameters['currentcontext']
     * or the list of $parameters['context']) and their line.
     *
     * @return array<string, array{contexts: list<string>, line: int, body: string}>
     */
    public static function hookMethods(string $php): array
    {
        $out = [];
        foreach (self::methods($php) as [$name, $params, $body, $line]) {
            if (!preg_match('/^\s*(?:array\s+)?\$parameters\b\s*,\s*(?:\??\w+\s+)?&?\s*\$object\b\s*,\s*(?:\??\w+\s+)?&?\s*\$action\b/i', $params)) {
                continue;
            }
            if (self::isTemplate($body)) {
                continue;
            }
            $out[$name] ??= ['contexts' => self::contexts($body), 'line' => $line, 'body' => $body];
        }

        return $out;
    }

    /**
     * The contexts a hook method tests: the words in quotes of the statements that read the context
     * (`in_array($parameters['currentcontext'], ['invoicecard', 'ordercard'])`, `$contexts = explode(':',
     * $parameters['context']); if (in_array('ordercard', $contexts))`).
     *
     * @return list<string>
     */
    public static function contexts(string $body): array
    {
        // the context: $parameters['currentcontext'], $parameters['context'], or a variable holding it ($contexts…)
        $ctx = '(?:\$parameters\s*\[\s*[\'"](?:current)?context[\'"]\s*\]|\$\w*context\w*)';
        $word = '[\'"]([a-z][a-z0-9_]{2,60})[\'"]';
        $out = [];
        $patterns = [
            "/$ctx\\s*[!=]==?\\s*$word/i",                                   // $ctx == 'invoicecard'
            "/$word\\s*[!=]==?\\s*$ctx/i",                                   // 'invoicecard' == $ctx
            "/in_array\\s*\\(\\s*$word\\s*,\\s*(?:$ctx|explode\\s*\\([^)]*context)/i", // in_array('invoicecard', $contexts)
            "/(?:strpos|stripos|str_contains)\\s*\\(\\s*$ctx\\s*,\\s*$word/i",   // strpos($parameters['context'], 'invoicecard')
            "/\\b\\w*context\\w*\\s*\\(\\s*\\\$parameters\\s*,\\s*$word/i",          // a helper: in_context($parameters, 'invoicecard')
        ];
        foreach ($patterns as $re) {
            if (preg_match_all($re, $body, $m)) {
                foreach ($m[1] as $w) {
                    $out[$w] = true;
                }
            }
        }
        // in_array($ctx, array('invoicecard', 'ordercard'))
        if (preg_match_all("/in_array\\s*\\(\\s*$ctx\\s*,\\s*(?:array\\s*\\(|\\[)([^\\])]*)/i", $body, $m)) {
            foreach ($m[1] as $list) {
                if (preg_match_all("/$word/i", $list, $w)) {
                    foreach ($w[1] as $x) {
                        $out[$x] = true;
                    }
                }
            }
        }
        $out = array_keys($out);
        sort($out);

        return $out;
    }

    /**
     * @param callable(string): bool $known whether a code (ORDER_VALIDATE) names a trigger of
     *                                      Dolibarr: tells a method orderValidate() from a helper
     *
     * @return list<string> trigger codes reacted to
     */
    public static function triggers(string $php, callable $known): array
    {
        $code = self::code($php);
        $out = [];
        $c = self::CODE;
        // a code counts only when its branch does something (the old module builder template lists
        // every code with a dol_syslog() only)
        if (preg_match_all("/\\bcase\\s+['\"]($c)['\"]\\s*:/", $code, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $i => [$t]) {
                if (!self::trivial(self::caseBody($code, $m[0][$i][1] + \strlen($m[0][$i][0])))) {
                    $out[$t] = true;
                }
            }
        }
        $conditions = [
            "/\\\$action\\s*===?\\s*['\"]($c)['\"]|['\"]($c)['\"]\\s*===?\\s*\\\$action/",
            '/in_array\\s*\\(\\s*\\$action\\s*,\\s*(?:array\\s*\\(|\\[)(.*?)[\\)\\]]/s',
        ];
        foreach ($conditions as $k => $re) {
            if (!preg_match_all($re, $code, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($m[0] as $i => [$text, $at]) {
                $codes = 0 === $k ? [$m[1][$i][0] ?: $m[2][$i][0]] : (preg_match_all("/['\"]($c)['\"]/", $m[1][$i][0], $l) ? $l[1] : []);
                $body = self::blockAfter($code, $at + \strlen($text));
                if (null !== $body && self::trivial($body)) {
                    continue;
                }
                foreach ($codes as $t) {
                    if ('' !== $t) {
                        $out[$t] = true;
                    }
                }
            }
        }
        // orderValidate(): the method named after the code, called by the trigger of the module builder
        foreach (self::methods($php) as [$name, , $body]) {
            if (\in_array(strtolower($name), self::NOT_TRIGGERS, true) || self::isTemplate($body)) {
                continue;
            }
            $t = strtoupper(preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $name));
            if (preg_match("/^$c\$/", $t) && $known($t)) {
                $out[$t] = true;
            }
        }
        $codes = array_keys($out);
        sort($codes);

        return $codes;
    }

    /** The statements of a case: after its label (and the labels that share them) up to the next case. */
    private static function caseBody(string $code, int $from): string
    {
        $rest = substr($code, $from);
        $rest = preg_replace('/^(\s*case\s+[^:]+:)+/', '', $rest);
        $depth = 0;
        $len = \strlen($rest);
        for ($i = 0; $i < $len; ++$i) {
            $ch = $rest[$i];
            if ('{' === $ch || '(' === $ch) {
                ++$depth;
            } elseif ('}' === $ch || ')' === $ch) {
                if (0 === $depth--) {
                    return substr($rest, 0, $i);
                }
            } elseif (0 === $depth && preg_match('/\G\b(case\s|default\s*:)/', $rest, $mm, 0, $i)) {
                return substr($rest, 0, $i);
            }
        }

        return $rest;
    }

    /** The block of the if whose condition contains $from: from the next "{" after the condition to its "}". */
    private static function blockAfter(string $code, int $from): ?string
    {
        // close the condition first (we are inside its parentheses)
        $depth = 0;
        $len = \strlen($code);
        for ($i = $from; $i < $len; ++$i) {
            if ('(' === $code[$i]) {
                ++$depth;
            } elseif (')' === $code[$i]) {
                if (0 === $depth--) {
                    break;
                }
            }
        }
        $k = $i + 1;
        while ($k < $len && (ctype_space($code[$k]) || ')' === $code[$k])) {
            ++$k; // the parentheses around the condition
        }
        if ($k >= $len || '{' !== $code[$k]) {
            return null; // not a block (a return, a ternary, a longer condition…): counted
        }
        $start = $k + 1;
        $depth = 1;
        for ($j = $start; $j < $len; ++$j) {
            if ('{' === $code[$j]) {
                ++$depth;
            } elseif ('}' === $code[$j] && 0 === --$depth) {
                return substr($code, $start, $j - $start);
            }
        }

        return null;
    }

    /** Statements that do nothing: logging, break, return 0. */
    private static function trivial(string $body): bool
    {
        $b = preg_replace('/dol_syslog\s*\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)\s*;/', '', $body);
        $b = preg_replace('/\b(break|return\s*0|return\s*1)\s*;/', '', (string) $b);

        return '' === trim((string) $b);
    }

    /** The code without its comments (their line breaks kept: the lines stay where they were). */
    public static function code(string $php): string
    {
        $out = '';
        foreach (@token_get_all($php) as $t) {
            if (\is_array($t)) {
                if (T_COMMENT === $t[0] || T_DOC_COMMENT === $t[0]) {
                    $out .= str_repeat("\n", substr_count($t[1], "\n")) ?: ' ';
                    continue;
                }
                $out .= $t[1];
            } else {
                $out .= $t;
            }
        }

        return $out;
    }

    /** @return list<array{string, string, string, int}> name, parameters, body (without comments), line */
    private static function methods(string $php): array
    {
        $tokens = @token_get_all($php);
        $n = \count($tokens);
        $out = [];
        for ($i = 0; $i < $n; ++$i) {
            if (!\is_array($tokens[$i]) || T_FUNCTION !== $tokens[$i][0]) {
                continue;
            }
            $j = $i + 1;
            while ($j < $n && \is_array($tokens[$j]) && T_WHITESPACE === $tokens[$j][0]) {
                ++$j;
            }
            if ($j < $n && '&' === $tokens[$j]) {
                ++$j;
                while ($j < $n && \is_array($tokens[$j]) && T_WHITESPACE === $tokens[$j][0]) {
                    ++$j;
                }
            }
            if ($j >= $n || !\is_array($tokens[$j]) || T_STRING !== $tokens[$j][0]) {
                continue; // a closure
            }
            $name = $tokens[$j][1];
            $line = (int) $tokens[$i][2];
            // the parameters: from "(" to the matching ")"
            while ($j < $n && '(' !== $tokens[$j]) {
                ++$j;
            }
            $depth = 0;
            $params = '';
            for (; $j < $n; ++$j) {
                $t = \is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
                if ('(' === $t) {
                    ++$depth;
                    if (1 === $depth) {
                        continue;
                    }
                } elseif (')' === $t && 0 === --$depth) {
                    break;
                }
                $params .= $t;
            }
            // the body: from "{" to the matching "}" (an abstract method has none)
            while ($j < $n && '{' !== $tokens[$j] && ';' !== $tokens[$j]) {
                ++$j;
            }
            if ($j >= $n || ';' === $tokens[$j]) {
                continue;
            }
            $depth = 0;
            $body = '';
            for (; $j < $n; ++$j) {
                $tok = $tokens[$j];
                $t = \is_array($tok) ? $tok[1] : $tok;
                if (\is_array($tok) && (T_COMMENT === $tok[0] || T_DOC_COMMENT === $tok[0])) {
                    continue;
                }
                if ('{' === $t || (\is_array($tok) && (T_CURLY_OPEN === $tok[0] || T_DOLLAR_OPEN_CURLY_BRACES === $tok[0]))) {
                    ++$depth;
                } elseif ('}' === $t && 0 === --$depth) {
                    break;
                }
                $body .= $t;
            }
            $out[] = [$name, $params, substr($body, 1), $line];
            $i = $j;
        }

        return $out;
    }

    /** An untouched method of the module builder template: does nothing. */
    private static function isTemplate(string $body): bool
    {
        $flat = preg_replace('/\s+/', '', $body);

        return str_contains($body, 'somecontext') || self::trivial($body) || \in_array($flat, ['', 'return0;', 'return1;', '$error=0;return0;'], true)
            || (bool) preg_match('/^(\$\w+=(0|\'\'|""|array\(\)|\[\]);)*(\$this->(results|resprints)=(array\(\)|\[\]|\'\'|"");)*return0;$/', $flat);
    }
}

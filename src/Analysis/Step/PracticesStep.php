<?php

namespace App\Analysis\Step;

use App\Analysis\AnalysisReport;
use App\Analysis\AnalysisStep;
use App\Analysis\ModuleSubject;
use App\Dolibarr\HookTriggerParser;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * The good practices of Dolibarr in the PHP code of a module (RM3986, App\Analysis\CodeRules), read
 * as text without the comments. Heuristics, kept narrow so as to point at real faults: each fault is
 * shown with its line, for a human to judge.
 */
#[AsTaggedItem(priority: 50)]
final class PracticesStep implements AnalysisStep
{
    public function analyse(ModuleSubject $subject, AnalysisReport $report): void
    {
        $translates = $loads = false;
        $firstTrans = null;
        foreach ($subject->phpFiles() as $f) {
            $php = $subject->read($f['url'], $f['path']);
            if ('' === $php) {
                continue;
            }
            ++$report->files;
            $code = HookTriggerParser::code($php);
            $at = static fn (int $offset) => $subject->link($f['url'], $f['path'], substr_count($code, "\n", 0, $offset) + 1);
            $first = static fn (string $re) => preg_match($re, $code, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : null;

            // request parameters read without GETPOST
            $o = $first('/\$_(GET|POST|REQUEST)\b/');
            $report->check('superglobals', null === $o, null !== $o ? $at($o) : null);

            // a value between quotes in SQL, concatenated raw: '".$value."'
            // (only in a statement that builds a query: $sql…, MAIN_DB_PREFIX, ->query(), with SQL words)
            if (preg_match('/\b(SELECT|UPDATE|INSERT|DELETE)\b/', $code)) {
                $o = null;
                if (preg_match_all('/\'"\s*\.\s*\$(?!db->|this->db->|now\b|tms\b|date\w*\b|\w*date\b)[A-Za-z_][\w]*(?:\[[^\]]*\]|->\w+)*\s*\.\s*"\'/', $code, $m, PREG_OFFSET_CAPTURE)) {
                    foreach ($m[0] as [, $pos]) {
                        $begin = strrpos(substr($code, 0, $pos), ';');
                        $end = strpos($code, ';', $pos);
                        $statement = substr($code, false === $begin ? 0 : $begin, (false === $end ? \strlen($code) : $end) - (false === $begin ? 0 : $begin));
                        if (preg_match('/\$sql\b|MAIN_DB_PREFIX|->query\s*\(/i', $statement) && preg_match('/\b(SELECT|UPDATE|INSERT|DELETE|WHERE|SET|VALUES|AND|OR)\b/', $statement)) {
                            $o = $pos;
                            break;
                        }
                    }
                }
                $report->check('sql_escape', null === $o, null !== $o ? $at($o) : null);
            }

            // forms sent by POST carry the token
            if (null !== ($o = $first('/<form\b[^>]*method\s*=\s*\\\\?["\']?post/i'))) {
                $report->check('csrf', (bool) preg_match('/newToken\s*\(|currentToken\s*\(|name\s*=\s*\\\\?["\']token/i', $code), $at($o));
            }

            // pages (they load main.inc.php) check the rights of the user
            // (not the files other pages include: config…, *.inc.php)
            if ((!str_contains($f['rel'], '/') || str_starts_with($f['rel'], 'admin/')) && !preg_match('/^(config|conf)[^\/]*\.php$|\.inc\.php$/i', basename($f['rel']))) {
                if (null !== ($o = $first('/main\.inc\.php/'))) {
                    $report->check('rights', (bool) preg_match('/restrictedArea\s*\(|accessforbidden\s*\(|hasRight\s*\(|->rights->|\$user->admin\b|isModEnabled\s*\(/', $code), $at($o));
                }
            }

            // hooks return a value
            if (preg_match('#^class/actions_[^/]+\.class\.php$#i', $f['rel'])) {
                foreach (HookTriggerParser::hookMethods($php) as $h) {
                    $report->check('hooks_return', (bool) preg_match('/\breturn\b\s*[^;\s]/', $h['body']), $subject->link($f['url'], $f['path'], $h['line']));
                }
            }

            // runTrigger returns an integer on every path
            if (preg_match('#^core/triggers/interface_[^/]+\.class\.php$#i', $f['rel']) && null !== ($o = $first('/function\s+runTrigger\s*\(/i'))) {
                $body = substr($code, $o);
                $report->check('triggers_return', (bool) preg_match('/\breturn\b\s*[^;\s]/', $body) && !preg_match('/\breturn\s*;/', $body), $at($o));
            }

            // debugging left over, running code or commands
            $o = $first('/(?<![\w>:$])(var_dump\s*\(|print_r\s*\((?![^;]*,\s*(true|1)\s*\)))/i');
            $report->check('debug', null === $o, null !== $o ? $at($o) : null);
            $o = $first('/(?<![\w>:$])(eval|exec|shell_exec|system|passthru|popen)\s*\(/i');
            $report->check('dangerous', null === $o, null !== $o ? $at($o) : null);

            if (null !== ($o = $first('/\$langs->trans\s*\(/'))) {
                $translates = true;
                $firstTrans ??= $at($o);
            }
            $loads = $loads || preg_match('/\$langs->(load|loadLangs)\s*\(/', $code);
        }
        if ($translates) {
            $report->check('langs', $loads, $firstTrans);
        }
    }
}

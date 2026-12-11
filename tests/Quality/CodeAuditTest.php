<?php

namespace App\Tests\Quality;

use App\Quality\Audit\CodeAudit;
use PHPUnit\Framework\TestCase;

/** The audit of the code of a module (RM4123): the values of the request followed to where they can hurt. */
final class CodeAuditTest extends TestCase
{
    private function audit(array $files): CodeAudit
    {
        $a = new CodeAudit();
        foreach ($files as $rel => $code) {
            $a->file($rel, $code);
        }
        $a->finish();

        return $a;
    }

    private static function rules(CodeAudit $a): array
    {
        return array_map(static fn ($f) => $f['rule'].'@'.$f['file'].':'.$f['line'], $a->findings);
    }

    public function testSqlInjectionFollowedThroughAssignmentsAndMadeSafeByEscape(): void
    {
        $a = $this->audit(['list.php' => '<?php
require "../main.inc.php";
if (!$user->hasRight("x", "read")) accessforbidden();
llxHeader();
$ref = GETPOST("ref", "alpha");
$id = GETPOST("id", "int");
$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."x WHERE fk = ".$id;
$sql .= " AND ref = \'".$db->escape($ref)."\'";
$db->query($sql);
$sql2 = "SELECT rowid FROM t WHERE ref = \'".$ref."\'";
$resql = $db->query($sql2);
$n = (int) $ref;
$db->query("DELETE FROM t WHERE id = ".$n);
']);
        self::assertSame(['sql_injection@list.php:11'], self::rules($a));
        self::assertSame(['ok' => 2, 'ko' => 1], $a->checks['sql_injection']);
        self::assertSame(['ok' => 1, 'ko' => 0], $a->checks['rights']);
    }

    public function testXssIncludeUnserializeAndPublicPages(): void
    {
        $a = $this->audit(['public/form.php' => '<?php
define("NOLOGIN", 1); define("NOCSRFCHECK", 1);
require "../../main.inc.php";
$html = GETPOST("comment", "restricthtml");
$safe = GETPOST("name", "alphanohtml");
print $safe;
print "<p>".$html."</p>";
print dol_escape_htmltag($html);
include $_GET["page"];
$o = unserialize(GETPOST("data", "none"));
$action = GETPOST("action", "aZ09");
']);
        self::assertSame(['include_param@public/form.php:9', 'unserialize@public/form.php:10', 'xss@public/form.php:7', 'public_post@public/form.php:1', 'superglobals@public/form.php:9'], self::rules($a));
        self::assertSame(['public/form.php'], $a->publicPages);
        self::assertArrayNotHasKey('rights', $a->checks); // a public page: no right expected
    }

    public function testDolibarrRules(): void
    {
        $a = $this->audit([
            'admin/setup.php' => '<?php require "../../main.inc.php"; print \'<form method="POST" action="x">\'; var_dump($conf); print $langs->trans("Hello");',
            'class/actions_x.class.php' => '<?php class ActionsX { public function doActions($parameters, &$object, &$action, $hookmanager) { if ($action) { return 0; } } public function formObjectOptions($p, &$o, &$a, $h) { $this->resprints = "x"; return 0; } }',
            'core/triggers/interface_99_modX_X.class.php' => '<?php class InterfaceX { public function runTrigger($action, $object, $user, $langs, $conf) { if ($action == "A") { return 1; } return; } }',
        ]);
        self::assertSame(['ok' => 0, 'ko' => 1], $a->checks['csrf']);
        self::assertSame(['ok' => 0, 'ko' => 1], $a->checks['rights']);
        self::assertSame(['ok' => 2, 'ko' => 1], $a->checks['debug']); // file by file
        self::assertSame(['ok' => 1, 'ko' => 1], $a->checks['hooks_return']);
        self::assertSame(['ok' => 0, 'ko' => 1], $a->checks['triggers_return']);
        self::assertSame(['ok' => 0, 'ko' => 1], $a->checks['langs']);
        self::assertSame(0, $a->scores()['robustesse']);
    }
}

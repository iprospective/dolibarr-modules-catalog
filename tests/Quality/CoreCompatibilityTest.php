<?php

namespace App\Tests\Quality;

use App\Quality\CoreApi\CoreCompatibility;
use App\Quality\CoreApi\PhpSymbols;
use App\Tests\DatabaseTestCase;

/** The versions a module can run on, from what its code uses of the core (RM4122). */
final class CoreCompatibilityTest extends DatabaseTestCase
{
    private function compat(): CoreCompatibility
    {
        static::bootKernel();
        $this->resetSchema();
        $db = static::getContainer()->get('doctrine.dbal.default_connection');
        $add = static fn (string $kind, string $name, array $detail) => $db->insert('core_symbol', ['kind' => $kind, 'name' => $name, 'versions' => json_encode(array_keys($detail)), 'detail' => json_encode(array_map('strval', $detail), JSON_FORCE_OBJECT)]);
        $add('function', 'getdolglobalstring', [20 => '1,2', 21 => '1,2', 22 => '1,2']);   // appears in 20
        $add('function', 'dol_old_thing', [18 => '0,0', 19 => '0,0', 20 => '0,0', 21 => '0,0']); // gone after 21
        $add('function', 'json_encode', [18 => '1,2']); // an old copy of PHP's
        $add('function', 'dol_include_once', [18 => '1,2', 19 => '1,2', 20 => '1,2', 21 => '1,2', 22 => '1,2']);
        $add('class', 'commonobject', [18 => '', 19 => '', 20 => '', 21 => '', 22 => '|commontrigger']);
        $add('class', 'commontrigger', [22 => '']);
        $add('method', 'commonobject::call_trigger', [18 => '2,2,0', 19 => '2,2,0', 20 => '2,2,0', 21 => '2,2,0']);
        $add('method', 'commontrigger::call_trigger', [22 => '2,2,0']);   // moved into a trait in 22
        $add('method', 'commonobject::fetch', [18 => '1,2,0', 19 => '1,2,0', 20 => '1,3,0', 21 => '1,3,0', 22 => '1,3,1']);
        $add('file', 'core/lib/admin.lib.php', [18 => '', 19 => '', 20 => '', 21 => '', 22 => '']);
        $add('class', 'form', [18 => '', 19 => '', 20 => '', 21 => '', 22 => '']);

        return static::getContainer()->get(CoreCompatibility::class);
    }

    public function testBoundsAndWhatSetsThem(): void
    {
        $c = $this->compat();
        $r = $c->compute(PhpSymbols::parse('<?php
            require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";
            dol_include_once("/mymodule/lib/mine.lib.php"); // its own file: no constraint
            $x = getDolGlobalString("A"); dol_old_thing(); json_encode([]);
            if (function_exists("not_everywhere")) { not_everywhere(); }
            totally_unknown();
            class MyObject extends CommonObject {
                public function create($user) { return $this->call_trigger("X", $user); }
            }'));
        self::assertSame(20, $r['min']);
        self::assertSame(21, $r['max']);
        self::assertSame([['what' => 'getdolglobalstring()', 'since' => 20]], $r['limits_min']);
        self::assertSame('dol_old_thing()', $r['limits_max'][0]['what']);
        self::assertSame(['totally_unknown()'], $r['unknown']);
    }

    public function testMethodMovedIntoATraitStaysAvailable(): void
    {
        $r = $this->compat()->compute(PhpSymbols::parse('<?php class MyObject extends CommonObject { function go($u) { return $this->call_trigger("X", $u); } }'));
        self::assertSame([18, 22], [$r['min'], $r['max']]);
    }

    public function testRedeclaredMethodWithASignatureTheCoreOutgrows(): void
    {
        // fetch($id, $ref) : fine while the core has 2 parameters; 3 from 20, a return type from 22
        // fatal with PHP 8 only: told apart, no version of Dolibarr ruled out
        $r = $this->compat()->compute(PhpSymbols::parse('<?php class MyObject extends CommonObject { public function fetch($id, $ref = "") { return 1; } }'));
        self::assertSame([18, 22], [$r['min'], $r['max']]);
        self::assertSame([['what' => 'myobject::fetch()', 'core' => 'commonobject::fetch()', 'from' => 20, 'to' => 22]], $r['php8']);
        $ok = $this->compat()->compute(PhpSymbols::parse('<?php class MyObject extends CommonObject { public function fetch($id, $ref = "", $more = null): int { return 1; } }'));
        self::assertSame([18, 22], [$ok['min'], $ok['max']]);
    }
}

<?php

namespace App\Tests\Quality;

use App\Quality\CoreApi\CoreCalls;
use PHPUnit\Framework\TestCase;

/** Where the core calls hooks and triggers (RM4205), read with the parser. */
final class CoreCallsTest extends TestCase
{
    public function testHooksContextsAndTriggers(): void
    {
        $calls = CoreCalls::parse('<?php
$hookmanager->initHooks(array("invoicecard", "globalcard"));
$reshook = $hookmanager->executeHooks("doActions", $parameters, $object, $action);
class Facture {
    public function validate($user) {
        $result = $this->call_trigger("BILL_VALIDATE", $user);
        $this->call_trigger(strtoupper(get_class($this))."_DELETE", $user);
    }
}');
        $by = [];
        foreach ($calls as $c) {
            $by[$c['kind']][$c['name']] = $c;
        }
        self::assertSame(['invoicecard', 'globalcard'], array_keys($by['context']));
        self::assertSame(['invoicecard', 'globalcard'], $by['hook']['doActions']['contexts']);
        self::assertSame('', $by['hook']['doActions']['function']);
        self::assertSame('Facture::validate', $by['trigger']['BILL_VALIDATE']['function']);
        self::assertSame(6, $by['trigger']['BILL_VALIDATE']['line']);
        self::assertCount(1, $by['trigger'], 'a code built at run time is not a name');
    }
}

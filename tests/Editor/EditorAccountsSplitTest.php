<?php

namespace App\Tests\Editor;

use App\Editor\EditorAccounts;
use PHPUnit\Framework\TestCase;

/** An account or a name that carries the name of an editor, and what is left of it: the person (RM4152). */
final class EditorAccountsSplitTest extends TestCase
{
    public function testSplit(): void
    {
        $a = new EditorAccounts([
            ['id' => 1, 'name' => 'Opendsi', 'aliases' => ['Open-DSI'], 'website' => 'https://www.open-dsi.fr', 'owners' => ['OPEN-DSI']],
            ['id' => 2, 'name' => 'ATM-Consulting', 'aliases' => [], 'website' => 'https://www.atm-consulting.fr', 'owners' => ['ATM-Consulting']],
        ]);
        self::assertSame(['editor' => 1, 'rest' => ['pscoffoni'], 'word' => 'opendsi'], $a->split('pscoffoni-opendsi'));
        self::assertSame(['editor' => 2, 'rest' => ['john', 'botella'], 'word' => 'atm'], $a->split('John BOTELLA (ATM)'));
        self::assertSame([], $a->split('ATM-Consulting-archives')['rest']); // its own account
        self::assertSame([2, 'member'], $a->account('atm-greg'));
        self::assertNull($a->split('Philippe Scoffoni'));
    }
}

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
            ['id' => 1, 'name' => 'Opensoft', 'aliases' => ['Open-Soft'], 'website' => 'https://www.opensoft.example', 'owners' => ['OPENSOFT']],
            ['id' => 2, 'name' => 'ACME-Consulting', 'aliases' => [], 'website' => 'https://www.acme-consulting.example', 'owners' => ['ACME-Consulting']],
        ]);
        self::assertSame(['editor' => 1, 'rest' => ['jdupont'], 'word' => 'opensoft'], $a->split('jdupont-opensoft'));
        self::assertSame(['editor' => 2, 'rest' => ['jean', 'dupont'], 'word' => 'acme'], $a->split('Jean DUPONT (ACME)'));
        self::assertSame([], $a->split('ACME-Consulting-archives')['rest']); // its own account
        self::assertSame([2, 'member'], $a->account('acme-jean'));
        self::assertNull($a->split('Jean Dupont'));
    }
}

<?php

namespace App\Tests\Editor;

use App\Editor\EditorAccounts;
use PHPUnit\Framework\TestCase;

final class EditorAccountsTest extends TestCase
{
    private function accounts(): EditorAccounts
    {
        return new EditorAccounts([
            ['id' => 1, 'name' => 'XYZ Consulting', 'aliases' => ['XYZ'], 'website' => 'https://www.xyz-consulting.example', 'owners' => ['XYZ-Consulting']],
            ['id' => 2, 'name' => 'Foobaria', 'aliases' => [], 'website' => 'https://foobaria.example'],
            ['id' => 3, 'name' => 'Templates by Foobaria', 'aliases' => [], 'website' => null],
            ['id' => 4, 'name' => 'Jean Dupontel', 'aliases' => [], 'website' => null],
            ['id' => 5, 'name' => 'Abc', 'aliases' => [], 'website' => null],
        ]);
    }

    public function testAccountNamedAfterTheEditor(): void
    {
        $a = $this->accounts();
        self::assertSame([1, 'owner'], $a->account('XYZ-Consulting'));
        self::assertSame([1, 'owner'], $a->account('xyz-consulting-archives'));
        self::assertSame([1, 'member'], $a->account('xyz-greg'));
        self::assertSame([2, 'member'], $a->account('nicolas-foobaria'), 'the editor named by the word wins over « Templates by Foobaria »');
        self::assertSame([2, 'owner'], $a->account('Foobaria'));
        self::assertNull($a->account('jean-martin'), 'the first name of an editor named after a person names nobody');
        self::assertSame([4, 'owner'], $a->account('jean-dupontel'));
        self::assertNull($a->account('abc-dev'), 'a short word needs the website or an account of the editor to confirm it');
        self::assertNull($a->account('someone'));
    }

    public function testAddress(): void
    {
        $a = $this->accounts();
        self::assertSame(1, $a->email('greg@xyz-consulting.example'));
        self::assertSame(1, $a->email('greg@mail.xyz-consulting.example'));
        self::assertNull($a->email('greg@gmail.com'));
        self::assertNull($a->email('greg@unknown.example'));
    }
}

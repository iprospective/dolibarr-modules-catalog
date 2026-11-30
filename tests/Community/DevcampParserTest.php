<?php

namespace App\Tests\Community;

use App\Community\DevcampParser;
use PHPUnit\Framework\TestCase;

/** RM4007: the page of a DevCamp gives its city, its year, the names and companies of those who came — nothing else. */
final class DevcampParserTest extends TestCase
{
    public function testTitle(): void
    {
        self::assertSame(['slug' => 'valence-2021', 'name' => 'DevCamp Valence 2021', 'city' => 'Valence', 'year' => 2021], DevcampParser::title('DevCamp Valence 2021 Organization'));
        self::assertSame('genova-2016', DevcampParser::title('DevCamp Genova (Italy) 2016 Organization')['slug']);
        self::assertSame('lyon-2023', DevcampParser::title('DevCamp Lyon 2023 hiver')['slug']);
        self::assertNull(DevcampParser::title('DevCamp 2013 Organisation'));
        self::assertNull(DevcampParser::title('DevCamps Organization'));
    }

    public function testAttendees(): void
    {
        $wiki = <<<'WIKI'
[[File:Maxime_Kohlhaas.png|40px]] + 3 from ATM Consulting (John, Léna and Florian)
*Firstname Lastname: [[Maxime Kohlhaas]]
*Age: 34
*Coming from (town, country): Valence (26000), France
*Book hotel for me (yes/no): No
*Contact email: someone@example.org
*Lastname Firstname: Barrouillet Nicolas
Participants :
- John Botella (ATM) :: someone@example.org
- Clémence Cros :: someone@example.org
WIKI;
        $a = DevcampParser::attendees($wiki);
        self::assertSame(['Maxime Kohlhaas', 'Barrouillet Nicolas', 'John Botella', 'Clémence Cros'], $a['people']);
        self::assertSame(['ATM Consulting', 'ATM'], $a['companies']);
        self::assertSame(DevcampParser::nameKey('Nicolas BARROUILLET'), DevcampParser::nameKey('Barrouillet Nicolas'));
    }
}

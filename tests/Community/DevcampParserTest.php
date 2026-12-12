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
        self::assertSame('noisy-le-grand-2026', DevcampParser::title('Dolibarr DevCamp Spring 2026 Noisy le grand')['slug']);
        self::assertSame('vienna-2022', DevcampParser::title('International devcamp in Vienna Austria 23-25 september 2022')['slug']);
        self::assertSame('pau-2015', DevcampParser::title('Dolibarr DevCamp will take place at Pau, France, on Technopole Hélioparc from 17 to 19 april 2015')['slug']);
        self::assertNull(DevcampParser::title('DevCamp 2013 Organisation'));
        self::assertNull(DevcampParser::title('DevCamps Organization'));
    }

    public function testStartsOn(): void
    {
        $day = static fn (string $dates, int $year) => DevcampParser::startsOn("==Dates==\n$dates\n==Location==", $year)?->format('Y-m-d');
        self::assertSame('2025-11-27', $day('Event dates and duration :  27/11/25 till 30/11/25', 2025));
        self::assertSame('2021-10-21', $day('October 2021, 21th - 24th', 2021));
        self::assertSame('2013-04-19', $day('* Date of event: From Friday 19 april 14h to sunday 21 april 2013', 2013));
        self::assertSame('2018-11-30', $day('November / December 2018, 30-1-2', 2018));
        self::assertNull($day('to be defined', 2020));
        self::assertSame('2023-11-16', DevcampParser::dateIn('Thursday 16 - Sunday 19 November 2023', 2023)?->format('Y-m-d'));
        $page = DevcampParser::eventPage("<p>from</p><p>Thursday 8 to Sunday 11 June 2023</p><div>Email</div><div>: x…@y…</div><div>Company</div><div>: EOXIA</div><div>Company</div><div>: Code 42</div>", 2023);
        self::assertSame(['2023-06-08', ['EOXIA', 'Code 42']], [$page['starts']?->format('Y-m-d'), $page['companies']]);
        // the cut e-mail and the company of each validated attendee (RM4151); too short to tell: left out
        self::assertSame([], $page['attendees']);
        $page = DevcampParser::eventPage('<div>Email</div><div>: jon…@atm…</div><div>Company</div><div>: ATM CONSULTING SERVICES</div><div>Status</div><div>: Registered - Paid</div><div>Email</div><div>: Oce…@Gma…</div><div>Company</div><div>: Eoxia</div>', 2025);
        self::assertSame([['local' => 'jon', 'domain' => 'atm', 'company' => 'ATM CONSULTING SERVICES'], ['local' => 'oce', 'domain' => 'gma', 'company' => 'Eoxia']], $page['attendees']);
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

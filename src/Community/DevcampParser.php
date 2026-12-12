<?php

namespace App\Community;

/**
 * Reads the page of a DevCamp on the wiki of Dolibarr (RM4007, raw wikitext): its city and year from
 * the title, and who registered — the names of the people and of the companies they came with. The
 * other fields of a registration (age, town, e-mail, travel, food…) are never read.
 */
final class DevcampParser
{
    /**
     * « DevCamp Valence 2021 Organization » (wiki), « Dolibarr DevCamp Spring 2026 Noisy le grand »,
     * « International Devcamp 2024 in Munich Germany - November/december 2024 » (dolibarr.org).
     *
     * @return array{slug: string, name: string, city: ?string, year: int}|null null: not the page of one DevCamp
     */
    public static function title(string $title): ?array
    {
        $title = trim(preg_replace('/^(Dolibarr|International)\s+/i', '', html_entity_decode($title)));
        $title = preg_replace('/\s+-\s+.*$/u', '', $title);
        if (!preg_match('/^Dev\'? ?Camp\s+(.*?)\b((?:19|20)\d{2})\b(.*)$/iu', $title, $m)) {
            return null;
        }
        $noise = '/\b(HackWeek|April|Mars|novembre|hiver|Organi[sz]ation|Winter|Summer|Spring|Autumn|Xmas|at|in|Germany|Austria|France|Italy|Belgium|Spain)\b|\(.*?\)|[,.]/iu';
        $months = 'january|february|march|april|may|june|july|august|september|october|november|december|janvier|février|mars|avril|mai|juin|juillet|août|septembre|octobre|novembre|décembre';
        $clean = static fn (string $s) => trim(preg_replace(['/'.substr($noise, 1, -3).'/iu', "/\\b($months)\\b|\\d+(-\\d+)*/iu", '/\\s+/'], ['', '', ' '], $s));
        // « … at Pau, France, on Technopole… », « … in Bavaria (Germany) september 2023 »: the place named after at / in
        if (preg_match('/\\b(?:at|in|à)\\s+(\\p{Lu}[\\p{L}\'-]+(?:\\s+(?:le|la|les|de|sur|en)\\s+\\p{L}+)*)/u', $m[1].' '.$m[3], $at)) {
            $city = $at[1];
        } else {
            $city = $clean($m[1]);
            if ('' === $city) {
                $city = $clean($m[3]); // « Spring 2026 Noisy le grand »
            }
        }
        $city = mb_convert_case($city, MB_CASE_TITLE);
        if ('' === $city) {
            return null; // « DevCamp 2013 Organisation »: a page about organising, not one DevCamp
        }
        $year = (int) $m[2];
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $city))), '-').'-'.$year;

        return ['slug' => $slug, 'name' => 'DevCamp '.$city.' '.$year, 'city' => $city, 'year' => $year];
    }

    /** @return array{people: list<string>, companies: list<string>} */
    public static function attendees(string $wikitext): array
    {
        $people = $companies = [];
        $name = static function (string $s): ?string {
            $s = trim(preg_replace(['/\[\[(?:[^|\]]*\|)?([^\]]*)\]\]/', '/<[^>]*>/', "/'{2,}/"], ['$1', '', ''], $s));
            $s = trim(preg_replace('/\s*[:(].*$|\s+-\s.*$/u', '', $s));

            return preg_match('/^\p{Lu}?[\p{L}\'-]+(?:\s+[\p{L}\'.-]+){1,3}$/u', $s) && !preg_match('/\b(Lastname|Firstname|Name|Nom|Prénom|TBD)\b/iu', $s) ? $s : null;
        };
        foreach (preg_split('/\R/', $wikitext) as $line) {
            // *Lastname Firstname: Laurent Magnin — *Firstname Lastname:[[John Botella]] — *Nom Prénom : …
            if (preg_match('/^\*+\s*(?:Last ?name\s*First ?name|First ?name\s*Last ?name|Nom\s*Pr[ée]nom|Pr[ée]nom\s*Nom|Name|Nom)\s*:\s*(.+)$/iu', $line, $m)) {
                null !== ($n = $name($m[1])) && $people[$n] = true;
                continue;
            }
            // *Company: Eoxia — *Société : ATM
            if (preg_match('/^\*+\s*(?:Company|Soci[ée]t[ée]|Entreprise|Organi[sz]ation)[^:]{0,20}:\s*(.+)$/iu', $line, $m)) {
                $c = trim(preg_replace('/\[\[(?:[^|\]]*\|)?([^\]]*)\]\]/', '$1', $m[1]));
                '' !== $c && mb_strlen($c) < 60 && $companies[$c] = true;
                continue;
            }
            // [[File:x.png|40px]] + 3 from Eoxia (Theo, Nicolas, Anaelle)
            if (preg_match('/\+\s*\d+\s+(?:from|de)\s+([^(\n]+?)\s*(?:\(|$)/iu', $line, $m)) {
                $companies[trim($m[1])] = true;
            }
            // - John Botella (ATM) :: … — in the lists of the round tables (dashes: not the fields of a registration)
            if (preg_match('/^\s*-\s*([^():@]+?)\s*\(([^()@]{2,60})\)/u', $line, $m) && null !== ($n = $name($m[1]))) {
                $people[$n] = true;
                $companies[trim($m[2])] = true;
            } elseif (preg_match('/^\s*-\s*([^():@]+?)\s*(?:::|:|\s-\s)\s*\S+@/u', $line, $m) && null !== ($n = $name($m[1]))) {
                $people[$n] = true; // - Clémence Cros :: (an address follows: not read)
            }
        }

        return ['people' => array_keys($people), 'companies' => array_keys($companies)];
    }

    /**
     * The first day of the DevCamp, read in the « Dates » section of its page (27/11/25 till 30/11/25,
     * « October 2021, 21th - 24th », « Friday 19 april 14h »…); null when not found.
     */
    public static function startsOn(string $wikitext, int $year): ?\DateTimeImmutable
    {
        if (!preg_match('/^=+\s*Dates?\b[^=]*=+\s*$(.{0,600})/imsu', $wikitext, $m)) {
            return null;
        }
        return self::dateIn($m[1], $year);
    }

    /** The first date written in a text: 27/11/25, « 19 april », « october 2021, 21th ». */
    public static function dateIn(string $text, int $year): ?\DateTimeImmutable
    {
        $text = mb_strtolower(preg_replace('/<[^>]*>/', ' ', $text));
        if (preg_match('#\b(\d{1,2})/(\d{1,2})/(\d{2}|\d{4})\b#', $text, $d)) {
            $y = (int) $d[3] < 100 ? 2000 + (int) $d[3] : (int) $d[3];

            return checkdate((int) $d[2], (int) $d[1], $y) ? new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $d[2], $d[1])) : null;
        }
        $months = ['january' => 1, 'janvier' => 1, 'february' => 2, 'février' => 2, 'fevrier' => 2, 'march' => 3, 'mars' => 3, 'april' => 4, 'avril' => 4, 'may' => 5, 'mai' => 5,
            'june' => 6, 'juin' => 6, 'july' => 7, 'juillet' => 7, 'august' => 8, 'août' => 8, 'aout' => 8, 'september' => 9, 'septembre' => 9, 'october' => 10, 'octobre' => 10,
            'november' => 11, 'novembre' => 11, 'december' => 12, 'décembre' => 12, 'decembre' => 12];
        $names = implode('|', array_map('preg_quote', array_keys($months)));
        // « 16 - Sunday 19 november », « 8 to Sunday 11 june » (a range: its first day), « 19 april » (the
        // day first), else « october 2021, 21th » (the month first)
        if (preg_match("/\\b(\\d{1,2})(?:st|nd|rd|th|er)?\\s*(?:-|–|to|au|à)\\s*(?:[a-z]+\\s+)?\\d{1,2}(?:st|nd|rd|th|er)?\\s+($names)\\b/u", $text, $d)) {
            [$day, $month] = [(int) $d[1], $months[$d[2]]];
        } elseif (preg_match("/\b(\d{1,2})(?:st|nd|rd|th|er)?\s+($names)\b/u", $text, $d)) {
            [$day, $month] = [(int) $d[1], $months[$d[2]]];
        } elseif (preg_match("/\b($names)\b(?:\s*\/\s*(?:$names)\b)?[\s,]*(?:(?:19|20)\d{2}[\s,]*)?(\d{1,2})(?:st|nd|rd|th|er)?\b/u", $text, $d)) {
            // « november / december 2018, 30-1-2 »: the first month
            [$day, $month] = [(int) $d[2], $months[$d[1]]];
        } else {
            return null;
        }

        return checkdate($month, $day, $year) ? new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day)) : null;
    }

    /**
     * The registration page of a DevCamp on dolibarr.org: its first day, the companies of the attendees
     * whose registration was validated, and (RM4151) the beginning of their e-mail as the page shows it,
     * cut (« jon…@atm… »): only to find which known contributor came, never kept.
     *
     * @return array{starts: ?\DateTimeImmutable, companies: list<string>, attendees: list<array{local: string, domain: string, company: string}>}
     */
    public static function eventPage(string $html, int $year): array
    {
        $text = html_entity_decode(preg_replace(['/<(script|style)\b.*?<\/\1>/is', '/<[^>]*>/'], ['', "\n"], $html));
        $text = preg_replace('/\n\s*:\s*/', ': ', $text); // « Company\n: Eoxia » → « Company: Eoxia »
        $companies = [];
        if (preg_match_all('/^\s*(?:Company|Soci[ée]t[ée])\s*:\s*(.+?)\s*$/imu', $text, $m)) {
            foreach ($m[1] as $c) {
                '' !== trim($c) && $companies[trim($c)] = true;
            }
        }
        $attendees = [];
        if (preg_match_all('/^\s*E-?mail\s*:\s*([^@\s]+)@(\S+)\s*\n\s*(?:Company|Soci[ée]t[ée])\s*:\s*(.+?)\s*$/imu', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as [, $local, $domain, $company]) {
                // what the page shows of the address, without its ellipsis
                $local = mb_strtolower(rtrim($local, '…. '));
                $domain = mb_strtolower(rtrim($domain, '…. '));
                if (mb_strlen($local) >= 2 && mb_strlen($domain) >= 2) {
                    $attendees[] = ['local' => $local, 'domain' => $domain, 'company' => trim($company)];
                }
            }
        }
        $starts = null;
        if (preg_match('/\b(?:from|du|thursday|friday|jeudi|vendredi)\b(.{0,120})/isu', $text, $m)) {
            $starts = self::dateIn($m[0], $year);
        }

        return ['starts' => $starts, 'companies' => array_keys($companies), 'attendees' => $attendees];
    }

    /** A DevCamp cancelled, as its page says. */
    public static function cancelled(string $wikitext): bool
    {
        return (bool) preg_match('/\b(event\s+cancell?ed|annul[ée]e?)\b/iu', $wikitext);
    }

    /** A name in any order: « Botella John » = « John Botella ». */
    public static function nameKey(string $name): string
    {
        $ascii = (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower($name));
        $words = preg_split('/[^a-z0-9]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        sort($words);

        return implode(' ', $words);
    }
}

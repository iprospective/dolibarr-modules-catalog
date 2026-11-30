<?php

namespace App\Community;

/**
 * Reads the page of a DevCamp on the wiki of Dolibarr (RM4007, raw wikitext): its city and year from
 * the title, and who registered — the names of the people and of the companies they came with. The
 * other fields of a registration (age, town, e-mail, travel, food…) are never read.
 */
final class DevcampParser
{
    /** @return array{slug: string, name: string, city: ?string, year: int}|null null: not the page of one DevCamp */
    public static function title(string $title): ?array
    {
        if (!preg_match('/^Dev ?Camp\s+(.*?)\b((?:19|20)\d{2})\b/iu', $title, $m)) {
            return null;
        }
        $city = trim(preg_replace('/\b(HackWeek|April|Mars|novembre|hiver|Organi[sz]ation)\b|\(.*?\)/iu', '', $m[1]));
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

    /** A name in any order: « Botella John » = « John Botella ». */
    public static function nameKey(string $name): string
    {
        $ascii = (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower($name));
        $words = preg_split('/[^a-z0-9]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        sort($words);

        return implode(' ', $words);
    }
}

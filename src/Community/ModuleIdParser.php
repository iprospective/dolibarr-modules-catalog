<?php

namespace App\Community;

/**
 * Reads the wiki page of the reserved module numbers
 * (https://wiki.dolibarr.org/index.php/List_of_modules_id, raw wikitext): one bullet per range,
 * "*ID 104000 - 104999: ATM Consulting (http://www.atm-consulting.fr) - France", written by hand
 * by each editor (separators, links and countries vary).
 */
final class ModuleIdParser
{
    public const URL = 'https://wiki.dolibarr.org/index.php/List_of_modules_id';
    public const RAW_URL = 'https://wiki.dolibarr.org/index.php?title=List_of_modules_id&action=raw';

    /** @return list<array{start: int, end: int, owner: string, url: ?string, country: ?string, free: bool, raw: string}> */
    public function parse(string $wikitext): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $wikitext) ?: [] as $line) {
            if (!str_starts_with(ltrim($line), '*')) {
                continue;
            }
            // no e-mail address is kept, not even in the raw line
            $line = trim((string) preg_replace('/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', '…', $line));
            $text = str_replace(["'''", "''", '<nowiki/>', '&nbsp;', '||'], ['', '', '', ' ', ' '], $line);
            $text = (string) preg_replace(['/\[\[(?:[^|\]]*\|)?([^\]]*)\]\]/u', '/\(\s*[…,]?\s*\)/u'], ['$1', ' '], $text);
            $text = trim((string) preg_replace('/<[^>]+>/', ' ', $text));
            if (!preg_match('/^\*+\s*ID\s*(\d{1,7})\s*(?:[-–—]|to|à)?\s*(\d{1,7})?\s*:?\s*(.*)$/iu', $text, $m)) {
                continue;
            }
            $start = (int) $m[1];
            $end = '' !== ($m[2] ?? '') ? (int) $m[2] : $start;
            if ($end < $start) {
                [$start, $end] = [$end, $start];
            }
            $rest = trim($m[3]);
            // links: [url label] or bare urls / www.x
            $url = null;
            if (preg_match('/\[(https?:\/\/[^\s\]]+)[^\]]*\]/u', $rest, $l) || preg_match('/(https?:\/\/[^\s)\]]+)/u', $rest, $l) || preg_match('/\b(www\.[a-z0-9.-]+\.[a-z]{2,}[^\s)]*)/iu', $rest, $l)) {
                $url = rtrim($l[1], '/.,;');
                if (!preg_match('#^https?://#', $url)) {
                    $url = 'https://'.$url;
                }
            }
            $plain = (string) preg_replace(['/\[https?:\/\/[^\]]*\]/u', '/https?:\/\/[^\s)\]]+/u', '/\bwww\.[^\s)]+/iu', '/\(\s*\)/u'], ' ', $rest);
            $plain = trim((string) preg_replace('/\s+/u', ' ', $plain), " \t-–/.,:;");
            $country = null;
            $parts = preg_split('/\s+[-–]\s+/u', $plain) ?: [$plain];
            if (\count($parts) > 1 && preg_match('/^[\p{L}][\p{L} \'’.()-]{1,30}$/u', trim(end($parts)))) {
                $country = trim((string) array_pop($parts), ' ()');
                $plain = implode(' - ', $parts);
            }
            $owner = trim((string) preg_replace(['/\s*\(\s*$/', '/\(\s*[…,]?\s*\)/u', '/\s+/u'], ['', '', ' '], $plain), " \t-–/.,:;…");
            // "Studio (Studio)": the name repeated in brackets
            if (preg_match('/^(.+?)\s*\(\s*(.+?)\s*\)$/u', $owner, $o) && mb_strtolower($o[1]) === mb_strtolower($o[2])) {
                $owner = $o[1];
            }
            $free = (bool) preg_match('/^(free|libre)\b/i', $owner);
            $out[] = [
                'start' => $start,
                'end' => $end,
                'owner' => mb_substr('' !== $owner ? $owner : '?', 0, 255),
                'url' => null !== $url ? mb_substr($url, 0, 255) : null,
                'country' => $free ? null : (null !== $country ? mb_substr($country, 0, 100) : null),
                'free' => $free,
                'raw' => trim($line),
            ];
        }

        return $out;
    }
}

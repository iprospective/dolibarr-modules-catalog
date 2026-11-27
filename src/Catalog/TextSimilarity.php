<?php

namespace App\Catalog;

/**
 * TF-IDF + cosine similarity between short texts (module name, category,
 * description). Pure PHP, sparse vectors and an inverted index: only pairs
 * sharing at least one term are compared.
 */
final class TextSimilarity
{
    private const STOPWORDS = [
        'the', 'and', 'for', 'with', 'your', 'you', 'this', 'that', 'from', 'are', 'can', 'all', 'into', 'any', 'its', 'not', 'one', 'will', 'has', 'have', 'more', 'also', 'each', 'other', 'their', 'which', 'when', 'them', 'they', 'use', 'used', 'using', 'allows', 'allow', 'easy', 'easily', 'new', 'like', 'such', 'only', 'per', 'via', 'without', 'about', 'than', 'then', 'there', 'been', 'was', 'were', 'what', 'who', 'how', 'out', 'our', 'over',
        'les', 'des', 'une', 'pour', 'avec', 'dans', 'sur', 'par', 'est', 'qui', 'que', 'aux', 'vos', 'votre', 'son', 'ses', 'pas', 'plus', 'tout', 'tous', 'toutes', 'permet', 'module', 'modules', 'dolibarr', 'erp', 'crm', 'version', 'versions', 'free', 'pro', 'plugin', 'addon',
    ];

    /**
     * @param array<string, string> $documents id => text
     *
     * @return array<string, list<array{id: string, score: float, terms: string[]}>> id => most similar documents
     */
    public function topSimilar(array $documents, int $top = 8, float $minScore = 0.2): array
    {
        // term frequencies
        $tf = [];
        $df = [];
        foreach ($documents as $id => $text) {
            $counts = array_count_values($this->tokenize($text));
            $tf[$id] = $counts;
            foreach ($counts as $term => $_) {
                $df[$term] = ($df[$term] ?? 0) + 1;
            }
        }
        $n = max(1, count($documents));

        // weighted, normalized vectors; terms present in > 20 % of documents are noise
        $vectors = [];
        $index = [];
        foreach ($tf as $id => $counts) {
            $vector = [];
            foreach ($counts as $term => $count) {
                if ($n >= 20 && $df[$term] / $n > 0.2) {
                    continue;
                }
                if (1 === $df[$term]) {
                    continue; // a term nobody else uses cannot create a similarity
                }
                $vector[$term] = (1 + log($count)) * log($n / $df[$term]);
            }
            $norm = sqrt(array_sum(array_map(static fn ($w) => $w * $w, $vector)));
            if ($norm <= 0) {
                continue;
            }
            foreach ($vector as $term => $w) {
                $vector[$term] = $w / $norm;
                $index[$term][] = $id;
            }
            $vectors[$id] = $vector;
        }

        $result = [];
        foreach ($vectors as $id => $vector) {
            $scores = [];
            foreach ($vector as $term => $w) {
                foreach ($index[$term] as $other) {
                    if ($other !== $id) {
                        $scores[$other] = ($scores[$other] ?? 0) + $w * $vectors[$other][$term];
                    }
                }
            }
            arsort($scores);
            $list = [];
            foreach ($scores as $other => $score) {
                if ($score < $minScore || count($list) >= $top) {
                    break;
                }
                $shared = array_intersect_key($vector, $vectors[$other]);
                arsort($shared);
                $list[] = ['id' => (string) $other, 'score' => round($score, 3), 'terms' => array_slice(array_keys($shared), 0, 5)];
            }
            if ([] !== $list) {
                $result[(string) $id] = $list;
            }
        }

        return $result;
    }

    /** @return string[] */
    public function tokenize(string $text): array
    {
        $text = mb_strtolower($text);
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        $words = preg_split('/[^a-z0-9]+/', false !== $ascii ? $ascii : $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stop = array_flip(self::STOPWORDS);
        $out = [];
        foreach ($words as $word) {
            if (strlen($word) < 3 || isset($stop[$word]) || ctype_digit($word)) {
                continue;
            }
            // naive plural folding: invoices → invoice, factures → facture
            if (strlen($word) > 4 && str_ends_with($word, 's') && !str_ends_with($word, 'ss')) {
                $word = substr($word, 0, -1);
            }
            $out[] = $word;
        }

        return $out;
    }
}

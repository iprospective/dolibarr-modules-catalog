<?php

namespace App\Catalog;

/**
 * How much two modules do the same things, from the features they cover rather than the words
 * of their descriptions. Each module is a vector of features weighted by rarity (a feature every
 * module covers says nothing); two features that are not the same but close (similarity between
 * features) count for that closeness — a "soft" cosine. Pure PHP, an inverted index: only modules
 * sharing a feature, or a close one, are compared.
 */
final class FeatureOverlap
{
    /**
     * @param array<string, array<string, float>> $modules    module id => feature => weight (degree of coverage, 0–1)
     * @param array<string, array<string, float>> $neighbours feature => close feature => closeness (0–1)
     * @param array<string, string>               $labels     feature => label, to explain a score
     *
     * @return array<string, array<string, array{score: float, shared: string[]}>> module id => other module id => score
     */
    public function scores(array $modules, array $neighbours = [], array $labels = [], float $minScore = 0.05): array
    {
        // rarity: log(N / number of modules covering the feature)
        $df = [];
        foreach ($modules as $features) {
            foreach ($features as $f => $_) {
                $df[$f] = ($df[$f] ?? 0) + 1;
            }
        }
        $n = count($modules);
        if ($n < 2) {
            return [];
        }
        $vectors = [];
        $index = [];
        foreach ($modules as $id => $features) {
            $vector = [];
            foreach ($features as $f => $w) {
                $idf = log(($n + 1) / $df[$f]);
                if ($idf > 0 && $w > 0) {
                    $vector[$f] = $w * $idf;
                }
            }
            $norm = sqrt(array_sum(array_map(static fn ($w) => $w * $w, $vector)));
            if ($norm <= 0) {
                continue;
            }
            foreach ($vector as $f => $w) {
                $vector[$f] = $w / $norm;
                $index[$f][] = (string) $id;
            }
            $vectors[(string) $id] = $vector;
        }

        $result = [];
        foreach ($vectors as $id => $vector) {
            $scores = [];
            $why = [];
            foreach ($vector as $f => $w) {
                foreach ([$f => 1.0] + ($neighbours[$f] ?? []) as $g => $closeness) {
                    foreach ($index[$g] ?? [] as $other) {
                        if ($other === $id) {
                            continue;
                        }
                        $part = $w * $vectors[$other][$g] * $closeness;
                        $scores[$other] = ($scores[$other] ?? 0) + $part;
                        $key = $f.'|'.$g;
                        $why[$other][$key] = max($why[$other][$key] ?? 0, $part);
                    }
                }
            }
            foreach ($scores as $other => $score) {
                $score = min(1.0, $score);
                if ($score < $minScore) {
                    continue;
                }
                arsort($why[$other]);
                $shared = [];
                foreach (array_keys($why[$other]) as $pair) {
                    [$f, $g] = explode('|', $pair, 2);
                    $text = $labels[$f] ?? $f;
                    if ($f !== $g) {
                        $text .= ' ≈ '.($labels[$g] ?? $g);
                    }
                    $shared[$text] = true;
                    if (count($shared) >= 4) {
                        break;
                    }
                }
                $result[$id][$other] = ['score' => round($score, 3), 'shared' => array_keys($shared)];
            }
        }

        return $result;
    }
}

<?php

namespace App\Quality;

use Doctrine\DBAL\Connection;

/**
 * Keeps the elements of the score of each module (RM3975: score_item) and its total week by week
 * (score_history). Written only when something changed (RM3968).
 */
final class ScoreStore
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @param list<array{key: string, raw: float, why: string, known: bool}> $criteria */
    public function save(int $moduleId, array $criteria, int $total, ?\DateTimeImmutable $now = null): void
    {
        $now ??= new \DateTimeImmutable();
        foreach ($criteria as $c) {
            $this->db->executeStatement(
                'INSERT INTO score_item (module_id, criterion, raw, why, known, computed_at) VALUES (?, ?, ?, ?, ?, ?)
                 ON CONFLICT (module_id, criterion) DO UPDATE SET raw = EXCLUDED.raw, why = EXCLUDED.why, known = EXCLUDED.known, computed_at = EXCLUDED.computed_at
                 WHERE (score_item.raw, score_item.why, score_item.known) IS DISTINCT FROM (EXCLUDED.raw, EXCLUDED.why, EXCLUDED.known)',
                [$moduleId, $c['key'], $c['raw'], mb_substr($c['why'], 0, 500), $c['known'] ? 'true' : 'false', $now->format('Y-m-d H:i:s')],
            );
        }
        $this->history($moduleId, $total, $now);
    }

    /** The score of the week (its Monday): the last computation of the week wins. */
    public function history(int $moduleId, int $total, ?\DateTimeImmutable $now = null): void
    {
        $week = ($now ?? new \DateTimeImmutable())->modify('monday this week')->format('Y-m-d');
        $this->db->executeStatement(
            'INSERT INTO score_history (module_id, week, score) VALUES (?, ?, ?)
             ON CONFLICT (module_id, week) DO UPDATE SET score = EXCLUDED.score WHERE score_history.score <> EXCLUDED.score',
            [$moduleId, $week, $total],
        );
    }

    /** @return array<int, array<string, float>> module id => criterion => raw points */
    public function all(): array
    {
        $out = [];
        foreach ($this->db->fetchAllAssociative('SELECT module_id, criterion, raw FROM score_item') as $r) {
            $out[(int) $r['module_id']][$r['criterion']] = (float) $r['raw'];
        }

        return $out;
    }

    /** @return list<array{week: string, score: int}> */
    public function weeks(int $moduleId): array
    {
        return array_map(static fn ($r) => ['week' => $r['week'], 'score' => (int) $r['score']],
            $this->db->fetchAllAssociative('SELECT week, score FROM score_history WHERE module_id = ? ORDER BY week', [$moduleId]));
    }
}

<?php

namespace App\Catalog;

use Doctrine\DBAL\Connection;

/**
 * One module, one formulation (RM4005): the features a module states with the same words are one
 * feature. It happens when the listings of one module are merged (one Dolistore listing per Dolibarr
 * version, each read by the agent): their features follow the module and kept apart. The one kept is
 * the one a human placed in a class, otherwise the one already placed, otherwise the oldest; the
 * others give it their links (modules, core PRs, relations, members) and are removed.
 */
final class LocalFeatureMerger
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return int features merged into another */
    public function mergeDuplicates(?int $moduleId = null): int
    {
        $groups = $this->db->fetchFirstColumn(
            "SELECT string_agg(id::text, ',' ORDER BY canonical_confirmed DESC, (canonical_id IS NOT NULL) DESC, id)
             FROM feature WHERE source_module_id IS NOT NULL".(null !== $moduleId ? ' AND source_module_id = '.(int) $moduleId : '').'
             GROUP BY source_module_id, LOWER(TRIM(label_fr)) HAVING COUNT(*) > 1',
        );
        $merged = 0;
        foreach ($groups as $ids) {
            $ids = array_map('intval', explode(',', (string) $ids));
            $keep = array_shift($ids);
            foreach ($ids as $dup) {
                $this->db->transactional(fn () => $this->merge($dup, $keep));
                ++$merged;
            }
        }

        return $merged;
    }

    private function merge(int $dup, int $keep): void
    {
        $p = ['dup' => $dup, 'keep' => $keep];
        $this->db->executeStatement('UPDATE coverage c SET feature_id = :keep WHERE feature_id = :dup AND NOT EXISTS (SELECT 1 FROM coverage o WHERE o.module_id = c.module_id AND o.feature_id = :keep)', $p);
        $this->db->executeStatement('UPDATE feature_core_link l SET feature_id = :keep WHERE feature_id = :dup AND NOT EXISTS (SELECT 1 FROM feature_core_link o WHERE o.item_id = l.item_id AND o.feature_id = :keep)', $p);
        $this->db->executeStatement('UPDATE feature_link l SET source_id = :keep WHERE source_id = :dup AND target_id <> :keep AND NOT EXISTS (SELECT 1 FROM feature_link o WHERE o.source_id = :keep AND o.target_id = l.target_id AND o.type = l.type)', $p);
        $this->db->executeStatement('UPDATE feature_link l SET target_id = :keep WHERE target_id = :dup AND source_id <> :keep AND NOT EXISTS (SELECT 1 FROM feature_link o WHERE o.target_id = :keep AND o.source_id = l.source_id AND o.type = l.type)', $p);
        $this->db->executeStatement('UPDATE feature SET canonical_id = :keep WHERE canonical_id = :dup', $p);
        // the class of the one removed, when the one kept has none
        $this->db->executeStatement('UPDATE feature k SET canonical_id = d.canonical_id, canonical_confirmed = d.canonical_confirmed FROM feature d WHERE k.id = :keep AND d.id = :dup AND k.canonical_id IS NULL AND d.canonical_id IS NOT NULL AND d.canonical_id <> k.id', $p);
        $this->db->executeStatement('DELETE FROM feature WHERE id = :dup', ['dup' => $dup]); // the rest of its rows follow (cascade)
    }
}

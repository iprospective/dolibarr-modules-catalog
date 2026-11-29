<?php

namespace App\Quality;

use App\Entity\Module;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A new sum of the stored elements of the scores (RM3975), with the weights of the configuration:
 * nothing collected nor read again — what a change of weights needs. Then the scores of the editors
 * and the contributors, built on the scores of their modules.
 */
final class ScoreRecalculator
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ScoreStore $store,
        private readonly ReputationScorer $reputation,
    ) {
    }

    /** @return array{modules: int, changed: int, seconds: float} */
    public function resum(): array
    {
        $start = microtime(true);
        $db = $this->em->getConnection();
        $items = $this->store->all();
        $weights = QualityScorer::weights();
        $facts = [];
        $changed = 0;
        $db->beginTransaction();
        foreach (array_chunk(array_keys($items), 300) as $chunk) {
            foreach ($this->em->getRepository(Module::class)->findBy(['id' => $chunk]) as $module) {
                $raw = $items[$module->getId()];
                $total = QualityScorer::sum($raw);
                $changed += $db->executeStatement('UPDATE module SET quality_score = ? WHERE id = ? AND quality_score IS DISTINCT FROM ?', [$total, $module->getId(), $total]);
                $this->store->history($module->getId(), $total);
                if (!$module->isTest() && !$module->isForkOnly()) {
                    $criteria = [];
                    foreach (QualityScorer::CRITERIA as $key => [, $default]) {
                        $criteria[] = ['key' => $key, 'points' => $default > 0 ? ($raw[$key] ?? 0) * $weights[$key] / $default : 0];
                    }
                    $facts[$module->getId()] = ReputationScorer::contribution(['total' => $total, 'criteria' => $criteria], $module);
                }
            }
            $this->em->clear();
        }
        $db->commit();
        $this->reputation->run($facts);

        return ['modules' => \count($items), 'changed' => $changed, 'seconds' => round(microtime(true) - $start, 1)];
    }
}

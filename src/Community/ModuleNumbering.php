<?php

namespace App\Community;

use App\Entity\Module;
use App\Entity\ModuleIdRange;
use Doctrine\ORM\EntityManagerInterface;

/**
 * What the number of a module says (RM3942): reserved by whom on the wiki, in the range of the
 * core, in the common range, or not reserved at all.
 */
final class ModuleNumbering
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function range(int $numero): ?ModuleIdRange
    {
        return $this->em->createQuery('SELECT r, e FROM '.ModuleIdRange::class.' r LEFT JOIN r.editor e WHERE r.start <= :n AND r.end >= :n ORDER BY r.free ASC, r.end - r.start ASC')
            ->setParameter('n', $numero)->setMaxResults(1)->getOneOrNullResult();
    }

    /** @return ?array{tone: string, text: string, range: ?ModuleIdRange} */
    public function describe(Module $module): ?array
    {
        $n = $module->getNumero();
        if (null === $n || $module->isCore()) {
            return null;
        }
        if ($n < 95000) {
            return ['tone' => 'warn', 'text' => 'dans la plage réservée aux modules du cœur : risque de conflit', 'range' => null];
        }
        if ($n < 100000) {
            return ['tone' => 'ok', 'text' => 'plage des modules communautaires (dépôt dolibarr-community-modules)', 'range' => null];
        }
        if ($n >= 500000) {
            return ['tone' => 'warn', 'text' => 'plage commune, non réservable : risque de conflit avec un autre module', 'range' => null];
        }
        $range = $this->range($n);
        if (null === $range || $range->isFree()) {
            return ['tone' => 'warn', 'text' => 'numéro non réservé sur le wiki', 'range' => $range];
        }
        $mine = null === $range->getEditor() || null === $module->getEditor() || $range->getEditor() === $module->getEditor();

        return $mine
            ? ['tone' => 'ok', 'text' => 'plage réservée par '.$range->getOwner(), 'range' => $range]
            : ['tone' => 'warn', 'text' => 'plage réservée par '.$range->getOwner().', pas par son éditeur', 'range' => $range];
    }
}

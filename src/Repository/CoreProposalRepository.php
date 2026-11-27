<?php

namespace App\Repository;

use App\Entity\CoreProposal;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CoreProposal> */
class CoreProposalRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CoreProposal::class);
    }

    /** @return CoreProposal[] */
    public function search(?string $query, ?string $state, bool $featuresOnly, int $limit = 500): array
    {
        $qb = $this->createQueryBuilder('p')->orderBy('p.createdAt', 'DESC')->setMaxResults($limit);
        if (null !== $query && '' !== trim($query)) {
            $qb->andWhere('LOWER(p.title) LIKE :q')->setParameter('q', '%'.mb_strtolower(trim($query)).'%');
        }
        if (null !== $state && '' !== $state) {
            $qb->andWhere('p.state = :state')->setParameter('state', $state);
        }
        if ($featuresOnly) {
            $qb->andWhere('p.featureLike = true');
        }

        return $qb->getQuery()->getResult();
    }

    public function countBy(?string $state, bool $featuresOnly): int
    {
        $qb = $this->createQueryBuilder('p')->select('COUNT(p.id)');
        if (null !== $state && '' !== $state) {
            $qb->andWhere('p.state = :state')->setParameter('state', $state);
        }
        if ($featuresOnly) {
            $qb->andWhere('p.featureLike = true');
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }
}

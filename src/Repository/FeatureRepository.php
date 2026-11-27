<?php

namespace App\Repository;

use App\Entity\Feature;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Feature> */
class FeatureRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Feature::class);
    }

    public function findOneByRef(string $ref): ?Feature
    {
        return $this->findOneBy(['ref' => $ref]);
    }

    /** @return Feature[] */
    public function search(?string $query = null, ?bool $local = null): array
    {
        $qb = $this->createQueryBuilder('f')
            ->leftJoin('f.sourceModule', 'm')->addSelect('m')
            ->orderBy('f.ref', 'ASC');
        if (null !== $query && '' !== trim($query)) {
            $qb->andWhere('LOWER(f.ref) LIKE :q OR LOWER(f.labelFr) LIKE :q OR LOWER(f.labelEn) LIKE :q')
               ->setParameter('q', '%'.mb_strtolower(trim($query)).'%');
        }
        if (true === $local) {
            $qb->andWhere('f.sourceModule IS NOT NULL');
        } elseif (false === $local) {
            $qb->andWhere('f.sourceModule IS NULL');
        }

        return $qb->getQuery()->getResult();
    }
}

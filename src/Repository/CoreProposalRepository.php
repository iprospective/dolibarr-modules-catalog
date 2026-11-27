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

    public function searchQuery(?string $query, ?string $state, bool $featuresOnly): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('p')->orderBy('p.createdAt', 'DESC')->addOrderBy('p.number', 'DESC');
        if (null !== $query && '' !== trim($query)) {
            $qb->andWhere('LOWER(p.title) LIKE :q')->setParameter('q', '%'.mb_strtolower(trim($query)).'%');
        }
        if (null !== $state && '' !== $state) {
            $qb->andWhere('p.state = :state')->setParameter('state', $state);
        }
        if ($featuresOnly) {
            $qb->andWhere('p.featureLike = true');
        }

        return $qb;
    }

    /**
     * Pull requests whose title shares distinctive words with a feature (text
     * matching only: a lead to check, not an assertion).
     *
     * @param list<string> $words
     *
     * @return list<array{proposal: CoreProposal, score: int}>
     */
    public function matchingTitle(array $words, int $minShared = 2, int $limit = 15): array
    {
        $words = array_values(array_unique(array_filter($words, static fn (string $w) => mb_strlen($w) >= 4)));
        if ([] === $words) {
            return [];
        }
        $score = [];
        $qb = $this->createQueryBuilder('p');
        $or = $qb->expr()->orX();
        foreach ($words as $i => $word) {
            $or->add('LOWER(p.title) LIKE :w'.$i);
            $qb->setParameter('w'.$i, '%'.mb_strtolower($word).'%');
        }
        $candidates = $qb->where($or)->setMaxResults(2000)->getQuery()->getResult();
        $need = min($minShared, count($words));
        $out = [];
        foreach ($candidates as $p) {
            $title = mb_strtolower($p->getTitle());
            $n = count(array_filter($words, static fn (string $w) => str_contains($title, mb_strtolower($w))));
            if ($n >= $need) {
                $out[] = ['proposal' => $p, 'score' => $n];
            }
        }
        usort($out, static fn ($a, $b) => [$b['score'], (int) $b['proposal']->isFeatureLike(), $b['proposal']->getCreatedAt()] <=> [$a['score'], (int) $a['proposal']->isFeatureLike(), $a['proposal']->getCreatedAt()]);

        return array_slice($out, 0, $limit);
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

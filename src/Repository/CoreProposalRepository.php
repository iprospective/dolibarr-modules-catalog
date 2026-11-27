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

    public function searchQuery(?string $query, ?string $state, bool $featuresOnly, ?string $kind = null, bool $linkedOnly = false): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('p')->orderBy('p.createdAt', 'DESC')->addOrderBy('p.number', 'DESC');
        if (null !== $kind && '' !== $kind) {
            $qb->andWhere('p.kind = :kind')->setParameter('kind', $kind);
        }
        if ($linkedOnly) {
            $qb->andWhere('EXISTS (SELECT 1 FROM App\Entity\FeatureCoreLink l WHERE l.item = p)');
        }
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

    /** @return array<int, CoreProposal> items of the given numbers, indexed by number */
    public function byNumbers(array $numbers, string $repository = 'Dolibarr/dolibarr'): array
    {
        if ([] === $numbers) {
            return [];
        }
        $out = [];
        foreach ($this->findBy(['repository' => $repository, 'number' => array_values(array_unique($numbers))]) as $p) {
            $out[$p->getNumber()] = $p;
        }

        return $out;
    }

    /** @return CoreProposal[] items whose title or body cite this one */
    public function citing(CoreProposal $item): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $ids = $conn->fetchFirstColumn('SELECT id FROM core_proposal WHERE repository = ? AND refs::jsonb @> ?::jsonb', [$item->getRepository(), json_encode([$item->getNumber()])]);

        return [] === $ids ? [] : $this->findBy(['id' => $ids], ['number' => 'DESC']);
    }

    /**
     * Feature links of a set of items, indexed by item id.
     *
     * @return array<int, list<\App\Entity\FeatureCoreLink>>
     */
    public function featureLinks(array $items): array
    {
        if ([] === $items) {
            return [];
        }
        $out = [];
        $links = $this->getEntityManager()->createQueryBuilder()->select('l', 'f')
            ->from(\App\Entity\FeatureCoreLink::class, 'l')->join('l.feature', 'f')
            ->where('l.item IN (:items)')->setParameter('items', $items)
            ->orderBy('l.confidence', 'DESC')->getQuery()->getResult();
        foreach ($links as $l) {
            $out[$l->getItem()->getId()][] = $l;
        }

        return $out;
    }

    public function countBy(?string $state, bool $featuresOnly, ?string $kind = null): int
    {
        $qb = $this->createQueryBuilder('p')->select('COUNT(p.id)');
        if (null !== $kind) {
            $qb->andWhere('p.kind = :kind')->setParameter('kind', $kind);
        }
        if (null !== $state && '' !== $state) {
            $qb->andWhere('p.state = :state')->setParameter('state', $state);
        }
        if ($featuresOnly) {
            $qb->andWhere('p.featureLike = true');
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }
}

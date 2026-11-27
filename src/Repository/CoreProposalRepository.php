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

    /** Natures offered by the list filter: value => label. */
    public const NATURES = [
        'pr_unmerged' => 'PR non mergées',
        'pr_open' => 'PR ouvertes',
        'pr_closed_unmerged' => 'PR fermées sans merge',
        'pr_merged' => 'PR mergées',
        'pr' => 'toutes les PR',
        'issue_open' => 'tickets ouverts',
        'issue_closed' => 'tickets fermés',
        'issue' => 'tous les tickets',
    ];

    /**
     * PR and issues of the core, filtered column by column (f[...]): title, nature (see NATURES),
     * type (feature|fix), linked (yes|no: tied to a feature), author, thumbs (≥ N), year.
     */
    public function listQuery(\App\Pagination\TableState $state): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('p');
        if (null !== $v = $state->like('title')) {
            $qb->andWhere('LOWER(p.title) LIKE :ftitle')->setParameter('ftitle', $v);
        }
        $nature = $state->filter('nature');
        if (null !== $nature && isset(self::NATURES[$nature])) {
            [$kind, $st] = array_pad(explode('_', $nature, 2), 2, null);
            $qb->andWhere('p.kind = :fkind')->setParameter('fkind', $kind);
            match ($st) {
                null => null,
                'unmerged' => $qb->andWhere("p.state IN ('open', 'closed_unmerged')"),
                default => $qb->andWhere('p.state = :fstate')->setParameter('fstate', $st),
            };
        }
        match ($state->filter('type')) {
            'feature' => $qb->andWhere('p.featureLike = true'),
            'fix' => $qb->andWhere('p.featureLike = false'),
            default => null,
        };
        match ($state->filter('linked')) {
            'yes' => $qb->andWhere('EXISTS (SELECT 1 FROM App\Entity\FeatureCoreLink l WHERE l.item = p)'),
            'no' => $qb->andWhere('NOT EXISTS (SELECT 1 FROM App\Entity\FeatureCoreLink l WHERE l.item = p)'),
            default => null,
        };
        if (null !== $v = $state->like('author')) {
            $qb->andWhere('LOWER(p.authorLogin) LIKE :fauthor')->setParameter('fauthor', $v);
        }
        if (null !== $v = $state->filter('thumbs')) {
            $qb->andWhere('p.thumbsUp >= :fthumbs')->setParameter('fthumbs', max(1, (int) $v));
        }
        if (null !== ($v = $state->filter('year')) && preg_match('/^\d{4}$/', $v)) {
            $qb->andWhere('p.createdAt >= :fy1 AND p.createdAt < :fy2')
                ->setParameter('fy1', new \DateTimeImmutable($v.'-01-01'))->setParameter('fy2', new \DateTimeImmutable(((int) $v + 1).'-01-01'));
        }

        return $state->applySort($qb, 'p.number');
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

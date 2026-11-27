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
        return $this->searchQuery($query, $local)->getQuery()->getResult();
    }

    public function searchQuery(?string $query = null, ?bool $local = null, ?string $domain = null, ?string $origin = null): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('f')
            ->leftJoin('f.sourceModule', 'm')->addSelect('m')
            ->orderBy('f.ref', 'ASC');
        if (null !== $query && '' !== trim($query)) {
            $qb->andWhere('LOWER(f.ref) LIKE :q OR LOWER(f.labelFr) LIKE :q OR LOWER(f.labelEn) LIKE :q')
               ->setParameter('q', '%'.mb_strtolower(trim($query)).'%');
        }
        if (null !== $origin && '' !== $origin) {
            $qb->andWhere('f.origin = :origin')->setParameter('origin', $origin);
        }
        if (null !== $domain && '' !== $domain) {
            $qb->andWhere('f.domain = :domain')->setParameter('domain', $domain);
        }
        if (true === $local) {
            $qb->andWhere('f.sourceModule IS NOT NULL');
        } elseif (false === $local) {
            $qb->andWhere('f.sourceModule IS NULL');
        }

        return $qb;
    }

    /**
     * Coverages of a feature, best first.
     *
     * @param list<\App\Enum\CoverageDegree>|null $degrees
     */
    public function coveragesQuery(Feature $feature, ?array $degrees = null): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('c', 'm')
            ->from(\App\Entity\Coverage::class, 'c')
            ->join('c.module', 'm')
            ->where('c.feature = :f')->setParameter('f', $feature)
            ->orderBy('c.validated', 'DESC')->addOrderBy('c.degree', 'ASC')->addOrderBy('c.confidence', 'DESC')->addOrderBy('m.name', 'ASC');
        if (null !== $degrees) {
            $qb->andWhere('c.degree IN (:degrees)')->setParameter('degrees', $degrees);
        }

        return $qb;
    }

    /** @return \App\Entity\FeatureCoreLink[] core PRs / issues linked to the feature, most wanted first */
    public function coreLinks(Feature $feature, string $kind): array
    {
        return $this->getEntityManager()->createQueryBuilder()->select('l', 'p')
            ->from(\App\Entity\FeatureCoreLink::class, 'l')->join('l.item', 'p')
            ->where('l.feature = :f')->andWhere('p.kind = :kind')
            ->setParameter('f', $feature)->setParameter('kind', $kind)
            ->orderBy('p.thumbsUp', 'DESC')->addOrderBy('p.createdAt', 'DESC')
            ->setMaxResults(200)->getQuery()->getResult();
    }

    /** @return \App\Entity\FeatureLink[] links pointing TO this feature (who includes it, who depends on it…) */
    public function incomingLinks(Feature $feature): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('l', 's')->from(\App\Entity\FeatureLink::class, 'l')->join('l.source', 's')
            ->where('l.target = :f')->setParameter('f', $feature)
            ->orderBy('s.ref', 'ASC')->getQuery()->getResult();
    }

    /** All relations between features, for the dependency page. */
    public function linksQuery(?\App\Enum\FeatureLinkType $type = null, ?string $domain = null): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('l', 's', 't')->from(\App\Entity\FeatureLink::class, 'l')
            ->join('l.source', 's')->join('l.target', 't')
            ->orderBy('s.domain', 'ASC')->addOrderBy('s.ref', 'ASC')->addOrderBy('l.type', 'ASC')->addOrderBy('t.ref', 'ASC');
        if (null !== $type) {
            $qb->andWhere('l.type = :type')->setParameter('type', $type);
        }
        if (null !== $domain && '' !== $domain) {
            $qb->andWhere('s.domain = :domain OR t.domain = :domain')->setParameter('domain', $domain);
        }

        return $qb;
    }

    /** @return Feature[] other catalogue features of the same domain */
    public function siblings(Feature $feature): array
    {
        if (null === $feature->getDomain()) {
            return [];
        }

        return $this->createQueryBuilder('f')
            ->where('f.domain = :d')->andWhere('f != :f')->andWhere('f.sourceModule IS NULL')
            ->setParameter('d', $feature->getDomain())->setParameter('f', $feature)
            ->orderBy('f.importance', 'DESC')->addOrderBy('f.labelFr', 'ASC')
            ->getQuery()->getResult();
    }

    /** @return list<string> */
    public function domains(): array
    {
        return $this->createQueryBuilder('f')->select('DISTINCT f.domain')->where('f.domain IS NOT NULL')
            ->orderBy('f.domain', 'ASC')->getQuery()->getSingleColumnResult();
    }

    /** Figures of the feature page: modules, editors, cheapest, free. */
    public function coverageStats(Feature $feature): array
    {
        $row = $this->getEntityManager()->createQueryBuilder()
            ->select('COUNT(DISTINCT m.id) AS modules, COUNT(DISTINCT m.editor) AS editors, MIN(CASE WHEN m.priceEur > 0 THEN m.priceEur ELSE :none END) AS minPrice, SUM(CASE WHEN m.priceEur = 0 THEN 1 ELSE 0 END) AS free')
            ->from(\App\Entity\Coverage::class, 'c')->join('c.module', 'm')
            ->where('c.feature = :f')->andWhere('c.degree IN (:implemented)')
            ->setParameter('f', $feature)->setParameter('none', null)
            ->setParameter('implemented', [\App\Enum\CoverageDegree::Complete, \App\Enum\CoverageDegree::Partial])
            ->getQuery()->getSingleResult();

        return ['modules' => (int) $row['modules'], 'editors' => (int) $row['editors'], 'minPrice' => null !== $row['minPrice'] ? (float) $row['minPrice'] : null, 'free' => (int) $row['free']];
    }
}

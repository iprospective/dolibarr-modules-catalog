<?php

namespace App\Repository;

use App\Entity\Editor;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Editor> */
class EditorRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Editor::class);
    }

    public function findOneBySlug(string $slug): ?Editor
    {
        return $this->findOneBy(['slug' => $slug]);
    }

    /**
     * Editors with their number of (non-core) modules, most prolific first.
     *
     * @return list<array{editor: Editor, n: int, categories: int}>
     */
    public function ranked(int $offset, int $limit, ?string $query = null): array
    {
        $qb = $this->createQueryBuilder('e')
            ->select('e AS editor, COUNT(m.id) AS n, COUNT(DISTINCT m.category) AS categories')
            ->join('App\Entity\Module', 'm', 'WITH', 'm.editor = e AND m.core = false')
            ->groupBy('e.id')->orderBy('n', 'DESC')->addOrderBy('e.name', 'ASC')
            ->setFirstResult($offset)->setMaxResults($limit);
        $this->filter($qb, $query);

        return array_map(static fn (array $r) => ['editor' => $r['editor'], 'n' => (int) $r['n'], 'categories' => (int) $r['categories']], $qb->getQuery()->getResult());
    }

    public function countRanked(?string $query = null): int
    {
        $qb = $this->createQueryBuilder('e')->select('COUNT(DISTINCT e.id)')
            ->join('App\Entity\Module', 'm', 'WITH', 'm.editor = e AND m.core = false');
        $this->filter($qb, $query);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /** Aggregates shown on the editor page. */
    public function stats(Editor $editor): array
    {
        $em = $this->getEntityManager();
        $base = $em->createQueryBuilder()->from('App\Entity\Module', 'm')->where('m.editor = :e')->andWhere('m.core = false')->setParameter('e', $editor);

        $row = (clone $base)->select('COUNT(m.id) AS n, MIN(m.priceEur) AS minPrice, MAX(m.priceEur) AS maxPrice, SUM(CASE WHEN m.priceEur = 0 THEN 1 ELSE 0 END) AS free, SUM(CASE WHEN m.priceEur > 0 THEN 1 ELSE 0 END) AS paid')
            ->getQuery()->getSingleResult();
        $categories = (clone $base)->select('m.category AS label, COUNT(m.id) AS n')->andWhere('m.category IS NOT NULL')
            ->groupBy('m.category')->orderBy('n', 'DESC')->getQuery()->getArrayResult();
        $sources = (clone $base)->select('s.type AS type, COUNT(DISTINCT m.id) AS n')->join('m.sources', 's')
            ->groupBy('s.type')->orderBy('n', 'DESC')->getQuery()->getArrayResult();
        $releases = (clone $base)->select('MIN(r.dolibarrMin) AS dolMin, MAX(r.dolibarrMax) AS dolMax, MAX(r.dolibarrMin) AS dolMinMax, MAX(r.releasedAt) AS lastRelease')
            ->join('m.releases', 'r')->getQuery()->getSingleResult();
        $features = $em->createQueryBuilder()->select('f.ref AS ref, f.labelFr AS label, COUNT(DISTINCT m.id) AS n')
            ->from('App\Entity\Coverage', 'c')->join('c.module', 'm')->join('c.feature', 'f')
            ->where('m.editor = :e')->andWhere('f.sourceModule IS NULL')->setParameter('e', $editor)
            ->groupBy('f.ref, f.labelFr')->orderBy('n', 'DESC')->addOrderBy('f.ref', 'ASC')
            ->getQuery()->getArrayResult();

        return [
            'modules' => (int) $row['n'],
            'free' => (int) $row['free'],
            'paid' => (int) $row['paid'],
            'minPrice' => null !== $row['minPrice'] ? (float) $row['minPrice'] : null,
            'maxPrice' => null !== $row['maxPrice'] ? (float) $row['maxPrice'] : null,
            'categories' => $categories,
            'sources' => $sources,
            'dolibarrMin' => $releases['dolMin'],
            'dolibarrMax' => $releases['dolMax'] ?? $releases['dolMinMax'],
            'lastRelease' => $releases['lastRelease'],
            'features' => $features,
        ];
    }

    private function filter(\Doctrine\ORM\QueryBuilder $qb, ?string $query): void
    {
        if (null !== $query && '' !== trim($query)) {
            $qb->andWhere('LOWER(e.name) LIKE :q OR LOWER(e.website) LIKE :q')->setParameter('q', '%'.mb_strtolower(trim($query)).'%');
        }
    }
}

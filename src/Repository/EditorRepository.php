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
     * Editors with their number of (non-core) modules and categories, one row per editor:
     * ['editor' => Editor, 'n' => int, 'categories' => int].
     * Filters (f[...]): name (name or website), website (yes|no), country, min (modules ≥ N).
     */
    public function ranked(int $offset, int $limit, \App\Pagination\TableState $state): array
    {
        $qb = $this->rankedBase($state)->select('e AS editor, COUNT(m.id) AS n, COUNT(DISTINCT m.category) AS categories');
        $state->applySort($qb, 'e.name');
        $qb->setFirstResult($offset)->setMaxResults($limit);

        return array_map(static fn (array $r) => ['editor' => $r['editor'], 'n' => (int) $r['n'], 'categories' => (int) $r['categories']], $qb->getQuery()->getResult());
    }

    public function countRanked(\App\Pagination\TableState $state): int
    {
        return count($this->rankedBase($state)->select('e.id')->getQuery()->getScalarResult());
    }

    /** @return list<string> */
    public function countries(): array
    {
        return array_column($this->createQueryBuilder('e')->select('DISTINCT e.country')->where('e.country IS NOT NULL')->orderBy('e.country')->getQuery()->getScalarResult(), 'country');
    }

    private function rankedBase(\App\Pagination\TableState $state): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('e')
            ->join('App\Entity\Module', 'm', 'WITH', "m.editor = e AND m.core = false AND m.forkOnly = false AND (m.testFlag IS NULL OR m.testFlag = 'admin:real')")
            ->groupBy('e.id');
        if (null !== $v = $state->like('name')) {
            $qb->andWhere('LOWER(e.name) LIKE :fname OR LOWER(e.website) LIKE :fname')->setParameter('fname', $v);
        }
        match ($state->filter('website')) {
            'yes' => $qb->andWhere('e.website IS NOT NULL'),
            'no' => $qb->andWhere('e.website IS NULL'),
            default => null,
        };
        if (null !== $v = $state->filter('country')) {
            $qb->andWhere('e.country = :fcountry')->setParameter('fcountry', $v);
        }
        match ($state->filter('partner')) {
            'yes' => $qb->andWhere('e.preferredPartner = true'),
            'no' => $qb->andWhere('e.preferredPartner = false'),
            default => null,
        };
        if (null !== $v = $state->filter('activity')) {
            $qb->andWhere('e.activity = :factivity')->setParameter('factivity', $v);
        }
        if (null !== $v = $state->filter('min')) {
            $qb->having('COUNT(m.id) >= :fmin')->setParameter('fmin', max(1, (int) $v));
        }

        return $qb;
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
        // the features of its modules, each by its equivalence class (its representative): a wording of
        // a module without a class is shown as it is; what a module abandoned does not count
        $features = $em->getConnection()->fetchAllAssociative(<<<'SQL'
            SELECT r.ref, r.label_fr AS label, COUNT(DISTINCT m.id) AS n,
                   json_agg(DISTINCT jsonb_build_object('key', m.module_key, 'name', m.name)) AS modules
            FROM coverage c JOIN module m ON m.id = c.module_id JOIN feature f ON f.id = c.feature_id
                 JOIN feature r ON r.id = COALESCE(f.canonical_id, f.id)
            WHERE m.editor_id = ? AND NOT m.core AND c.degree <> 'abandoned'
            GROUP BY r.ref, r.label_fr ORDER BY n DESC, r.ref
            SQL, [$editor->getId()]);
        foreach ($features as &$f) {
            $f['modules'] = json_decode((string) $f['modules'], true) ?: [];
            usort($f['modules'], static fn ($a, $b) => strcasecmp((string) $a['name'], (string) $b['name']));
        }
        unset($f);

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

    /**
     * GitHub forks of other publishers' modules, held by the accounts of this editor: its
     * contributions (not its modules). Rows: module_key, name, repository, parent, pushed_at.
     *
     * @return list<array<string, mixed>>
     */
    public function forks(Editor $editor): array
    {
        $owners = array_map('strtolower', $editor->getGithubOwners());
        if ([] === $owners) {
            return [];
        }

        return $this->getEntityManager()->getConnection()->fetchAllAssociative(<<<'SQL'
            SELECT m.module_key, m.name, s.payload->>'repository' AS repository, s.payload->>'fork_parent' AS parent, s.payload->>'pushed_at' AS pushed_at
            FROM module_source s JOIN module m ON m.id = s.module_id
            WHERE s.type = 'github' AND (s.payload->>'fork')::boolean IS TRUE AND LOWER(s.payload->>'owner') = ANY(string_to_array(:owners, ','))
            ORDER BY s.payload->>'pushed_at' DESC NULLS LAST
            SQL, ['owners' => implode(',', $owners)]);
    }
}

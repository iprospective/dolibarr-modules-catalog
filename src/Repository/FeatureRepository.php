<?php

namespace App\Repository;

use App\Entity\Feature;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Feature> */
class FeatureRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry, private readonly \App\Search\FeatureSearch $search)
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

    /** table => [column pointing to the feature, the other columns of its unique key] */
    private const LINKS = [
        ['feature_core_link', 'feature_id', ['item_id']],
        ['feature_hook', 'feature_id', ['hook_id']],
        ['feature_trigger', 'feature_id', ['trigger_id']],
        ['coverage', 'feature_id', ['module_id']],
        ['feature_link', 'source_id', ['target_id', 'type']],
        ['feature_link', 'target_id', ['source_id', 'type']],
    ];

    /**
     * Moves what points to feature $from onto feature $to (RM4010): the links to the core, the hooks and
     * triggers, the coverages, the relations between classes — before $from is removed, so that the
     * cascade removes nothing that still has a meaning. A link $to already has is not doubled; a relation
     * that would join $to to itself is dropped.
     *
     * @return int links moved
     */
    public function moveLinks(int $from, int $to): int
    {
        if ($from === $to) {
            return 0;
        }
        $db = $this->getEntityManager()->getConnection();
        $moved = 0;
        foreach (self::LINKS as [$table, $col, $others]) {
            $same = implode(' AND ', array_map(static fn ($c) => "t2.$c = t.$c", $others));
            $self = 'feature_link' === $table ? ' AND t.'.('source_id' === $col ? 'target_id' : 'source_id').' <> :to' : '';
            $moved += $db->executeStatement("UPDATE $table t SET $col = :to WHERE t.$col = :from$self AND NOT EXISTS (SELECT 1 FROM $table t2 WHERE t2.$col = :to AND $same)", ['from' => $from, 'to' => $to]);
        }

        return $moved;
    }

    /**
     * Stores, for every feature, how many modules implement it and how many PRs / issues of the core
     * are linked to it — itself or the formulations grouped under it (RM3953): the list sorts and
     * filters on them without counting row by row. Run by app:quality:compute after each collection
     * or batch.
     *
     * @return int features whose figures changed
     */
    public function refreshCounts(): int
    {
        return $this->getEntityManager()->getConnection()->executeStatement(<<<'SQL'
            WITH cov AS (
                SELECT c.feature_id AS f, c.module_id AS m FROM coverage c WHERE c.degree IN ('complete', 'partial')
                UNION
                SELECT x.canonical_id, c.module_id FROM coverage c JOIN feature x ON x.id = c.feature_id WHERE x.canonical_id IS NOT NULL AND c.degree IN ('complete', 'partial')
            ), mods AS (SELECT f, COUNT(DISTINCT m) AS n FROM cov GROUP BY f),
            core AS (
                SELECT f, SUM(n) AS n FROM (
                    SELECT l.feature_id AS f, COUNT(*) AS n FROM feature_core_link l GROUP BY 1
                    UNION ALL
                    SELECT x.canonical_id, COUNT(*) FROM feature_core_link l JOIN feature x ON x.id = l.feature_id WHERE x.canonical_id IS NOT NULL GROUP BY 1
                ) u GROUP BY f
            )
            UPDATE feature f SET module_count = COALESCE(mods.n, 0), core_count = COALESCE(core.n, 0)
            FROM feature f2 LEFT JOIN mods ON mods.f = f2.id LEFT JOIN core ON core.f = f2.id
            WHERE f.id = f2.id AND (f.module_count <> COALESCE(mods.n, 0) OR f.core_count <> COALESCE(core.n, 0))
            SQL);
    }

    /**
     * The feature list with its figures: modules implementing it (itself or
     * the formulations grouped under it) and core PRs / issues linked to it.
     * Rows: [0 => Feature, 'nmods' => int, 'ncore' => int].
     */
    public function listQuery(\App\Pagination\TableState $state): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('f')
            ->leftJoin('f.sourceModule', 'm')->addSelect('m')
            ->leftJoin('f.canonical', 'can')->addSelect('can')
            // the figures stored by refreshCounts() (RM3953), not counted row by row
            ->addSelect('f.moduleCount AS nmods', 'f.coreCount AS ncore');
        if (null !== $v = $state->like('label')) {
            // a class is found by its formulations too (full text)
            $qb->andWhere('LOWER(f.labelFr) LIKE :flabel OR LOWER(f.labelEn) LIKE :flabel OR LOWER(f.ref) LIKE :flabel OR f.id IN (:fclasses)')->setParameter('flabel', $v)
                ->setParameter('fclasses', array_keys($this->search->classes((string) $state->filter('label')) ?? []) ?: [0]);
        }
        if (null !== $v = $state->filter('domain')) {
            $qb->andWhere('f.domain = :fdomain OR f.domain LIKE :fdomainsub')->setParameter('fdomain', $v)->setParameter('fdomainsub', $v.'/%'); // a domain includes its subdomains
        }
        if (null !== $v = $state->filter('importance')) {
            $qb->andWhere('f.importance >= :fimp')->setParameter('fimp', (int) $v);
        }
        if (null !== $v = $state->filter('origin')) {
            $qb->andWhere('f.origin = :forigin')->setParameter('forigin', $v);
        }
        if (null !== $v = $state->like('module')) {
            $qb->andWhere('LOWER(m.name) LIKE :fmodule')->setParameter('fmodule', $v);
        }
        match ($state->filter('class')) {
            'member' => $qb->andWhere('f.canonical IS NOT NULL'),
            'class' => $qb->andWhere('EXISTS (SELECT 1 FROM App\Entity\Feature fm WHERE fm.canonical = f)'),
            'alone' => $qb->andWhere('f.canonical IS NULL')->andWhere('NOT EXISTS (SELECT 1 FROM App\Entity\Feature fm2 WHERE fm2.canonical = f)'),
            'not_member' => $qb->andWhere('f.canonical IS NULL'),
            default => null,
        };
        match ($state->filter('implemented')) {
            'yes' => $qb->andWhere('f.moduleCount > 0'),
            'no' => $qb->andWhere('f.moduleCount = 0'),
            default => null,
        };
        match ($state->filter('core')) {
            'yes' => $qb->andWhere('f.coreCount > 0'),
            'no' => $qb->andWhere('f.coreCount = 0'),
            default => null,
        };

        return $state->applySort($qb, 'f.id');
    }

    /**
     * Coverages of a feature, best first.
     *
     * @param list<\App\Enum\CoverageDegree>|null $degrees
     */
    public function coveragesQuery(Feature $feature, ?array $degrees = null): \Doctrine\ORM\QueryBuilder
    {
        // the coverages of the feature AND of the formulations grouped under it
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('c', 'm', 'cf')
            ->from(\App\Entity\Coverage::class, 'c')
            ->join('c.module', 'm')
            ->join('c.feature', 'cf')
            ->where('cf = :f OR cf.canonical = :f')->setParameter('f', $feature)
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

    /**
     * Classes of features for the module search (RM3994), in full text (App\Search\FeatureSearch): their
     * labels, those of the formulations grouped under them and their descriptions; the most relevant first.
     *
     * @return list<array{ref: string, label: string, domain: ?string, members: int, modules: int}>
     */
    public function suggestClasses(string $query, int $limit = 15): array
    {
        $found = $this->search->classes($query, 300);
        if (!$found) {
            return [];
        }
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociativeIndexed(
            'SELECT r.id, r.ref, r.label_fr AS label, r.domain,'
            .' (SELECT COUNT(*) FROM feature x WHERE x.canonical_id = r.id) AS members,'
            ." (SELECT COUNT(DISTINCT c.module_id) FROM coverage c JOIN feature cf ON cf.id = c.feature_id WHERE (cf.id = r.id OR cf.canonical_id = r.id) AND c.degree IN ('complete', 'partial')) AS modules"
            .' FROM feature r WHERE r.id IN (?)',
            [array_keys($found)], [\Doctrine\DBAL\ArrayParameterType::INTEGER],
        );
        // the most relevant first; among them, those implemented by the most modules
        uksort($rows, static fn ($a, $b) => [round($found[$b], 2), (int) $rows[$b]['modules']] <=> [round($found[$a], 2), (int) $rows[$a]['modules']]);

        return array_map(static fn (array $r) => ['ref' => $r['ref'], 'label' => $r['label'], 'domain' => $r['domain'], 'members' => (int) $r['members'], 'modules' => (int) $r['modules']], array_values(\array_slice($rows, 0, max(1, $limit), true)));
    }

    /**
     * The classes of the features named by these refs: each feature is replaced by the representative
     * of its class, so that searching one formulation finds the modules of all the equivalent ones.
     *
     * @param list<string> $refs
     *
     * @return list<array{feature: Feature, members: int}> in the order of the refs, without duplicates
     */
    public function classesOf(array $refs): array
    {
        $refs = array_values(array_unique(array_filter($refs, 'is_string')));
        if (!$refs) {
            return [];
        }
        $byRef = [];
        foreach ($this->createQueryBuilder('f')->leftJoin('f.canonical', 'c')->addSelect('c')->where('f.ref IN (:refs)')->setParameter('refs', $refs)->getQuery()->getResult() as $f) {
            $byRef[$f->getRef()] = $f->getRepresentative();
        }
        $out = [];
        foreach ($refs as $ref) {
            if (isset($byRef[$ref])) {
                $out[$byRef[$ref]->getRef()] ??= $byRef[$ref];
            }
        }
        if (!$out) {
            return [];
        }
        $members = $this->getEntityManager()->getConnection()->fetchAllKeyValue(
            'SELECT canonical_id, COUNT(*) FROM feature WHERE canonical_id IN (?) GROUP BY canonical_id',
            [array_map(static fn (Feature $f) => $f->getId(), $out)], [\Doctrine\DBAL\ArrayParameterType::INTEGER],
        );

        return array_values(array_map(static fn (Feature $f) => ['feature' => $f, 'members' => (int) ($members[$f->getId()] ?? 0)], $out));
    }

    /** @return Feature[] formulations grouped under this feature */
    public function members(Feature $feature): array
    {
        return $this->createQueryBuilder('f')->leftJoin('f.sourceModule', 'm')->addSelect('m')
            ->where('f.canonical = :c')->setParameter('c', $feature)
            ->orderBy('f.labelFr', 'ASC')->getQuery()->getResult();
    }

    /** @return \App\Entity\FeatureSimilarity[] closest features by text (a degree, not an equivalence) */
    public function similar(Feature $feature, int $limit = 12): array
    {
        return $this->getEntityManager()->createQueryBuilder()->select('s', 'o', 'om')
            ->from(\App\Entity\FeatureSimilarity::class, 's')->join('s.similar', 'o')->leftJoin('o.sourceModule', 'om')
            ->where('s.feature = :f')->setParameter('f', $feature)
            ->orderBy('s.score', 'DESC')->setMaxResults($limit)->getQuery()->getResult();
    }

    /**
     * Equivalence classes (a representative and its members), one row per class:
     * ['feature' => Feature, 'members' => int, 'modules' => int].
     * Filters (f[...]): label, origin (referential|grouped), domain, min (formulations ≥ N, default 2),
     * modules (yes|no: described by at least one module), links (yes|no: has relations).
     */
    public function classes(int $offset, int $limit, \App\Pagination\TableState $state): array
    {
        $qb = $this->classesBase($state)
            ->select('f AS feature, COUNT(DISTINCT x.id) AS members, COUNT(DISTINCT xm.id) AS modules');
        $state->applySort($qb, 'f.labelFr');
        $qb->setFirstResult($offset)->setMaxResults($limit);

        $rows = array_map(static fn (array $r) => ['feature' => $r['feature'], 'members' => (int) $r['members'], 'modules' => (int) $r['modules']], $qb->getQuery()->getResult());
        if ($rows) {
            // the relations of the classes of the page and their targets, in one query (not two per row)
            $this->createQueryBuilder('f')->select('f', 'l', 't')->leftJoin('f.links', 'l')->leftJoin('l.target', 't')
                ->where('f IN (:page)')->setParameter('page', array_column($rows, 'feature'))
                ->getQuery()->getResult();
        }

        return $rows;
    }

    public function countClasses(\App\Pagination\TableState $state): int
    {
        return count($this->classesBase($state)->select('f.id')->getQuery()->getScalarResult());
    }

    private function classesBase(\App\Pagination\TableState $state): \Doctrine\ORM\QueryBuilder
    {
        // "formulations" = members + the representative itself when it is a referential feature
        $min = max(2, (int) ($state->filter('min') ?? 2));
        $qb = $this->createQueryBuilder('f')
            ->join(Feature::class, 'x', 'WITH', 'x.canonical = f')
            ->leftJoin('x.sourceModule', 'xm')
            ->groupBy('f.id')->having('COUNT(DISTINCT x.id) >= :min')->setParameter('min', $min - 1);
        if (null !== $v = $state->filter('label')) {
            // its own labels, those of its formulations and their descriptions, in full text
            $qb->andWhere('f.id IN (:fclasses)')->setParameter('fclasses', array_keys($this->search->classes($v) ?? []) ?: [0]);
        }
        if (null !== $v = $state->filter('domain')) {
            $qb->andWhere('f.domain = :fdomain OR f.domain LIKE :fdomainsub')->setParameter('fdomain', $v)->setParameter('fdomainsub', $v.'/%'); // a domain includes its subdomains
        }
        match ($state->filter('origin')) {
            'referential' => $qb->andWhere("f.origin = 'referential'"),
            'grouped' => $qb->andWhere("f.origin <> 'referential'"),
            default => null,
        };
        match ($state->filter('modules')) {
            'yes' => $qb->andHaving('COUNT(DISTINCT xm.id) > 0'),
            'no' => $qb->andHaving('COUNT(DISTINCT xm.id) = 0'),
            default => null,
        };
        match ($state->filter('links')) {
            'yes' => $qb->andWhere('EXISTS (SELECT 1 FROM App\Entity\FeatureLink fl WHERE fl.source = f)'),
            'no' => $qb->andWhere('NOT EXISTS (SELECT 1 FROM App\Entity\FeatureLink fl WHERE fl.source = f)'),
            default => null,
        };

        return $qb;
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

    /** How many classes share its domain (RM4116: shown as a link to them, no longer listed here). */
    public function countSiblings(Feature $feature): int
    {
        if (null === $feature->getDomain()) {
            return 0;
        }

        return (int) $this->createQueryBuilder('f')->select('COUNT(f.id)')
            ->where('f.domain = :d')->andWhere('f != :f')->andWhere('f.sourceModule IS NULL')
            ->setParameter('d', $feature->getDomain())->setParameter('f', $feature)
            ->getQuery()->getSingleScalarResult();
    }

    /**
     * The modules that have each class (itself or one of its formulations).
     *
     * @param list<int> $ids
     *
     * @return array<int, int> class id => modules
     */
    public function moduleCounts(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $rows = $this->getEntityManager()->getConnection()->fetchAllKeyValue(
            "SELECT c.id, COUNT(DISTINCT cv.module_id) FROM feature c JOIN feature f ON f.id = c.id OR f.canonical_id = c.id
             JOIN coverage cv ON cv.feature_id = f.id WHERE c.id IN (?) GROUP BY c.id",
            [array_values(array_unique($ids))], [\Doctrine\DBAL\ArrayParameterType::INTEGER]
        );

        return array_map('intval', $rows);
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
            ->from(\App\Entity\Coverage::class, 'c')->join('c.module', 'm')->join('c.feature', 'cf')
            ->where('cf = :f OR cf.canonical = :f')->andWhere('c.degree IN (:implemented)')
            ->setParameter('f', $feature)->setParameter('none', null)
            ->setParameter('implemented', [\App\Enum\CoverageDegree::Complete, \App\Enum\CoverageDegree::Partial])
            ->getQuery()->getSingleResult();

        return ['modules' => (int) $row['modules'], 'editors' => (int) $row['editors'], 'minPrice' => null !== $row['minPrice'] ? (float) $row['minPrice'] : null, 'free' => (int) $row['free']];
    }

    /**
     * Figures per domain path AND per top-level domain ("stock" counts "stock/lots"…): features
     * (all formulations), classes, modules covering them, editors, core PRs / issues.
     *
     * @return array<string, array{features: int, classes: int, modules: int, editors: int, items: int}>
     */
    public function domainFigures(): array
    {
        $db = $this->getEntityManager()->getConnection();
        $out = [];
        foreach (['f.domain', "split_part(f.domain, '/', 1)"] as $level) {
            $sql = <<<SQL
                SELECT {$level} AS d,
                       COUNT(DISTINCT f.id) AS features,
                       COUNT(DISTINCT f.id) FILTER (WHERE EXISTS (SELECT 1 FROM feature x WHERE x.canonical_id = f.id)) AS classes,
                       COUNT(DISTINCT c.module_id) AS modules,
                       COUNT(DISTINCT m.editor_id) AS editors
                FROM feature f
                LEFT JOIN coverage c ON c.feature_id = f.id AND c.degree IN ('complete', 'partial')
                LEFT JOIN module m ON m.id = c.module_id AND NOT m.core AND NOT m.fork_only AND (m.test_flag IS NULL OR m.test_flag = 'admin:real')
                WHERE f.domain IS NOT NULL
                GROUP BY 1
                SQL;
            foreach ($db->fetchAllAssociative($sql) as $r) {
                $out[$r['d']] = ['features' => (int) $r['features'], 'classes' => (int) $r['classes'], 'modules' => (int) $r['modules'], 'editors' => (int) $r['editors'], 'items' => 0];
            }
            $items = $db->fetchAllKeyValue("SELECT {$level} AS d, COUNT(DISTINCT l.item_id) FROM feature f JOIN feature_core_link l ON l.feature_id = f.id WHERE f.domain IS NOT NULL GROUP BY 1");
            foreach ($items as $d => $n) {
                $out[$d]['items'] = (int) $n;
            }
        }

        return $out;
    }
}

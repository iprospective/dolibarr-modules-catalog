<?php

namespace App\Repository;

use App\Entity\Module;
use App\Entity\ModuleDependency;
use App\Enum\DependencyType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Module> */
class ModuleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Module::class);
    }

    public function findOneByKey(string $key): ?Module
    {
        return $this->findOneBy(['moduleKey' => $key]);
    }

    /**
     * @return Module[]
     */
    public function search(?string $query = null, ?string $family = null, ?bool $core = null, ?string $category = null, ?string $editor = null): array
    {
        return $this->searchQuery($query, $family, $core, $category, $editor)->getQuery()->getResult();
    }

    public function searchQuery(?string $query = null, ?string $family = null, ?bool $core = null, ?string $category = null, ?string $editor = null, ?string $source = null): \Doctrine\ORM\QueryBuilder
    {
        $qb = $this->createQueryBuilder('m')->orderBy('m.name', 'ASC')->addOrderBy('m.id', 'ASC');
        if ('fork_only' === $source) {
            $qb->andWhere('m.forkOnly = true');
        } elseif ('fork' === $source) {
            // payload is a json column: read it in SQL (no LIKE / comparison on json in PostgreSQL)
            $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn("SELECT DISTINCT module_id FROM module_source WHERE type = 'github' AND (payload->>'fork')::boolean IS TRUE");
            $qb->andWhere('m.id IN (:forkIds)')->setParameter('forkIds', [] === $ids ? [0] : array_map('intval', $ids));
        } elseif (null !== $source && null !== ($type = \App\Enum\SourceType::tryFrom($source))) {
            $qb->andWhere('EXISTS (SELECT 1 FROM App\Entity\ModuleSource src WHERE src.module = m AND src.type = :srcType)')->setParameter('srcType', $type);
        }
        if (null !== $query && '' !== trim($query)) {
            $qb->andWhere('LOWER(m.name) LIKE :q OR LOWER(m.moduleKey) LIKE :q OR LOWER(m.description) LIKE :q OR LOWER(m.editorName) LIKE :q')
               ->setParameter('q', '%'.mb_strtolower(trim($query)).'%');
        }
        if (null !== $family && '' !== $family) {
            $qb->andWhere('m.family = :family')->setParameter('family', $family);
        }
        if (null !== $core) {
            $qb->andWhere('m.core = :core')->setParameter('core', $core);
        }
        if (null !== $category && '' !== $category) {
            $qb->andWhere('m.category = :category')->setParameter('category', $category);
        }
        if (null !== $editor && '' !== $editor) {
            // an editor slug (grouped spellings), or a raw editor name
            $qb->leftJoin('m.editor', 'ed')
               ->andWhere('ed.slug = :editor OR m.editorName = :editor')->setParameter('editor', $editor);
        }

        return $qb;
    }

    /** @return array<string, int> category => number of modules */
    public function categories(): array
    {
        $rows = $this->createQueryBuilder('m')
            ->select('m.category AS category, COUNT(m.id) AS n')
            ->where('m.category IS NOT NULL')->andWhere('m.core = false')->andWhere("(m.testFlag IS NULL OR m.testFlag = 'admin:real')")
            ->groupBy('m.category')->orderBy('m.category', 'ASC')
            ->getQuery()->getArrayResult();

        return array_column($rows, 'n', 'category');
    }

    public function countEditors(): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(DISTINCT m.editorName)')
            ->where('m.editorName IS NOT NULL')->andWhere('m.core = false')
            ->getQuery()->getSingleScalarResult();
    }

    /**
     * Editors ranked by number of modules.
     *
     * @return list<array{editor: string, n: int, categories: int}>
     */
    public function editors(int $offset = 0, int $limit = 300): array
    {
        return $this->createQueryBuilder('m')
            ->select('m.editorName AS editor, COUNT(m.id) AS n, COUNT(DISTINCT m.category) AS categories')
            ->where('m.editorName IS NOT NULL')->andWhere('m.core = false')
            ->groupBy('m.editorName')->orderBy('n', 'DESC')->addOrderBy('m.editorName', 'ASC')
            ->setFirstResult($offset)->setMaxResults($limit)
            ->getQuery()->getArrayResult();
    }

    /** @return \App\Entity\ModuleSimilarity[] */
    public function similarTo(Module $module): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('s', 'o')
            ->from(\App\Entity\ModuleSimilarity::class, 's')
            ->join('s.similar', 'o')
            ->where('s.module = :m')->setParameter('m', $module)
            ->orderBy('s.score', 'DESC')
            ->getQuery()->getResult();
    }

    /** @return string[] */
    public function families(): array
    {
        $rows = $this->createQueryBuilder('m')
            ->select('DISTINCT m.family')
            ->where('m.family IS NOT NULL')
            ->orderBy('m.family', 'ASC')
            ->getQuery()->getSingleColumnResult();

        return array_values(array_filter($rows));
    }

    /**
     * Modules whose descriptor declares a relation of $type towards $key
     * (e.g. who depends on this module).
     *
     * @return ModuleDependency[]
     */
    public function findIncoming(string $key, DependencyType $type): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('d', 'm')
            ->from(ModuleDependency::class, 'd')
            ->join('d.module', 'm')
            ->where('d.targetKey = :key')
            ->andWhere('d.type = :type')
            ->setParameter('key', $key)
            ->setParameter('type', $type)
            ->orderBy('m.name', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * All "depends" edges, for the dependency graph.
     *
     * @return ModuleDependency[]
     */
    public function allDependsEdges(bool $includeCore = false): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select('d', 'm')
            ->from(ModuleDependency::class, 'd')
            ->join('d.module', 'm')
            ->where('d.type = :type')
            ->setParameter('type', DependencyType::Depends)
            ->orderBy('m.name', 'ASC')->addOrderBy('d.targetKey', 'ASC');
        if (!$includeCore) {
            $qb->andWhere('m.core = false');
        }

        return $qb->getQuery()->getResult();
    }

    /** @return Module[] */
    public function findBySourceReference(\App\Enum\SourceType $type, string $reference): array
    {
        return $this->createQueryBuilder('m')
            ->join('m.sources', 's')
            ->where('s.type = :type')->andWhere('s.reference = :ref')
            ->setParameter('type', $type)->setParameter('ref', $reference)
            ->getQuery()->getResult();
    }

    /**
     * Modules a store product may be matched with: catalogued from a descriptor
     * (not store-only) and not yet linked to a store product.
     *
     * @return Module[]
     */
    public function findStoreMatchCandidates(\App\Enum\SourceType $type = \App\Enum\SourceType::Dolistore): array
    {
        return $this->createQueryBuilder('m')
            ->where("m.className <> ''")
            ->andWhere('NOT EXISTS (SELECT 1 FROM App\Entity\ModuleSource s WHERE s.module = m AND s.type = :type)')
            ->setParameter('type', $type)
            ->getQuery()->getResult();
    }

    /** @return array<string, Module> indexed by key */
    public function indexByKeys(array $keys): array
    {
        if ([] === $keys) {
            return [];
        }
        $out = [];
        foreach ($this->findBy(['moduleKey' => array_values(array_unique($keys))]) as $module) {
            $out[$module->getModuleKey()] = $module;
        }

        return $out;
    }
}

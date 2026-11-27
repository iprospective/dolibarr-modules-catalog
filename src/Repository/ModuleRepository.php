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
    public function search(?string $query = null, ?string $family = null, ?bool $core = null): array
    {
        $qb = $this->createQueryBuilder('m')->orderBy('m.name', 'ASC');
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

        return $qb->getQuery()->getResult();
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
            ->setParameter('type', DependencyType::Depends);
        if (!$includeCore) {
            $qb->andWhere('m.core = false');
        }

        return $qb->getQuery()->getResult();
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

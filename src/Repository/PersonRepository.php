<?php

namespace App\Repository;

use App\Entity\Person;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Person> */
class PersonRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Person::class);
    }

    /** Finds by login, else by normalized name among people without login; creates otherwise (not persisted). */
    public function resolve(?string $login, string $name, array &$cache = []): Person
    {
        $login = null !== $login && '' !== $login ? mb_strtolower($login) : null;
        $ck = null !== $login ? 'l:'.$login : 'n:'.Person::key($name);
        if (isset($cache[$ck])) {
            return $cache[$ck];
        }
        $person = null !== $login ? $this->findOneBy(['login' => $login]) : null;
        if (null === $person) {
            $person = $this->findOneBy(['nameKey' => Person::key($name), 'login' => null]);
            if (null !== $person && null !== $login) {
                $person->setLogin($login); // the same person, now identified
            }
        }
        if (null === $person) {
            $person = new Person('' !== trim($name) ? $name : (string) $login, $login);
            $this->getEntityManager()->persist($person);
        }

        return $cache[$ck] = $person;
    }

    /**
     * People with their figures, for the list page.
     * Rows: [0 => Person, 'commits' => int, 'modules' => int, 'prs' => int, 'merged' => int, 'issues' => int].
     */
    public function listQuery(\App\Pagination\TableState $state): \Doctrine\ORM\QueryBuilder
    {
        // a person: its accounts together (RM3976)
        $commits = '(SELECT COALESCE(SUM(c1.commits), 0) FROM App\Entity\ModuleContribution c1 JOIN c1.person cp1 WHERE cp1 = p OR cp1.owner = p)';
        $modules = '(SELECT COUNT(DISTINCT c2.module) FROM App\Entity\ModuleContribution c2 JOIN c2.person cp2 WHERE cp2 = p OR cp2.owner = p)';
        $modulesW = '(SELECT COUNT(c2w.id) FROM App\Entity\ModuleContribution c2w JOIN c2w.person cp2w WHERE cp2w = p OR cp2w.owner = p)';
        $prsW = '(SELECT COUNT(i1w.id) FROM App\Entity\CoreProposal i1w WHERE i1w.authorLogin IN (SELECT pai1w.login FROM App\Entity\Person pai1w WHERE pai1w = p OR pai1w.owner = p) AND i1w.kind = \'pr\')';
        $mergedW = '(SELECT COUNT(i2w.id) FROM App\Entity\CoreProposal i2w WHERE i2w.authorLogin IN (SELECT pai2w.login FROM App\Entity\Person pai2w WHERE pai2w = p OR pai2w.owner = p) AND i2w.kind = \'pr\' AND i2w.state = \'merged\')';
        $issuesW = '(SELECT COUNT(i3w.id) FROM App\Entity\CoreProposal i3w WHERE i3w.authorLogin IN (SELECT pai3w.login FROM App\Entity\Person pai3w WHERE pai3w = p OR pai3w.owner = p) AND i3w.kind = \'issue\')';
        $prs = '(SELECT COUNT(i1.id) FROM App\Entity\CoreProposal i1 WHERE i1.authorLogin IN (SELECT pai1.login FROM App\Entity\Person pai1 WHERE pai1 = p OR pai1.owner = p) AND i1.kind = \'pr\')';
        $merged = '(SELECT COUNT(i2.id) FROM App\Entity\CoreProposal i2 WHERE i2.authorLogin IN (SELECT pai2.login FROM App\Entity\Person pai2 WHERE pai2 = p OR pai2.owner = p) AND i2.kind = \'pr\' AND i2.state = \'merged\')';
        $issues = '(SELECT COUNT(i3.id) FROM App\Entity\CoreProposal i3 WHERE i3.authorLogin IN (SELECT pai3.login FROM App\Entity\Person pai3 WHERE pai3 = p OR pai3.owner = p) AND i3.kind = \'issue\')';
        $qb = $this->createQueryBuilder('p')->addSelect($commits.' AS commits', $modules.' AS modules', $prs.' AS prs', $merged.' AS merged', $issues.' AS issues')
            ->andWhere('p.owner IS NULL');
        if (null !== $v = $state->like('name')) {
            $qb->andWhere('LOWER(p.name) LIKE :fname OR p.login LIKE :fname OR EXISTS (SELECT 1 FROM App\Entity\Person pn WHERE pn.owner = p AND (LOWER(pn.name) LIKE :fname OR pn.login LIKE :fname))')->setParameter('fname', $v);
        }
        if (null !== $v = $state->like('editor')) {
            $qb->andWhere('EXISTS (SELECT 1 FROM App\Entity\ModuleContribution ce JOIN ce.module cm JOIN cm.editor ced JOIN ce.person cep WHERE (cep = p OR cep.owner = p) AND LOWER(ced.name) LIKE :feditor)')->setParameter('feditor', $v);
        }
        if (null !== $v = $state->like('member')) {
            // a member of that editor (itself or one of its accounts)
            $qb->andWhere('EXISTS (SELECT 1 FROM App\Entity\EditorMember em JOIN em.editor eme JOIN em.person emp WHERE (emp = p OR emp.owner = p) AND LOWER(eme.name) LIKE :fmember)')->setParameter('fmember', $v);
        }
        match ($state->filter('role')) {
            'committer' => $qb->andWhere($modulesW.' > 0'),
            'core_pr' => $qb->andWhere($prsW.' > 0'),
            'core_merged' => $qb->andWhere($mergedW.' > 0'),
            'core_issue' => $qb->andWhere($issuesW.' > 0'),
            default => null,
        };
        if (null !== $v = $state->filter('activity')) {
            $qb->andWhere('p.activity = :factivity')->setParameter('factivity', $v);
        }
        match ($state->filter('login')) {
            'yes' => $qb->andWhere('p.login IS NOT NULL'),
            'no' => $qb->andWhere('p.login IS NULL'),
            default => null,
        };

        return $state->applySort($qb, 'p.id');
    }

    /** A person and its accounts (RM3976), the person first. @return list<Person> */
    public function accounts(Person $person): array
    {
        return [$person, ...$this->findBy(['owner' => $person], ['login' => 'ASC', 'name' => 'ASC'])];
    }

    /** The commits of a person, all its accounts together. @return \App\Entity\ModuleContribution[] */
    public function contributions(\App\Entity\Person $person): array
    {
        return $this->getEntityManager()->createQueryBuilder()->select('c', 'm', 'e')
            ->from(\App\Entity\ModuleContribution::class, 'c')->join('c.module', 'm')->leftJoin('m.editor', 'e')->join('c.person', 'cp')
            ->where('cp = :p OR cp.owner = :p')->setParameter('p', $person)->orderBy('c.commits', 'DESC')->getQuery()->getResult();
    }

    /**
     * People who committed on the modules of an editor.
     *
     * @return list<array{person: Person, commits: int, modules: int, lastAt: ?string}>
     */
    public function forEditor(\App\Entity\Editor $editor): array
    {
        $rows = $this->createQueryBuilder('p')
            ->select('p AS person, SUM(c.commits) AS commits, COUNT(DISTINCT c.module) AS modules, MAX(c.lastAt) AS lastAt')
            ->join(Person::class, 'ca', 'WITH', 'ca = p OR ca.owner = p')
            ->join(\App\Entity\ModuleContribution::class, 'c', 'WITH', 'c.person = ca')->join('c.module', 'm')
            ->andWhere('p.owner IS NULL')
            ->andWhere('m.editor = :e')->setParameter('e', $editor)
            ->groupBy('p.id')->orderBy('commits', 'DESC')->getQuery()->getResult();

        return array_map(static fn (array $r) => ['person' => $r['person'], 'commits' => (int) $r['commits'], 'modules' => (int) $r['modules'], 'lastAt' => $r['lastAt']], $rows);
    }
}

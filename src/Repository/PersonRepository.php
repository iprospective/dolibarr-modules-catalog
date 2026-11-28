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
        $commits = '(SELECT COALESCE(SUM(c1.commits), 0) FROM App\Entity\ModuleContribution c1 WHERE c1.person = p)';
        $modules = '(SELECT COUNT(c2.id) FROM App\Entity\ModuleContribution c2 WHERE c2.person = p)';
        $modulesW = '(SELECT COUNT(c2w.id) FROM App\Entity\ModuleContribution c2w WHERE c2w.person = p)';
        $prsW = '(SELECT COUNT(i1w.id) FROM App\Entity\CoreProposal i1w WHERE i1w.authorLogin = p.login AND i1w.kind = \'pr\')';
        $mergedW = '(SELECT COUNT(i2w.id) FROM App\Entity\CoreProposal i2w WHERE i2w.authorLogin = p.login AND i2w.kind = \'pr\' AND i2w.state = \'merged\')';
        $issuesW = '(SELECT COUNT(i3w.id) FROM App\Entity\CoreProposal i3w WHERE i3w.authorLogin = p.login AND i3w.kind = \'issue\')';
        $prs = '(SELECT COUNT(i1.id) FROM App\Entity\CoreProposal i1 WHERE i1.authorLogin = p.login AND i1.kind = \'pr\')';
        $merged = '(SELECT COUNT(i2.id) FROM App\Entity\CoreProposal i2 WHERE i2.authorLogin = p.login AND i2.kind = \'pr\' AND i2.state = \'merged\')';
        $issues = '(SELECT COUNT(i3.id) FROM App\Entity\CoreProposal i3 WHERE i3.authorLogin = p.login AND i3.kind = \'issue\')';
        $qb = $this->createQueryBuilder('p')->addSelect($commits.' AS commits', $modules.' AS modules', $prs.' AS prs', $merged.' AS merged', $issues.' AS issues');
        if (null !== $v = $state->like('name')) {
            $qb->andWhere('LOWER(p.name) LIKE :fname OR p.login LIKE :fname')->setParameter('fname', $v);
        }
        if (null !== $v = $state->like('editor')) {
            $qb->andWhere('EXISTS (SELECT 1 FROM App\Entity\ModuleContribution ce JOIN ce.module cm JOIN cm.editor ced WHERE ce.person = p AND LOWER(ced.name) LIKE :feditor)')->setParameter('feditor', $v);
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

    /** @return \App\Entity\ModuleContribution[] */
    public function contributions(\App\Entity\Person $person): array
    {
        return $this->getEntityManager()->createQueryBuilder()->select('c', 'm', 'e')
            ->from(\App\Entity\ModuleContribution::class, 'c')->join('c.module', 'm')->leftJoin('m.editor', 'e')
            ->where('c.person = :p')->setParameter('p', $person)->orderBy('c.commits', 'DESC')->getQuery()->getResult();
    }

    /**
     * People who committed on the modules of an editor.
     *
     * @return list<array{person: Person, commits: int, modules: int, lastAt: ?string}>
     */
    public function forEditor(\App\Entity\Editor $editor): array
    {
        $rows = $this->createQueryBuilder('p')
            ->select('p AS person, SUM(c.commits) AS commits, COUNT(c.id) AS modules, MAX(c.lastAt) AS lastAt')
            ->join(\App\Entity\ModuleContribution::class, 'c', 'WITH', 'c.person = p')->join('c.module', 'm')
            ->where('m.editor = :e')->setParameter('e', $editor)
            ->groupBy('p.id')->orderBy('commits', 'DESC')->getQuery()->getResult();

        return array_map(static fn (array $r) => ['person' => $r['person'], 'commits' => (int) $r['commits'], 'modules' => (int) $r['modules'], 'lastAt' => $r['lastAt']], $rows);
    }
}

<?php

namespace App\Repository;

use App\Entity\Editor;
use App\Entity\Module;
use App\Entity\Review;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Review> */
class ReviewRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Review::class);
    }

    /** @return Review[] newest first */
    public function forTarget(Module|Editor $target): array
    {
        return $this->findBy([$target instanceof Module ? 'module' : 'editor' => $target], ['updatedAt' => 'DESC']);
    }

    public function findOneFor(User $user, Module|Editor $target): ?Review
    {
        return $this->findOneBy(['user' => $user, $target instanceof Module ? 'module' : 'editor' => $target]);
    }

    /** @return array{n: int, avg: ?float, criteria: array<string, float>} */
    public function summary(Module|Editor $target): array
    {
        $reviews = $this->forTarget($target);
        $criteria = [];
        foreach ($reviews as $r) {
            foreach ($r->getCriteria() as $k => $v) {
                $criteria[$k][] = $v;
            }
        }

        return [
            'n' => \count($reviews),
            'avg' => [] === $reviews ? null : array_sum(array_map(static fn (Review $r) => $r->getRating(), $reviews)) / \count($reviews),
            'criteria' => array_map(static fn (array $v) => array_sum($v) / \count($v), $criteria),
        ];
    }
}

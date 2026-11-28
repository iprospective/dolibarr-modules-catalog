<?php

namespace App\Cache;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;

/** Every flush of the ORM bumps the stamps of the tables it wrote (inserts, updates, deletes, collections). */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class StampListener
{
    /** @var array<string, true> */
    private array $tables = [];

    public function __construct(private readonly Stamps $stamps)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        foreach ([$uow->getScheduledEntityInsertions(), $uow->getScheduledEntityUpdates(), $uow->getScheduledEntityDeletions()] as $entities) {
            foreach ($entities as $entity) {
                $this->tables[$em->getClassMetadata($entity::class)->getTableName()] = true;
            }
        }
        foreach ([...$uow->getScheduledCollectionUpdates(), ...$uow->getScheduledCollectionDeletions()] as $collection) {
            $this->tables[$em->getClassMetadata($collection->getOwner()::class)->getTableName()] = true;
        }
        unset($this->tables['cache_stamp']);
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ($this->tables) {
            $tables = array_keys($this->tables);
            $this->tables = [];
            $this->stamps->bump($tables);
        }
    }
}

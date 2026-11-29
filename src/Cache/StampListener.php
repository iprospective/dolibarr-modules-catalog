<?php

namespace App\Cache;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The tables written (WriteTracker: every statement, ORM or SQL, that changed at least one row)
 * bump their stamps (RM3950, RM3968): after each flush of the ORM, before a response leaves, at
 * the end of a command. A computation or a collection that changes nothing invalidates nothing.
 */
#[AsDoctrineListener(event: Events::postFlush)]
final class StampListener implements EventSubscriberInterface
{
    public function __construct(private readonly WriteTracker $tracker, private readonly Stamps $stamps)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['flush', 1000], ConsoleEvents::TERMINATE => 'flush'];
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $this->flush();
    }

    public function flush(): void
    {
        $tables = $this->tracker->take();
        if ($tables) {
            try {
                $this->stamps->bump($tables);
            } catch (\Throwable) {
                // no database (a failed connection, a test without schema): nothing cached either
            }
        }
    }
}

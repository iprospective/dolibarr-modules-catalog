<?php

namespace App\Cache;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * The commands of the catalogue also write with SQL (bulk updates the ORM does not see): when one
 * ends, every stamp is bumped, so that no cached page outlives a collection or a computation.
 */
final class StampCommandSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly Stamps $stamps)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [ConsoleEvents::TERMINATE => 'onTerminate'];
    }

    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        $name = (string) $event->getCommand()?->getName();
        if (str_starts_with($name, 'app:') || str_starts_with($name, 'doctrine:migrations:')) {
            try {
                $this->stamps->bumpAll();
            } catch (\Throwable) {
                // no database (yet): nothing cached either
            }
        }
    }
}

<?php

namespace App\Entity;

/**
 * The dates "last seen" / "last read" of the collections (RM3968) move once a week at most: a
 * collection that finds nothing new writes nothing, and invalidates no cached page.
 */
final class Seen
{
    public const REFRESH = 'P7D';

    public static function stale(?\DateTimeImmutable $date, ?\DateTimeImmutable $now = null): bool
    {
        return null === $date || $date <= ($now ?? new \DateTimeImmutable())->sub(new \DateInterval(self::REFRESH));
    }
}

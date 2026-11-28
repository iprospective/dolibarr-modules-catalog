<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * When the rows of a table last changed (RM3950): one line per table, bumped at each write. The cached
 * pages carry the stamps of the tables they show in their key, so a write makes them stale at once.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cache_stamp')]
class CacheStamp
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    private string $name;

    /** incremented at each write: the key of the cached pages (a date could repeat within a second) */
    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private string $version = '0';

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $name)
    {
        $this->name = $name;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getName(): string { return $this->name; }
    public function getVersion(): int { return (int) $this->version; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
}

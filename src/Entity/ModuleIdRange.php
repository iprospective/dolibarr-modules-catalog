<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A range of module numbers reserved by an editor on the Dolibarr wiki
 * (https://wiki.dolibarr.org/index.php/List_of_modules_id, RM3942), or a free range. A module
 * declares its number in its descriptor ($this->numero): the range tells who reserved it.
 */
#[ORM\Entity]
#[ORM\Index(columns: ['start_id', 'end_id'])]
class ModuleIdRange
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Editor $editor = null;

    public function __construct(
        #[ORM\Column(name: 'start_id')]
        private int $start,
        #[ORM\Column(name: 'end_id')]
        private int $end,
        #[ORM\Column(length: 255)]
        private string $owner,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $url = null,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $country = null,
        #[ORM\Column(options: ['default' => false])]
        private bool $free = false,
        /** the line of the wiki, as written */
        #[ORM\Column(type: Types::TEXT)]
        private string $raw = '',
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getStart(): int { return $this->start; }
    public function getEnd(): int { return $this->end; }
    public function getOwner(): string { return $this->owner; }
    public function getUrl(): ?string { return $this->url; }
    public function getCountry(): ?string { return $this->country; }
    public function isFree(): bool { return $this->free; }
    public function getRaw(): string { return $this->raw; }
    public function getEditor(): ?Editor { return $this->editor; }
    public function setEditor(?Editor $e): static { $this->editor = $e; return $this; }
    public function getSize(): int { return $this->end - $this->start + 1; }
    public function contains(int $n): bool { return $n >= $this->start && $n <= $this->end; }
}

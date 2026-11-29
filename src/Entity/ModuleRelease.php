<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** One version of a module, with the Dolibarr / PHP range it declares. */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['module_id', 'version'])]
class ModuleRelease
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'releases')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Module $module;

    #[ORM\Column(length: 64)]
    private string $version;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $dolibarrMin = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $dolibarrMax = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $phpMin = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $releasedAt = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $seenAt;

    public function __construct(Module $module, string $version)
    {
        $this->module = $module;
        $this->version = $version;
        $this->seenAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getModule(): Module { return $this->module; }
    public function getVersion(): string { return $this->version; }
    public function getDolibarrMin(): ?string { return $this->dolibarrMin; }
    public function setDolibarrMin(?string $v): static { $this->dolibarrMin = $v; return $this; }
    public function getDolibarrMax(): ?string { return $this->dolibarrMax; }
    public function setDolibarrMax(?string $v): static { $this->dolibarrMax = $v; return $this; }
    public function getPhpMin(): ?string { return $this->phpMin; }
    public function setPhpMin(?string $v): static { $this->phpMin = $v; return $this; }
    public function getReleasedAt(): ?\DateTimeImmutable { return $this->releasedAt; }
    public function setReleasedAt(?\DateTimeImmutable $d): static { $this->releasedAt = $d; return $this; }
    public function getSeenAt(): \DateTimeImmutable { return $this->seenAt; }
    public function touch(): static { if (Seen::stale($this->seenAt)) { $this->seenAt = new \DateTimeImmutable(); } return $this; } // once a week at most (RM3968)
}

<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Commits of a person on the repository of a module (from its git history). */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['person_id', 'module_id'])]
class ModuleContribution
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private int $commits = 0;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $firstAt = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Person $person,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Module $module,
    ) {
    }

    public function getPerson(): Person { return $this->person; }
    public function getModule(): Module { return $this->module; }
    public function getCommits(): int { return $this->commits; }
    public function getFirstAt(): ?\DateTimeImmutable { return $this->firstAt; }
    public function getLastAt(): ?\DateTimeImmutable { return $this->lastAt; }

    public function record(int $commits, ?\DateTimeImmutable $first, ?\DateTimeImmutable $last): static
    {
        $this->commits = $commits;
        $this->firstAt = $first;
        $this->lastAt = $last;

        return $this;
    }
}

<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A module of the core of Dolibarr as one major version declares it (RM4204): its name, its family, what
 * it depends on and what it conflicts with, read in its descriptor at the last release of that version
 * (develop for the next one) — recomputed as a whole by app:core:modules-index.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['major', 'module_key'])]
class CoreModuleVersion
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * @param list<string> $depends   keys of the modules it depends on
     * @param list<string> $conflicts keys of the modules it conflicts with
     */
    public function __construct(
        #[ORM\Column(type: 'smallint')]
        private int $major,
        #[ORM\Column(length: 100)]
        private string $moduleKey,
        #[ORM\Column(length: 255)]
        private string $name,
        #[ORM\Column(length: 32, nullable: true)]
        private ?string $family = null,
        #[ORM\Column(type: 'json')]
        private array $depends = [],
        #[ORM\Column(type: 'json')]
        private array $conflicts = [],
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getMajor(): int { return $this->major; }
    public function getModuleKey(): string { return $this->moduleKey; }
    public function getName(): string { return $this->name; }
    public function getFamily(): ?string { return $this->family; }
    /** @return list<string> */
    public function getDepends(): array { return $this->depends; }
    /** @return list<string> */
    public function getConflicts(): array { return $this->conflicts; }
}

<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A module reacts to a trigger of the core (RM3985), read in this file. */
#[ORM\Entity]
#[ORM\Table(name: 'module_trigger')]
#[ORM\UniqueConstraint(columns: ['module_id', 'trigger_id'])]
class ModuleTrigger
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $evidence = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Module::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Module $module,
        #[ORM\ManyToOne(targetEntity: DolibarrTrigger::class)]
        #[ORM\JoinColumn(name: 'trigger_id', nullable: false, onDelete: 'CASCADE')]
        private DolibarrTrigger $trigger,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getModule(): Module { return $this->module; }
    public function getTrigger(): DolibarrTrigger { return $this->trigger; }
    public function getEvidence(): ?string { return $this->evidence; }
    public function setEvidence(?string $v): static { $this->evidence = $v; return $this; }
}

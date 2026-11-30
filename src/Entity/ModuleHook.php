<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A module implements a hook (RM3985), read in this file; where: ModuleHookContext. */
#[ORM\Entity]
#[ORM\Table(name: 'module_hook')]
#[ORM\UniqueConstraint(columns: ['module_id', 'hook_id'])]
class ModuleHook
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** the file, at the commit read (link) */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $evidence = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Module::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Module $module,
        #[ORM\ManyToOne(targetEntity: DolibarrHook::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private DolibarrHook $hook,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getModule(): Module { return $this->module; }
    public function getHook(): DolibarrHook { return $this->hook; }
    public function getEvidence(): ?string { return $this->evidence; }
    public function setEvidence(?string $v): static { $this->evidence = $v; return $this; }
}

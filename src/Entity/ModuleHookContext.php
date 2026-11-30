<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Where a module implements a hook (RM3985): one context per row. « code »: the method tests this
 * context; « declared »: the method tests none, it applies in the contexts the descriptor of the module
 * declares (module_parts['hooks']).
 */
#[ORM\Entity]
#[ORM\Table(name: 'module_hook_context')]
#[ORM\UniqueConstraint(columns: ['module_hook_id', 'context_id'])]
class ModuleHookContext
{
    public const CODE = 'code';
    public const DECLARED = 'declared';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: ModuleHook::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private ModuleHook $moduleHook,
        #[ORM\ManyToOne(targetEntity: DolibarrHookContext::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private DolibarrHookContext $context,
        #[ORM\Column(length: 16)]
        private string $origin = self::CODE,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getModuleHook(): ModuleHook { return $this->moduleHook; }
    public function getContext(): DolibarrHookContext { return $this->context; }
    public function getOrigin(): string { return $this->origin; }
}

<?php

namespace App\Entity;

use App\Enum\DependencyType;
use Doctrine\ORM\Mapping as ORM;

/**
 * Relation declared by a descriptor ($this->depends / requiredby / conflictwith).
 * The target is kept as a module key, not a foreign key: the target module may
 * not be catalogued (yet), and the relation must survive that.
 */
#[ORM\Entity]
#[ORM\Index(columns: ['target_key'])]
class ModuleDependency
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'dependencies')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Module $module;

    #[ORM\Column(length: 16, enumType: DependencyType::class)]
    private DependencyType $type;

    #[ORM\Column(length: 128)]
    private string $targetKey;

    /** Raw class name as written in the descriptor. */
    #[ORM\Column(length: 128)]
    private string $targetClassName;

    public function __construct(Module $module, DependencyType $type, string $targetClassName)
    {
        $this->module = $module;
        $this->type = $type;
        $this->targetClassName = $targetClassName;
        $this->targetKey = Module::keyFromClassName($targetClassName);
    }

    public function getId(): ?int { return $this->id; }
    public function getModule(): Module { return $this->module; }
    public function getType(): DependencyType { return $this->type; }
    public function getTargetKey(): string { return $this->targetKey; }
    public function getTargetClassName(): string { return $this->targetClassName; }
}

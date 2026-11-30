<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A class of features goes with a trigger of Dolibarr (RM3985): the modules that have the feature use
 * it far more than the others (origin « cooccurrence », with the lift and the modules counted), or a
 * human said so. A clue, never a proof that a module has the feature.
 */
#[ORM\Entity]
#[ORM\Table(name: 'feature_trigger')]
#[ORM\UniqueConstraint(columns: ['feature_id', 'trigger_id'])]
class FeatureTrigger
{
    public const COOCCURRENCE = 'cooccurrence';
    public const HUMAN = 'human';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** modules having the feature AND using the trigger */
    #[ORM\Column(options: ['default' => 0])]
    private int $modules = 0;

    /** how much more the modules having the feature use it than all the modules (1 = as much) */
    #[ORM\Column(nullable: true)]
    private ?float $lift = null;

    public function __construct(
        /** the representative of the class */
        #[ORM\ManyToOne(targetEntity: Feature::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Feature $feature,
        #[ORM\ManyToOne(targetEntity: DolibarrTrigger::class)]
        #[ORM\JoinColumn(name: 'trigger_id', nullable: false, onDelete: 'CASCADE')]
        private DolibarrTrigger $trigger,
        #[ORM\Column(length: 16)]
        private string $origin = self::COOCCURRENCE,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getFeature(): Feature { return $this->feature; }
    public function getTrigger(): DolibarrTrigger { return $this->trigger; }
    public function getOrigin(): string { return $this->origin; }
    public function getModules(): int { return $this->modules; }
    public function getLift(): ?float { return $this->lift; }
    public function measure(int $modules, ?float $lift): static { $this->modules = $modules; $this->lift = $lift; return $this; }
}

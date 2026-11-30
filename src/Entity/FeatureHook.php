<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A class of features goes with a hook of Dolibarr (RM3985): what the hook does serves this
 * feature — decided from the role of each (semantic and functional analysis, documented hooks) or by a
 * human, with why. Never deduced from counts.
 */
#[ORM\Entity]
#[ORM\Table(name: 'feature_hook')]
#[ORM\UniqueConstraint(columns: ['feature_id', 'hook_id'])]
class FeatureHook
{
    /** from the role of the feature and of the hook (an agent) */
    public const SEMANTIC = 'semantic';
    public const HUMAN = 'human';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** why they go together */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $note = null;

    public function __construct(
        /** the representative of the class */
        #[ORM\ManyToOne(targetEntity: Feature::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Feature $feature,
        #[ORM\ManyToOne(targetEntity: DolibarrHook::class)]
        #[ORM\JoinColumn(name: 'hook_id', nullable: false, onDelete: 'CASCADE')]
        private DolibarrHook $hook,
        #[ORM\Column(length: 16)]
        private string $origin = self::SEMANTIC,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getFeature(): Feature { return $this->feature; }
    public function getHook(): DolibarrHook { return $this->hook; }
    public function getOrigin(): string { return $this->origin; }
    public function getNote(): ?string { return $this->note; }
    public function setNote(?string $v): static { $this->note = $v; return $this; }
}

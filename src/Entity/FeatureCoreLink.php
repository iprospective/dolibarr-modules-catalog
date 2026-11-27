<?php

namespace App\Entity;

use App\Enum\CoverageOrigin;
use Doctrine\ORM\Mapping as ORM;

/**
 * "This core PR proposes / this core issue asks for this feature", with who
 * established it (llm, human) and the confidence. A human link is never
 * overwritten by a classification.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['feature_id', 'item_id'])]
class FeatureCoreLink
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 16, enumType: CoverageOrigin::class)]
    private CoverageOrigin $origin;

    #[ORM\Column]
    private float $confidence = 1.0;

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $evidence = null;

    #[ORM\Column]
    private bool $validated = false;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Feature $feature,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private CoreProposal $item,
        CoverageOrigin $origin,
    ) {
        $this->origin = $origin;
    }

    public function getId(): ?int { return $this->id; }
    public function getFeature(): Feature { return $this->feature; }
    public function getItem(): CoreProposal { return $this->item; }
    public function getOrigin(): CoverageOrigin { return $this->origin; }
    public function setOrigin(CoverageOrigin $o): static { $this->origin = $o; return $this; }
    public function getConfidence(): float { return $this->confidence; }
    public function setConfidence(float $c): static { $this->confidence = $c; return $this; }
    public function getEvidence(): ?string { return $this->evidence; }
    public function setEvidence(?string $e): static { $this->evidence = $e; return $this; }
    public function isValidated(): bool { return $this->validated; }
    public function setValidated(bool $v): static { $this->validated = $v; return $this; }

    public function isClassifierOwned(): bool
    {
        return !$this->validated && CoverageOrigin::Human !== $this->origin;
    }
}

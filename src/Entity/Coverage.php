<?php

namespace App\Entity;

use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use Doctrine\ORM\Mapping as ORM;

/**
 * "Module M implements feature F to degree D", with its evidence and who said
 * so. Human-validated coverages are never overwritten by a collector.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['module_id', 'feature_id'])]
class Coverage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'coverages')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Module $module;

    #[ORM\ManyToOne(inversedBy: 'coverages')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Feature $feature;

    #[ORM\Column(length: 16, enumType: CoverageDegree::class)]
    private CoverageDegree $degree;

    #[ORM\Column(length: 16, enumType: CoverageOrigin::class)]
    private CoverageOrigin $origin;

    #[ORM\Column]
    private float $confidence = 1.0;

    /** Link or path proving the coverage (features.yml, store page, PR…). */
    #[ORM\Column(length: 512, nullable: true)]
    private ?string $evidence = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $since = null;

    #[ORM\Column]
    private bool $validated = false;

    public function __construct(Module $module, Feature $feature, CoverageDegree $degree, CoverageOrigin $origin)
    {
        $this->module = $module;
        $this->feature = $feature;
        $this->degree = $degree;
        $this->origin = $origin;
    }

    public function getId(): ?int { return $this->id; }
    public function getModule(): Module { return $this->module; }
    public function getFeature(): Feature { return $this->feature; }
    public function getDegree(): CoverageDegree { return $this->degree; }
    public function setDegree(CoverageDegree $d): static { $this->degree = $d; return $this; }
    public function getOrigin(): CoverageOrigin { return $this->origin; }
    public function setOrigin(CoverageOrigin $o): static { $this->origin = $o; return $this; }
    public function getConfidence(): float { return $this->confidence; }
    public function setConfidence(float $c): static { $this->confidence = $c; return $this; }
    public function getEvidence(): ?string { return $this->evidence; }
    public function setEvidence(?string $e): static { $this->evidence = $e; return $this; }
    public function getSince(): ?string { return $this->since; }
    public function setSince(?string $s): static { $this->since = $s; return $this; }
    public function isValidated(): bool { return $this->validated; }
    public function setValidated(bool $v): static { $this->validated = $v; return $this; }

    /** A collector may only refresh coverages no human has taken over. */
    public function isCollectorOwned(): bool
    {
        return !$this->validated && CoverageOrigin::Human !== $this->origin;
    }
}

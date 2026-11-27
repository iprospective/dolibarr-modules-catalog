<?php

namespace App\Entity;

use App\Enum\FeatureLinkType;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['source_id', 'target_id', 'type'])]
class FeatureLink
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'links')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Feature $source;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Feature $target;

    #[ORM\Column(length: 16, enumType: FeatureLinkType::class)]
    private FeatureLinkType $type;

    /** referential | manifest | llm | human */
    #[ORM\Column(length: 16, options: ['default' => 'referential'])]
    private string $origin = 'referential';

    #[ORM\Column(options: ['default' => 1])]
    private float $confidence = 1.0;

    public function __construct(Feature $source, Feature $target, FeatureLinkType $type)
    {
        $this->source = $source;
        $this->target = $target;
        $this->type = $type;
    }

    public function getId(): ?int { return $this->id; }
    public function getSource(): Feature { return $this->source; }
    public function getTarget(): Feature { return $this->target; }
    public function getType(): FeatureLinkType { return $this->type; }
    public function getOrigin(): string { return $this->origin; }
    public function setOrigin(string $o): static { $this->origin = $o; return $this; }
    public function getConfidence(): float { return $this->confidence; }
    public function setConfidence(float $c): static { $this->confidence = $c; return $this; }
}

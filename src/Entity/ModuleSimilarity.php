<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * "Module B looks like module A", recomputed as a whole by app:compute:similarity: the features
 * they cover, the words of their descriptions as a complement.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['module_id', 'similar_id'])]
#[ORM\Index(columns: ['module_id', 'score'])]
class ModuleSimilarity
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Module $module,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Module $similar,
        #[ORM\Column]
        private float $score,
        /** @var string[] shared features (or distinctive terms), to explain the score */
        #[ORM\Column(type: 'json')]
        private array $sharedTerms = [],
        /** similarity of the texts alone (what the duplicate search reads) */
        #[ORM\Column(nullable: true)]
        private ?float $textScore = null,
        /** similarity of the features covered (null: one of the two has none in common) */
        #[ORM\Column(nullable: true)]
        private ?float $featureScore = null,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getModule(): Module { return $this->module; }
    public function getSimilar(): Module { return $this->similar; }
    public function getScore(): float { return $this->score; }
    public function getSharedTerms(): array { return $this->sharedTerms; }
    public function getTextScore(): ?float { return $this->textScore; }
    public function getFeatureScore(): ?float { return $this->featureScore; }
    public function isByFeatures(): bool { return null !== $this->featureScore; }
}

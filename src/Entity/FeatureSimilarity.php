<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Text similarity between two features (TF-IDF cosine on labels and
 * description). A DEGREE only: it proposes candidates, it never makes an
 * equivalence by itself (similarity is not transitive).
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['feature_id', 'similar_id'])]
#[ORM\Index(columns: ['feature_id', 'score'])]
class FeatureSimilarity
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Feature $feature,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Feature $similar,
        #[ORM\Column]
        private float $score,
    ) {
    }

    public function getFeature(): Feature { return $this->feature; }
    public function getSimilar(): Feature { return $this->similar; }
    public function getScore(): float { return $this->score; }
}

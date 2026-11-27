<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** "Module B looks like module A" (text similarity), recomputed as a whole by app:compute:similarity. */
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
        /** @var string[] shared distinctive terms, to explain the score */
        #[ORM\Column(type: 'json')]
        private array $sharedTerms = [],
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getModule(): Module { return $this->module; }
    public function getSimilar(): Module { return $this->similar; }
    public function getScore(): float { return $this->score; }
    public function getSharedTerms(): array { return $this->sharedTerms; }
}

<?php

namespace App\Entity;

use App\Repository\FeatureRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A feature. Two kinds coexist:
 * - catalogue features (sourceModule = null): the shared, curated reference,
 *   ref like "stock.lot.dluo";
 * - module-local features (sourceModule set): imported from a module's
 *   docs/features.yml and not yet mapped to the reference (no catalog_ref).
 */
#[ORM\Entity(repositoryClass: FeatureRepository::class)]
class Feature
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 191, unique: true)]
    private string $ref;

    #[ORM\Column(length: 255)]
    private string $labelFr;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $labelEn = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    /** Domain path in the reference tree, e.g. "stock/lot". */
    #[ORM\Column(length: 191, nullable: true)]
    private ?string $domain = null;

    /** 1 (marginal) → 5 (essential); null = not assessed. */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $importance = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Module $sourceModule = null;

    public const ORIGIN_REFERENTIAL = 'referential';
    public const ORIGIN_MANIFEST = 'manifest';
    public const ORIGIN_EXTRACTED = 'extracted';

    /** referential (curated) | manifest (a module's features.yml) | extracted (read from a module description by an agent) */
    #[ORM\Column(length: 16, options: ['default' => 'referential'])]
    private string $origin = self::ORIGIN_REFERENTIAL;

    /** @var Collection<int, FeatureLink> */
    #[ORM\OneToMany(targetEntity: FeatureLink::class, mappedBy: 'source', cascade: ['persist'], orphanRemoval: true)]
    private Collection $links;

    /** @var Collection<int, Coverage> */
    #[ORM\OneToMany(targetEntity: Coverage::class, mappedBy: 'feature')]
    private Collection $coverages;

    public function __construct(string $ref, string $labelFr)
    {
        $this->ref = $ref;
        $this->labelFr = $labelFr;
        $this->links = new ArrayCollection();
        $this->coverages = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }
    public function getRef(): string { return $this->ref; }
    public function getLabelFr(): string { return $this->labelFr; }
    public function setLabelFr(string $v): static { $this->labelFr = $v; return $this; }
    public function getLabelEn(): ?string { return $this->labelEn; }
    public function setLabelEn(?string $v): static { $this->labelEn = $v; return $this; }
    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $v): static { $this->description = $v; return $this; }
    public function getDomain(): ?string { return $this->domain; }
    public function setDomain(?string $v): static { $this->domain = $v; return $this; }
    public function getImportance(): ?int { return $this->importance; }
    public function setImportance(?int $v): static { $this->importance = $v; return $this; }
    public function getSourceModule(): ?Module { return $this->sourceModule; }
    public function setSourceModule(?Module $m): static { $this->sourceModule = $m; return $this; }
    public function isLocal(): bool { return null !== $this->sourceModule; }
    public function getOrigin(): string { return $this->origin; }
    public function setOrigin(string $o): static { $this->origin = $o; return $this; }
    public function isExtracted(): bool { return self::ORIGIN_EXTRACTED === $this->origin; }

    /** @return Collection<int, FeatureLink> */
    public function getLinks(): Collection { return $this->links; }

    public function addLink(FeatureLink $link): static
    {
        foreach ($this->links as $existing) {
            if ($existing->getTarget() === $link->getTarget() && $existing->getType() === $link->getType()) {
                return $this;
            }
        }
        $this->links->add($link);

        return $this;
    }

    /** @return Collection<int, Coverage> */
    public function getCoverages(): Collection { return $this->coverages; }
}

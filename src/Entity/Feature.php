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

    /** modules implementing it, itself or a formulation grouped under it (RM3953) — app:quality:compute */
    #[ORM\Column(options: ['default' => 0])]
    private int $moduleCount = 0;

    /** PRs and issues of the core linked to it or to a formulation grouped under it (RM3953) */
    #[ORM\Column(options: ['default' => 0])]
    private int $coreCount = 0;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Module $sourceModule = null;

    public const ORIGIN_REFERENTIAL = 'referential';
    public const ORIGIN_MANIFEST = 'manifest';
    public const ORIGIN_EXTRACTED = 'extracted';
    /** canonical feature of an equivalence class built by grouping */
    public const ORIGIN_GROUPED = 'grouped';
    /** asked for or proposed in a core issue / PR, not necessarily implemented anywhere */
    public const ORIGIN_REQUESTED = 'requested';

    /**
     * Representative of the equivalence class this feature belongs to (null =
     * it represents itself). Members point DIRECTLY to the canonical feature:
     * a class is never built by chaining similarities.
     */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Feature $canonical = null;

    /** true once a human confirmed the membership: a regrouping never changes it */
    #[ORM\Column(options: ['default' => false])]
    private bool $canonicalConfirmed = false;

    /** referential (curated) | manifest (a module's features.yml) | extracted (read from a module description by an agent) | grouped | requested */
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
    public function getModuleCount(): int { return $this->moduleCount; }
    public function getCoreCount(): int { return $this->coreCount; }
    public function setImportance(?int $v): static { $this->importance = $v; return $this; }
    public function getSourceModule(): ?Module { return $this->sourceModule; }
    public function setSourceModule(?Module $m): static { $this->sourceModule = $m; return $this; }
    public function isLocal(): bool { return null !== $this->sourceModule; }
    public function getOrigin(): string { return $this->origin; }
    public function setOrigin(string $o): static { $this->origin = $o; return $this; }
    public function isExtracted(): bool { return self::ORIGIN_EXTRACTED === $this->origin; }
    public function isGrouped(): bool { return self::ORIGIN_GROUPED === $this->origin; }
    public function getCanonical(): ?Feature { return $this->canonical; }
    public function setCanonical(?Feature $c): static { $this->canonical = $c === $this ? null : $c; return $this; }
    public function isCanonicalConfirmed(): bool { return $this->canonicalConfirmed; }
    public function setCanonicalConfirmed(bool $v): static { $this->canonicalConfirmed = $v; return $this; }
    /** The feature that represents this one's class (itself when not grouped). */
    public function getRepresentative(): Feature { return $this->canonical ?? $this; }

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

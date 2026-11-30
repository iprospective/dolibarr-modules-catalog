<?php

namespace App\Entity;

use App\Repository\ModuleRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A Dolibarr module, identified by its key (descriptor class name without the
 * "mod" prefix, lower-cased): Dolibarr itself requires class names to be unique
 * within an installation, which makes it the most reliable cross-source key.
 * Collected fields are overwritten by collectors; never edit them by hand.
 */
#[ORM\Entity(repositoryClass: ModuleRepository::class)]
#[ORM\Index(columns: ['numero'])]
class Module
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 128, unique: true)]
    private string $moduleKey;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(length: 128)]
    private string $className;

    #[ORM\Column(nullable: true)]
    private ?int $numero = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $family = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $editorName = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $editorUrl = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $license = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $url = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Editor $editor = null;

    /** Global category (Dolistore category, or the descriptor family when no store listing). */
    #[ORM\Column(length: 128, nullable: true)]
    private ?string $category = null;

    /** Store price excluding tax, in euros; 0 = free; null = not sold on a store. */
    #[ORM\Column(nullable: true)]
    private ?float $priceEur = null;

    /** True for modules shipped with Dolibarr itself. */
    #[ORM\Column]
    private bool $core = false;

    /**
     * Known only through GitHub forks (the original repository has no readable descriptor, or the
     * class was renamed): listed and tagged, but not counted among the modules of an editor — the
     * owner of the fork is a contributor, not the publisher.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $forkOnly = false;

    /**
     * Test or template module, not a real module (copies of the ModuleBuilder template "myModule",
     * "Test", module skeletons…): listed apart and never counted. "auto:<rule>" = set by
     * app:catalog:flag-tests; "admin:test" / "admin:real" = decided by an administrator (the
     * detection never overrides a decision). Null = a real module.
     */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $testFlag = null;

    /**
     * Versions of Dolibarr it supports (RM3982), computed with the score: the minimum declared by its
     * latest version, the most recent one deduced from every clue (declared maximum, branches of the
     * repository, README, changelog, recent activity) and where that one comes from.
     */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $dolibarrMin = null;
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $dolibarrMax = null;
    #[ORM\Column(length: 160, nullable: true)]
    private ?string $dolibarrMaxSource = null;

    /**
     * What the code of the module implements (RM3985), read from its repository: hook methods of
     * class/actions_*.class.php and trigger codes of core/triggers/interface_*.class.php, each with
     * the file it was found in. null: never read.
     *
     * @var array{hooks: array<string, string>, triggers: array<string, string>}|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $implemented = null;

    /** Quality score 0-100 (App\Quality\QualityScorer, app:quality:compute); null = not computed. */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $qualityScore = null;

    /**
     * Lifecycle (App\Quality\Activity::MODULE: active, stable, dormant, abandoned, replaced, core,
     * withdrawn, unknown), computed by app:quality:compute unless an administrator decided
     * (StatusDecision, lifecycleDecided). Null = not computed yet.
     */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $lifecycle = null;

    /** Why: "dernière activité : 2019-03-02", the note of the administrator… */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $lifecycleReason = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $lifecycleDecided = false;

    /** For a replaced module: the module that replaces it (of the same editor or of a competitor). */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Module $replacedBy = null;

    /** Last sign of life (release, push on its own repository, store update). */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastActivityAt = null;

    /** README and changelog of the module, read in its repository (RM3947, app:collect:docs) */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $readme = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $changelog = null;

    /** where they come from: {repo, commit, root, readme_path, changelog_path, fetched_at} */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $docs = null;

    /** screenshots (RM3958): [{file, thumb, title, source}], from its README and its Dolistore page */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $screenshots = null;

    /** Average rating of the reviews (1-5) and their number, kept for the lists. */
    #[ORM\Column(nullable: true)]
    private ?float $ratingAvg = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $ratingCount = 0;

    /** Evaluated `module_parts` of the descriptor (hooks, triggers, css…). */
    #[ORM\Column(type: Types::JSON)]
    private array $moduleParts = [];

    #[ORM\Column]
    private int $rightsCount = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $lastSeenAt;

    /** @var Collection<int, ModuleRelease> */
    #[ORM\OneToMany(targetEntity: ModuleRelease::class, mappedBy: 'module', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['version' => 'DESC'])]
    private Collection $releases;

    /** @var Collection<int, ModuleDependency> */
    #[ORM\OneToMany(targetEntity: ModuleDependency::class, mappedBy: 'module', cascade: ['persist'], orphanRemoval: true, fetch: 'EXTRA_LAZY')]
    private Collection $dependencies;

    /** @var Collection<int, ModuleSource> */
    #[ORM\OneToMany(targetEntity: ModuleSource::class, mappedBy: 'module', cascade: ['persist'], orphanRemoval: true)]
    private Collection $sources;

    /** @var Collection<int, Coverage> */
    #[ORM\OneToMany(targetEntity: Coverage::class, mappedBy: 'module', cascade: ['persist'], orphanRemoval: true, fetch: 'EXTRA_LAZY')]
    private Collection $coverages;

    public function __construct(string $moduleKey, string $className, string $name)
    {
        $this->moduleKey = $moduleKey;
        $this->className = $className;
        $this->name = $name;
        $this->lastSeenAt = new \DateTimeImmutable();
        $this->releases = new ArrayCollection();
        $this->dependencies = new ArrayCollection();
        $this->sources = new ArrayCollection();
        $this->coverages = new ArrayCollection();
    }

    /** "modMyModule" → "mymodule". */
    public static function keyFromClassName(string $className): string
    {
        return strtolower((string) preg_replace('/^mod/i', '', $className));
    }

    public function getId(): ?int { return $this->id; }
    public function getModuleKey(): string { return $this->moduleKey; }
    public function getName(): string { return $this->name; }
    public function setName(string $name): static { $this->name = $name; return $this; }
    public function getClassName(): string { return $this->className; }
    public function setClassName(string $className): static { $this->className = $className; return $this; }
    public function getNumero(): ?int { return $this->numero; }
    public function setNumero(?int $numero): static { $this->numero = $numero; return $this; }
    public function getFamily(): ?string { return $this->family; }
    public function setFamily(?string $family): static { $this->family = $family; return $this; }
    public function getEditorName(): ?string { return $this->editorName; }
    public function setEditorName(?string $editorName): static { $this->editorName = $editorName; return $this; }
    public function getEditorUrl(): ?string { return $this->editorUrl; }
    public function setEditorUrl(?string $editorUrl): static { $this->editorUrl = $editorUrl; return $this; }
    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $description): static { $this->description = $description; return $this; }
    public function getLicense(): ?string { return $this->license; }
    public function setLicense(?string $license): static { $this->license = $license; return $this; }
    public function getUrl(): ?string { return $this->url; }
    public function setUrl(?string $url): static { $this->url = $url; return $this; }
    public function getEditor(): ?Editor { return $this->editor; }
    public function setEditor(?Editor $editor): static { $this->editor = $editor; return $this; }

    public function getCategory(): ?string { return $this->category; }
    public function setCategory(?string $category): static { $this->category = $category; return $this; }
    public function getPriceEur(): ?float { return $this->priceEur; }
    public function setPriceEur(?float $priceEur): static { $this->priceEur = $priceEur; return $this; }

    public function findSource(\App\Enum\SourceType $type, ?string $reference = null): ?ModuleSource
    {
        foreach ($this->sources as $source) {
            if ($source->getType() === $type && (null === $reference || $source->getReference() === $reference)) {
                return $source;
            }
        }

        return null;
    }

    /** Known only from a store or marketplace listing (no descriptor read yet). */
    public function isStoreOnly(): bool
    {
        return '' === $this->className;
    }

    /** Number of repositories (GitHub copies and forks) publishing the module. */
    public function getRepositoryCount(): int
    {
        $repos = [];
        foreach ($this->sources as $s) {
            if (\App\Enum\SourceType::Github === $s->getType()) {
                $repos[strtok($s->getReference(), '#')] = true;
            }
        }

        return \count($repos);
    }

    public function getForkCount(): int
    {
        return \count(array_filter($this->sources->toArray(), static fn (ModuleSource $s) => $s->isFork()));
    }

    public function isCore(): bool { return $this->core; }
    public function setCore(bool $core): static { $this->core = $core; return $this; }
    public function isForkOnly(): bool { return $this->forkOnly; }
    public function setForkOnly(bool $v): static { $this->forkOnly = $v; return $this; }
    public function getDolibarrMin(): ?int { return $this->dolibarrMin; }
    public function getDolibarrMax(): ?int { return $this->dolibarrMax; }
    public function getDolibarrMaxSource(): ?string { return $this->dolibarrMaxSource; }
    /** @return array{hooks: array<string, string>, triggers: array<string, string>}|null */
    public function getImplemented(): ?array { return $this->implemented; }
    public function setImplemented(?array $implemented): static { $this->implemented = $implemented; return $this; }
    public function setCompatibility(?int $min, ?int $max, ?string $source): static
    {
        [$this->dolibarrMin, $this->dolibarrMax, $this->dolibarrMaxSource] = [$min, $max, null !== $source ? mb_substr($source, 0, 160) : null];

        return $this;
    }
    public function getQualityScore(): ?int { return $this->qualityScore; }
    public function setQualityScore(?int $s): static { $this->qualityScore = $s; return $this; }
    public function getLifecycle(): ?string { return $this->lifecycle; }
    public function getLifecycleReason(): ?string { return $this->lifecycleReason; }
    public function isLifecycleDecided(): bool { return $this->lifecycleDecided; }
    public function getReplacedBy(): ?Module { return $this->replacedBy; }
    public function getLastActivityAt(): ?\DateTimeImmutable { return $this->lastActivityAt; }
    public function getReadme(): ?string { return $this->readme; }
    public function getChangelog(): ?string { return $this->changelog; }
    public function getDocs(): ?array { return $this->docs; }
    public function getScreenshots(): array { return $this->screenshots ?? []; }
    public function setScreenshots(?array $shots): static { $this->screenshots = $shots; return $this; } // [] = searched, none found
    public function setDocs(?string $readme, ?string $changelog, ?array $docs): static { $this->readme = $readme; $this->changelog = $changelog; $this->docs = $docs; return $this; }
    public function setLastActivityAt(?\DateTimeImmutable $d): static { if ($d != $this->lastActivityAt) { $this->lastActivityAt = $d; } return $this; } // same date: same object, nothing for Doctrine to write

    public function setLifecycle(string $status, ?string $reason, bool $decided = false, ?Module $replacedBy = null): static
    {
        $this->lifecycle = $status;
        $this->lifecycleReason = null !== $reason ? mb_substr($reason, 0, 500) : null;
        $this->lifecycleDecided = $decided;
        $this->replacedBy = $replacedBy;

        return $this;
    }

    public function getRatingAvg(): ?float { return $this->ratingAvg; }
    public function getRatingCount(): int { return $this->ratingCount; }
    public function setRating(?float $avg, int $count): static { $this->ratingAvg = $avg; $this->ratingCount = $count; return $this; }
    public function getTestFlag(): ?string { return $this->testFlag; }
    public function setTestFlag(?string $flag): static { $this->testFlag = $flag; return $this; }
    /** A test or template module (detected, or decided by an administrator). */
    public function isTest(): bool { return null !== $this->testFlag && 'admin:real' !== $this->testFlag; }
    public function isTestDecided(): bool { return null !== $this->testFlag && str_starts_with($this->testFlag, 'admin:'); }
    public function getModuleParts(): array { return $this->moduleParts; }
    public function setModuleParts(array $moduleParts): static { $this->moduleParts = $moduleParts; return $this; }
    public function getRightsCount(): int { return $this->rightsCount; }
    public function setRightsCount(int $rightsCount): static { $this->rightsCount = $rightsCount; return $this; }
    public function getLastSeenAt(): \DateTimeImmutable { return $this->lastSeenAt; }
    public function touch(): static { if (Seen::stale($this->lastSeenAt)) { $this->lastSeenAt = new \DateTimeImmutable(); } return $this; } // once a week at most (RM3968)

    /** Hook contexts declared in module_parts['hooks'] (both Dolibarr syntaxes). */
    public function getHookContexts(): array
    {
        $hooks = $this->moduleParts['hooks'] ?? [];
        if (!is_array($hooks)) {
            return [];
        }
        $contexts = isset($hooks['data']) && is_array($hooks['data']) ? $hooks['data'] : $hooks;

        return array_values(array_filter($contexts, 'is_string'));
    }

    public function hasTriggers(): bool
    {
        return !empty($this->moduleParts['triggers']);
    }

    /** @return Collection<int, ModuleRelease> */
    public function getReleases(): Collection { return $this->releases; }

    public function getLatestRelease(): ?ModuleRelease
    {
        $latest = null;
        foreach ($this->releases as $release) {
            if (null === $latest || version_compare($release->getVersion(), $latest->getVersion(), '>')) {
                $latest = $release;
            }
        }

        return $latest;
    }

    public function findRelease(string $version): ?ModuleRelease
    {
        foreach ($this->releases as $release) {
            if ($release->getVersion() === $version) {
                return $release;
            }
        }

        return null;
    }

    public function addRelease(ModuleRelease $release): static
    {
        if (!$this->releases->contains($release)) {
            $this->releases->add($release);
        }

        return $this;
    }

    /** @return Collection<int, ModuleDependency> */
    /** Counts set in one query for a whole page of a list (ModuleList::paginate), else counted here. */
    private ?int $dependencyCount = null;
    private ?int $coverageCount = null;

    public function setListCounts(int $dependencies, int $coverages): void { $this->dependencyCount = $dependencies; $this->coverageCount = $coverages; }
    public function getDependencyCount(): int { return $this->dependencyCount ??= $this->dependencies->count(); }
    public function getCoverageCount(): int { return $this->coverageCount ??= $this->coverages->count(); }

    public function getDependencies(): Collection { return $this->dependencies; }

    /** @return ModuleDependency[] */
    public function getDependenciesOfType(\App\Enum\DependencyType $type): array
    {
        return array_values($this->dependencies->filter(fn (ModuleDependency $d) => $d->getType() === $type)->toArray());
    }

    public function addDependency(ModuleDependency $dependency): static
    {
        $this->dependencies->add($dependency);

        return $this;
    }

    public function clearDependencies(): static
    {
        $this->dependencies->clear();

        return $this;
    }

    /** @return Collection<int, ModuleSource> */
    public function getSources(): Collection { return $this->sources; }

    public function addSource(ModuleSource $source): static
    {
        if (!$this->sources->contains($source)) {
            $this->sources->add($source);
        }

        return $this;
    }

    /** @return Collection<int, Coverage> */
    public function getCoverages(): Collection { return $this->coverages; }

    public function addCoverage(Coverage $coverage): static
    {
        if (!$this->coverages->contains($coverage)) {
            $this->coverages->add($coverage);
        }

        return $this;
    }
}

<?php

namespace App\Entity;

use App\Repository\EditorRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A module editor (company or individual), grouping the spellings found in
 * descriptors and store listings. Only business information is kept: no
 * e-mail address, no phone number (often personal data for one-person editors).
 * Each field remembers where it comes from (auto | llm | human); a human value
 * is never overwritten by a collector or an LLM.
 */
#[ORM\Entity(repositoryClass: EditorRepository::class)]
class Editor
{
    use ActorStatusTrait;

    public const ORIGIN_AUTO = 'auto';
    public const ORIGIN_LLM = 'llm';
    public const ORIGIN_HUMAN = 'human';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 128, unique: true)]
    private string $slug;

    #[ORM\Column(length: 255)]
    private string $name;

    /** @var list<string> raw spellings seen in descriptors and listings */
    #[ORM\Column(type: Types::JSON)]
    private array $aliases = [];

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $website = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $country = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $githubOwners = [];

    /**
     * The commits made for the editor (RM4009), by scope — its modules (own), the modules of the others
     * (others), the core (core) — over the last 3 years (y3) and in all (all): app:editors:commits.
     *
     * @var array<string, array{y3: int, all: int}>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $commitStats = null;

    /** logo (RM3958, app:collect:media): a file of the media store, and where it was found */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $logo = null;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $logoSource = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $summary = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $specialties = [];

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $languages = [];

    /** Official Dolibarr "Preferred Partner" (dolibarr.org/partners, app:collect:community). */
    #[ORM\Column(options: ['default' => false])]
    private bool $preferredPartner = false;

    /** @var array<string, string> field => origin */
    #[ORM\Column(type: Types::JSON)]
    private array $provenance = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $slug, string $name)
    {
        $this->slug = $slug;
        $this->name = $name;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getSlug(): string { return $this->slug; }
    public function getName(): string { return $this->name; }
    public function getAliases(): array { return $this->aliases; }
    public function getWebsite(): ?string { return $this->website; }
    public function getCountry(): ?string { return $this->country; }
    public function getGithubOwners(): array { return $this->githubOwners; }
    public function getCommitStats(): ?array { return $this->commitStats; }
    public function getLogo(): ?string { return $this->logo; }
    public function getLogoSource(): ?string { return $this->logoSource; }
    public function setLogo(?string $file, ?string $source): static { $this->logo = $file; $this->logoSource = $source; return $this; }
    public function getSummary(): ?string { return $this->summary; }
    public function getSpecialties(): array { return $this->specialties; }
    public function getLanguages(): array { return $this->languages; }
    public function getProvenance(): array { return $this->provenance; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function isPreferredPartner(): bool { return $this->preferredPartner; }
    public function setPreferredPartner(bool $v): static { $this->preferredPartner = $v; return $this; }

    public function origin(string $field): ?string
    {
        return $this->provenance[$field] ?? null;
    }

    /** @param list<string> $aliases */
    public function setAliases(array $aliases): static
    {
        $this->aliases = array_values(array_unique($aliases));
        sort($this->aliases);

        return $this;
    }

    /** @param list<string> $owners */
    public function setGithubOwners(array $owners): static
    {
        $this->githubOwners = array_values(array_unique($owners));
        sort($this->githubOwners);

        return $this;
    }

    /**
     * Sets a descriptive field unless a source of higher rank already set it
     * (human > llm > auto). Returns true when the value was written.
     */
    public function propose(string $field, mixed $value, string $origin): bool
    {
        static $rank = [self::ORIGIN_AUTO => 1, self::ORIGIN_LLM => 2, self::ORIGIN_HUMAN => 3];
        if (!in_array($field, ['name', 'website', 'country', 'summary', 'specialties', 'languages'], true)) {
            throw new \InvalidArgumentException('Unknown editor field '.$field);
        }
        if (null === $value || '' === $value || [] === $value) {
            return false;
        }
        $current = $this->provenance[$field] ?? null;
        if (null !== $current && ($rank[$current] ?? 0) > $rank[$origin]) {
            return false;
        }
        $this->{$field} = $value;
        $this->provenance[$field] = $origin;
        $this->updatedAt = new \DateTimeImmutable();

        return true;
    }
}

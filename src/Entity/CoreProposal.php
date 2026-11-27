<?php

namespace App\Entity;

use App\Repository\CoreProposalRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An item of Dolibarr's core tracker: a pull request that was not merged
 * (still open, or closed without merge) — the trace of what was proposed and
 * abandoned — or an issue (often a feature request, whose description lists
 * the wanted features). PR and issue numbers share one sequence on GitHub.
 */
#[ORM\Entity(repositoryClass: CoreProposalRepository::class)]
#[ORM\Index(columns: ['feature_like'])]
#[ORM\Index(columns: ['author_login', 'kind', 'state'])]
#[ORM\UniqueConstraint(columns: ['repository', 'number'])]
class CoreProposal
{
    public const STATE_OPEN = 'open';
    public const STATE_CLOSED_UNMERGED = 'closed_unmerged';
    public const STATE_CLOSED = 'closed';
    /** merged pull request: the feature is in the core */
    public const STATE_MERGED = 'merged';
    public const KIND_PR = 'pr';
    public const KIND_ISSUE = 'issue';

    #[ORM\Column(length: 8, options: ['default' => 'pr'])]
    private string $kind = self::KIND_PR;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $body = null;

    /** @var list<int> numbers of other tracker items cited in the title or body (#1234, /issues/1234) */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $refs = [];

    /** 👍 reactions: a measure of the demand for an issue */
    #[ORM\Column(options: ['default' => 0])]
    private int $thumbsUp = 0;

    /** When a classification last mapped this item onto features (null = never). */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $classifiedAt = null;

    /** @var list<string> features listed in the description but absent from the referential (candidates, RM3868) */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $extractedFeatures = [];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 128)]
    private string $repository;

    #[ORM\Column]
    private int $number;

    #[ORM\Column(length: 512)]
    private string $title;

    #[ORM\Column(length: 128, nullable: true)]
    private ?string $authorLogin = null;

    #[ORM\Column(length: 16)]
    private string $state;

    /** Title or labels say it is a new feature (Dolibarr convention: "NEW …"), not a fix. */
    #[ORM\Column]
    private bool $featureLike = false;

    #[ORM\Column(type: Types::JSON)]
    private array $labels = [];

    #[ORM\Column]
    private int $comments = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    #[ORM\Column(length: 512)]
    private string $url;

    public function __construct(string $repository, int $number)
    {
        $this->repository = $repository;
        $this->number = $number;
        $this->createdAt = new \DateTimeImmutable();
        $this->title = '';
        $this->state = self::STATE_OPEN;
        $this->url = '';
    }

    public static function isFeatureTitle(string $title, array $labels = []): bool
    {
        foreach ($labels as $label) {
            if (preg_match('/feature|enhancement/i', (string) $label)) {
                return true;
            }
        }

        return (bool) preg_match('/^\W*(new|nouveau|feat(ure)?|add)\b/i', $title);
    }

    public function getClassifiedAt(): ?\DateTimeImmutable { return $this->classifiedAt; }
    public function markClassified(): static { $this->classifiedAt = new \DateTimeImmutable(); return $this; }
    public function getKind(): string { return $this->kind; }
    public function setKind(string $k): static { $this->kind = $k; return $this; }
    public function isIssue(): bool { return self::KIND_ISSUE === $this->kind; }
    public function getBody(): ?string { return $this->body; }
    public function setBody(?string $b): static { $this->body = null === $b ? null : mb_substr($b, 0, 6000); return $this; }
    public function getRefs(): array { return $this->refs; }
    public function setRefs(array $r): static { $this->refs = array_values(array_unique(array_map('intval', $r))); return $this; }
    public function getThumbsUp(): int { return $this->thumbsUp; }
    public function setThumbsUp(int $n): static { $this->thumbsUp = $n; return $this; }
    public function getExtractedFeatures(): array { return $this->extractedFeatures; }
    public function setExtractedFeatures(array $f): static { $this->extractedFeatures = array_values(array_unique(array_filter($f, 'is_string'))); return $this; }

    /** Numbers of tracker items cited in a title / body, except the item itself. */
    public static function extractRefs(string $text, int $self = 0): array
    {
        preg_match_all('~(?:(?<![\w/])#|github\.com/Dolibarr/dolibarr/(?:issues|pull)/)(\d{3,6})\b~i', $text, $m);

        return array_values(array_diff(array_unique(array_map('intval', $m[1])), [$self]));
    }

    public function getId(): ?int { return $this->id; }
    public function getRepository(): string { return $this->repository; }
    public function getNumber(): int { return $this->number; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $t): static { $this->title = mb_substr($t, 0, 512); return $this; }
    public function getAuthorLogin(): ?string { return $this->authorLogin; }
    public function setAuthorLogin(?string $l): static { $this->authorLogin = $l; return $this; }
    public function getState(): string { return $this->state; }
    public function setState(string $s): static { $this->state = $s; return $this; }
    public function isFeatureLike(): bool { return $this->featureLike; }
    public function setFeatureLike(bool $f): static { $this->featureLike = $f; return $this; }
    public function getLabels(): array { return $this->labels; }
    public function setLabels(array $l): static { $this->labels = $l; return $this; }
    public function getComments(): int { return $this->comments; }
    public function setComments(int $c): static { $this->comments = $c; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function setCreatedAt(\DateTimeImmutable $d): static { $this->createdAt = $d; return $this; }
    public function getClosedAt(): ?\DateTimeImmutable { return $this->closedAt; }
    public function setClosedAt(?\DateTimeImmutable $d): static { $this->closedAt = $d; return $this; }
    public function getUrl(): string { return $this->url; }
    public function setUrl(string $u): static { $this->url = $u; return $this; }
}

<?php

namespace App\Entity;

use App\Repository\CoreProposalRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A pull request proposed to Dolibarr's core that was not merged (still open,
 * or closed without merge): the trace of what was proposed and abandoned.
 */
#[ORM\Entity(repositoryClass: CoreProposalRepository::class)]
#[ORM\Index(columns: ['feature_like'])]
#[ORM\UniqueConstraint(columns: ['repository', 'number'])]
class CoreProposal
{
    public const STATE_OPEN = 'open';
    public const STATE_CLOSED_UNMERGED = 'closed_unmerged';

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

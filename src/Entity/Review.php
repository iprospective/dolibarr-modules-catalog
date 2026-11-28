<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The opinion of a member on a module OR on an editor: an overall rating (1-5), optional ratings
 * per criterion, a comment. One per member and per module / editor (updated, never duplicated).
 */
#[ORM\Entity(repositoryClass: \App\Repository\ReviewRepository::class)]
#[ORM\UniqueConstraint(columns: ['user_id', 'module_id'])]
#[ORM\UniqueConstraint(columns: ['user_id', 'editor_id'])]
class Review
{
    /** Criteria of a module review: key => label. */
    public const MODULE_CRITERIA = [
        'fonctionnel' => 'Répond au besoin',
        'fiabilite' => 'Fiabilité, qualité du code',
        'documentation' => 'Documentation',
        'mises_a_jour' => 'Suivi des versions de Dolibarr',
    ];

    /** Criteria of an editor review. */
    public const EDITOR_CRITERIA = [
        'support' => 'Support, réactivité',
        'qualite' => 'Qualité des modules',
        'transparence' => 'Transparence (prix, licences, code)',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Module $module = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Editor $editor = null;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $rating;

    /** @var array<string, int> criterion => 1-5 */
    #[ORM\Column(type: Types::JSON)]
    private array $criteria = [];

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $comment = null;

    /** Version used (module review). */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $version = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    private function __construct(User $user)
    {
        $this->user = $user;
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public static function ofModule(User $user, Module $module): self
    {
        $r = new self($user);
        $r->module = $module;

        return $r;
    }

    public static function ofEditor(User $user, Editor $editor): self
    {
        $r = new self($user);
        $r->editor = $editor;

        return $r;
    }

    /** @param array<string, mixed> $criteria */
    public function update(int $rating, array $criteria, ?string $comment, ?string $version): static
    {
        $allowed = null !== $this->module ? self::MODULE_CRITERIA : self::EDITOR_CRITERIA;
        $this->rating = max(1, min(5, $rating));
        $this->criteria = [];
        foreach ($allowed as $key => $label) {
            $v = (int) ($criteria[$key] ?? 0);
            if ($v >= 1 && $v <= 5) {
                $this->criteria[$key] = $v;
            }
        }
        $comment = null !== $comment ? trim(mb_substr($comment, 0, 2000)) : null;
        $this->comment = '' === $comment ? null : $comment;
        $version = null !== $version ? trim(mb_substr($version, 0, 32)) : null;
        $this->version = '' === $version ? null : $version;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getModule(): ?Module { return $this->module; }
    public function getEditor(): ?Editor { return $this->editor; }
    public function getRating(): int { return $this->rating; }
    public function getCriteria(): array { return $this->criteria; }
    public function getComment(): ?string { return $this->comment; }
    public function getVersion(): ?string { return $this->version; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
}

<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An API token given to an editor (by an administrator) to send the figures of ITS modules
 * (POST /api/v1/statistiques). Only the SHA-256 of the token is stored: it is shown once.
 */
#[ORM\Entity]
class EditorApiToken
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Editor $editor;

    #[ORM\Column(length: 64, unique: true)]
    private string $tokenHash;

    #[ORM\Column(length: 100)]
    private string $label;

    /** Default visibility of the figures sent with this token (ModuleStat::VISIBILITY_*). */
    #[ORM\Column(length: 16)]
    private string $visibility;

    #[ORM\Column(length: 180)]
    private string $createdBy;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    /** @return array{0: self, 1: string} the token and its clear value, to show ONCE */
    public static function issue(Editor $editor, string $label, string $visibility, string $createdBy): array
    {
        $clear = 'dmc_'.bin2hex(random_bytes(24));
        $t = new self();
        $t->editor = $editor;
        $t->tokenHash = hash('sha256', $clear);
        $t->label = mb_substr(trim($label) ?: 'API', 0, 100);
        $t->visibility = ModuleStat::VISIBILITY_RANGE === $visibility ? ModuleStat::VISIBILITY_RANGE : ModuleStat::VISIBILITY_PRIVATE;
        $t->createdBy = $createdBy;
        $t->createdAt = new \DateTimeImmutable();

        return [$t, $clear];
    }

    public function getId(): ?int { return $this->id; }
    public function getEditor(): Editor { return $this->editor; }
    public function getLabel(): string { return $this->label; }
    public function getVisibility(): string { return $this->visibility; }
    public function getCreatedBy(): string { return $this->createdBy; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getLastUsedAt(): ?\DateTimeImmutable { return $this->lastUsedAt; }
    public function getRevokedAt(): ?\DateTimeImmutable { return $this->revokedAt; }
    public function isActive(): bool { return null === $this->revokedAt; }
    public function used(): void { $this->lastUsedAt = new \DateTimeImmutable(); }
    public function revoke(): void { $this->revokedAt ??= new \DateTimeImmutable(); }
}

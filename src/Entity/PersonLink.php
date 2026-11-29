<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A decision on an account (RM3976): it belongs to a person (owner_key), or it stays apart
 * (owner_key null: whatever GitHub says). Taken in THIS database — by an administrator, by the
 * person (code published on the account), or after a mail left without answer — and never carried by
 * a batch. Never deleted: undone (undone_at), so that every link keeps its history.
 */
#[ORM\Entity]
#[ORM\Table(name: 'person_link')]
#[ORM\Index(columns: ['account_key'])]
class PersonLink
{
    public const ADMIN = 'admin';
    public const CLAIM = 'claim';
    public const MAIL = 'mail';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $undoneAt = null;

    public function __construct(
        /** the account: 'login:<login>' or 'name:<name key>' (Person::getAccountKey()) */
        #[ORM\Column(length: 300)]
        private string $accountKey,
        /** the person it belongs to (its account key); null: it stays apart */
        #[ORM\Column(length: 300, nullable: true)]
        private ?string $ownerKey,
        #[ORM\Column(length: 16)]
        private string $source,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(onDelete: 'SET NULL')]
        private ?User $decidedBy = null,
        /** the proof, or why (« code publié dans la bio GitHub », « sans réponse au mail du 01/12 »…) */
        #[ORM\Column(length: 500, nullable: true)]
        private ?string $note = null,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getAccountKey(): string { return $this->accountKey; }
    public function getOwnerKey(): ?string { return $this->ownerKey; }
    public function getSource(): string { return $this->source; }
    public function getDecidedBy(): ?User { return $this->decidedBy; }
    public function getNote(): ?string { return $this->note; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUndoneAt(): ?\DateTimeImmutable { return $this->undoneAt; }
    public function undo(): static { $this->undoneAt = new \DateTimeImmutable(); return $this; }
}

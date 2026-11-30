<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * An administrator decides whether a GitHub account is a member of an editor (RM3995): a member the
 * catalogue cannot see (membership of the organisation kept private), or not a member although found
 * (a provider). Taken in THIS database, by keys (editor slug, login) so that the account need not be
 * known yet; never carried by a batch. Removing the decision gives the word back to the catalogue.
 */
#[ORM\Entity]
#[ORM\Table(name: 'editor_member_decision')]
#[ORM\UniqueConstraint(columns: ['editor_slug', 'login'])]
class EditorMemberDecision
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $decidedAt;

    public function __construct(
        #[ORM\Column(length: 120)]
        private string $editorSlug,
        /** GitHub login, lower case */
        #[ORM\Column(length: 100)]
        private string $login,
        #[ORM\Column]
        private bool $member,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(onDelete: 'SET NULL')]
        private ?User $decidedBy = null,
    ) {
        $this->login = mb_strtolower($login);
        $this->decidedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getEditorSlug(): string { return $this->editorSlug; }
    public function getLogin(): string { return $this->login; }
    public function isMember(): bool { return $this->member; }
    public function getDecidedBy(): ?User { return $this->decidedBy; }
    public function getDecidedAt(): \DateTimeImmutable { return $this->decidedAt; }

    public function decide(bool $member, ?User $by): static
    {
        $this->member = $member;
        $this->decidedBy = $by;
        $this->decidedAt = new \DateTimeImmutable();

        return $this;
    }
}

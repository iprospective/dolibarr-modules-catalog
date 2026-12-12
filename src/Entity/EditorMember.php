<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A contributor who is a member of an editor (RM3995): an employee, a partner of its organisation —
 * not every contributor (a provider committing now and then is a contributor only). Found by the
 * catalogue (an account publishing mostly the modules of the editor, a public member of its GitHub
 * organisation) and carried by the batches; what an administrator decides lives in prod only
 * (EditorMemberDecision).
 */
#[ORM\Entity]
#[ORM\Table(name: 'editor_member')]
#[ORM\UniqueConstraint(columns: ['editor_id', 'person_id'])]
class EditorMember
{
    /** publishes mostly the modules of the editor under its own account (app:editors:build) */
    public const PUBLISHES = 'publishes';
    /** public member of a GitHub organisation of the editor (app:editors:github-members) */
    public const ORGANISATION = 'organisation';
    /** an account named after the editor and a person: « atm-greg », « nicolas-eoxia » (RM4009) */
    public const NAME = 'name';
    /** signs commits with an address of the editor's domain (RM4009) */
    public const EMAIL = 'email';
    /** an account written « editor-person », found by app:people:company-accounts (RM4152) — kept apart from
     * the links « name » that app:editors:commits rebuilds by GitHub login */
    public const ACCOUNT = 'account';
    public const LABELS = [
        self::PUBLISHES => 'publie ses modules sous son compte',
        self::ORGANISATION => 'membre public de son organisation GitHub',
        self::NAME => 'son compte porte le nom de l\'éditeur',
        self::EMAIL => 'signe des commits avec une adresse de l\'éditeur',
        self::ACCOUNT => 'un de ses comptes porte le nom de l\'éditeur',
    ];

    /** the period it was a member, as its commits show it (RM4009): null, open */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $since = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $until = null;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Editor::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Editor $editor,
        #[ORM\ManyToOne(targetEntity: Person::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Person $person,
        #[ORM\Column(length: 16)]
        private string $origin,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getEditor(): Editor { return $this->editor; }
    public function getPerson(): Person { return $this->person; }
    public function getOrigin(): string { return $this->origin; }
    public function setOrigin(string $o): static { $this->origin = $o; return $this; }
    public function getOriginLabel(): string { return self::LABELS[$this->origin] ?? $this->origin; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getSince(): ?\DateTimeImmutable { return $this->since; }
    public function getUntil(): ?\DateTimeImmutable { return $this->until; }
    public function setPeriod(?\DateTimeImmutable $since, ?\DateTimeImmutable $until): static { $this->since = $since; $this->until = $until; return $this; }
}

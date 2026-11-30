<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * An address that signed commits of a person (RM4009). Public in the git history; kept to tie each
 * commit to the editor it was made for (its domain), and shown masked only (App\Twig\EmailExtension).
 */
#[ORM\Entity]
#[ORM\Table(name: 'person_email')]
#[ORM\Index(columns: ['domain'])]
class PersonEmail
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private string $domain;

    #[ORM\Column]
    private int $commits = 0;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $firstAt = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastAt = null;

    /** The GitHub account GitHub ties this address to (its commits are shown under it), null: none or not asked yet */
    #[ORM\Column(length: 100, nullable: true)]
    private ?string $login = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $loginCheckedAt = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Person::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Person $person,
        #[ORM\Column(length: 254, unique: true)]
        private string $email,
    ) {
        $this->email = mb_strtolower(trim($email));
        $this->domain = (string) substr(strrchr($this->email, '@') ?: '@', 1);
    }

    public function getId(): ?int { return $this->id; }
    public function getPerson(): Person { return $this->person; }
    public function setPerson(Person $person): static { $this->person = $person; return $this; }
    public function getEmail(): string { return $this->email; }
    public function getDomain(): string { return $this->domain; }
    public function getCommits(): int { return $this->commits; }
    public function getFirstAt(): ?\DateTimeImmutable { return $this->firstAt; }
    public function getLastAt(): ?\DateTimeImmutable { return $this->lastAt; }

    public function getLogin(): ?string { return $this->login; }
    public function getLoginCheckedAt(): ?\DateTimeImmutable { return $this->loginCheckedAt; }

    public function record(int $commits, ?\DateTimeImmutable $first, ?\DateTimeImmutable $last): static
    {
        $this->commits = $commits;
        $this->firstAt = $first;
        $this->lastAt = $last;

        return $this;
    }
}

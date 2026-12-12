<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A message sent through the contact form (RM4138): mailed to the team, and kept here so that nothing
 * is lost when a mail fails; read and closed in the administration.
 */
#[ORM\Entity]
#[ORM\Table(name: 'contact_message')]
class ContactMessage
{
    public const SUBJECTS = [
        'question' => 'Une question',
        'correction' => 'Corriger une fiche (module, éditeur, contributeur)',
        'editor' => 'Je suis l\'éditeur ou l\'auteur d\'un module',
        'security' => 'Signaler une faille de sécurité',
        'partnership' => 'Collaborer au projet',
        'other' => 'Autre',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private bool $mailed = false;

    #[ORM\Column]
    private bool $handled = false;

    public function __construct(
        #[ORM\Column(length: 100)]
        private string $name,
        #[ORM\Column(length: 180)]
        private string $email,
        #[ORM\Column(length: 20)]
        private string $subject,
        #[ORM\Column(type: Types::TEXT)]
        private string $message,
        #[ORM\Column(length: 300, nullable: true)]
        private ?string $about = null,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $user = null,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getEmail(): string { return $this->email; }
    public function getSubject(): string { return $this->subject; }
    public function getSubjectLabel(): string { return self::SUBJECTS[$this->subject] ?? $this->subject; }
    public function getMessage(): string { return $this->message; }
    public function getAbout(): ?string { return $this->about; }
    public function getUser(): ?User { return $this->user; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function isMailed(): bool { return $this->mailed; }
    public function setMailed(bool $v): static { $this->mailed = $v; return $this; }
    public function isHandled(): bool { return $this->handled; }
    public function setHandled(bool $v): static { $this->handled = $v; return $this; }
}

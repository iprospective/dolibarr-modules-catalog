<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * The commits an address signed in one month, in one scope (RM4009): a module (its key) or the core of
 * Dolibarr (« @core »). What makes it possible to give each commit to the editor it was made for — by the
 * domain of the address, else by the period the person belonged to an editor.
 */
#[ORM\Entity]
#[ORM\Table(name: 'person_email_month')]
#[ORM\UniqueConstraint(columns: ['email_id', 'scope', 'month'])]
#[ORM\Index(columns: ['scope'])]
class PersonEmailMonth
{
    public const CORE = '@core';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: PersonEmail::class)]
        #[ORM\JoinColumn(name: 'email_id', nullable: false, onDelete: 'CASCADE')]
        private PersonEmail $email,
        #[ORM\Column(length: 120)]
        private string $scope,
        #[ORM\Column(type: 'date_immutable')]
        private \DateTimeImmutable $month,
        #[ORM\Column]
        private int $commits,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getEmail(): PersonEmail { return $this->email; }
    public function getScope(): string { return $this->scope; }
    public function getMonth(): \DateTimeImmutable { return $this->month; }
    public function getCommits(): int { return $this->commits; }
}

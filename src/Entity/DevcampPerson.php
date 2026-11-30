<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A contributor was at a DevCamp (RM4007): named on its page of the wiki. */
#[ORM\Entity]
#[ORM\Table(name: 'devcamp_person')]
#[ORM\UniqueConstraint(columns: ['devcamp_id', 'person_id'])]
class DevcampPerson
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Devcamp::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Devcamp $devcamp,
        #[ORM\ManyToOne(targetEntity: Person::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Person $person,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getDevcamp(): Devcamp { return $this->devcamp; }
    public function getPerson(): Person { return $this->person; }
}

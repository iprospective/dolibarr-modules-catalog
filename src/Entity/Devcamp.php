<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A DevCamp of Dolibarr (RM4007): a meeting of the contributors, organised with the association,
 * read from its page on the wiki and its registration page on dolibarr.org (app:collect:devcamps). Who was there: DevcampEditor, DevcampPerson.
 */
#[ORM\Entity]
#[ORM\Table(name: 'devcamp')]
class Devcamp
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** its registration page on dolibarr.org */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $pageUrl = null;

    /** cancelled: nobody was there */
    #[ORM\Column(options: ['default' => false])]
    private bool $cancelled = false;

    /** its first day, when the page of the wiki gives it */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $startsOn = null;

    public function __construct(
        /** valence-2021 */
        #[ORM\Column(length: 80, unique: true)]
        private string $slug,
        #[ORM\Column(length: 160)]
        private string $name,
        #[ORM\Column(length: 80, nullable: true)]
        private ?string $city,
        #[ORM\Column(type: 'smallint')]
        private int $year,
        /** the page of the wiki it was read from */
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $wikiTitle = null,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getSlug(): string { return $this->slug; }
    public function getName(): string { return $this->name; }
    public function setName(string $v): static { $this->name = $v; return $this; }
    public function getCity(): ?string { return $this->city; }
    public function getYear(): int { return $this->year; }
    public function getPageUrl(): ?string { return $this->pageUrl; }
    public function isCancelled(): bool { return $this->cancelled; }
    public function getStartsOn(): ?\DateTimeImmutable { return $this->startsOn; }
    public function getWikiTitle(): ?string { return $this->wikiTitle; }
    public function setWikiTitle(?string $v): static { $this->wikiTitle = $v; return $this; }
    public function getWikiUrl(): ?string { return null !== $this->wikiTitle ? 'https://wiki.dolibarr.org/index.php/'.str_replace(' ', '_', $this->wikiTitle) : null; }
}

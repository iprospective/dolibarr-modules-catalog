<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An official Dolibarr "Preferred Partner" (https://www.dolibarr.org/partners, RM3942): name,
 * country, website, services, page on dolibarr.org. NO e-mail address, no street address (the
 * page shows them; they are not kept). Linked to the catalogue editor of the same website or name.
 */
#[ORM\Entity]
class Partner
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Editor $editor = null;

    /**
     * @param list<string> $services
     */
    public function __construct(
        #[ORM\Column(length: 255)]
        private string $name,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $country = null,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $website = null,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $pageUrl = null,
        #[ORM\Column(type: Types::JSON)]
        private array $services = [],
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getCountry(): ?string { return $this->country; }
    public function getWebsite(): ?string { return $this->website; }
    public function getPageUrl(): ?string { return $this->pageUrl; }
    /** @return list<string> */
    public function getServices(): array { return $this->services; }
    public function getEditor(): ?Editor { return $this->editor; }
    public function setEditor(?Editor $e): static { $this->editor = $e; return $this; }
}

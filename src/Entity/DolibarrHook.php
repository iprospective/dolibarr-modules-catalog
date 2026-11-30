<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A hook of Dolibarr (RM3985): a method a module writes in class/actions_*.class.php (doActions,
 * formObjectOptions…), called by the core in the contexts it declares (invoicecard, ordercard…).
 * Known ones are described by config/catalog/hooks.yaml; the others are kept as read in the code.
 */
#[ORM\Entity]
#[ORM\Table(name: 'dolibarr_hook')]
class DolibarrHook
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $label = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $domain = null;

    public function __construct(
        /** the method, as the core calls it (doActions) */
        #[ORM\Column(length: 100, unique: true)]
        private string $method,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getMethod(): string { return $this->method; }
    public function getLabel(): ?string { return $this->label; }
    public function setLabel(?string $v): static { $this->label = $v; return $this; }
    public function getDomain(): ?string { return $this->domain; }
    public function setDomain(?string $v): static { $this->domain = $v; return $this; }
}

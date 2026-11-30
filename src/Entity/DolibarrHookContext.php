<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A context of hooks of Dolibarr (RM3985): the page or the process where the core calls the hooks of
 * the modules (invoicecard: the card of a customer invoice). Described by config/catalog/hook_contexts.yaml.
 */
#[ORM\Entity]
#[ORM\Table(name: 'dolibarr_hook_context')]
class DolibarrHookContext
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
        #[ORM\Column(length: 100, unique: true)]
        private string $name,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getLabel(): ?string { return $this->label; }
    public function getDomain(): ?string { return $this->domain; }
}

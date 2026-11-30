<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A trigger of Dolibarr (RM3985): an event of the core (BILL_VALIDATE: a customer invoice is
 * validated) a module reacts to in core/triggers/interface_*.class.php. Named OBJECT_ACTION: its
 * object and action are read with config/catalog/hooks.yaml.
 */
#[ORM\Entity]
#[ORM\Table(name: 'dolibarr_trigger')]
class DolibarrTrigger
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** what it is about (« facture client ») */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $object = null;

    /** what happens to it (« validation ») */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $action = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $domain = null;

    public function __construct(
        #[ORM\Column(length: 100, unique: true)]
        private string $code,
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getCode(): string { return $this->code; }
    public function getObject(): ?string { return $this->object; }
    public function setObject(?string $v): static { $this->object = $v; return $this; }
    public function getAction(): ?string { return $this->action; }
    public function setAction(?string $v): static { $this->action = $v; return $this; }
    public function getDomain(): ?string { return $this->domain; }
    public function setDomain(?string $v): static { $this->domain = $v; return $this; }

    /** « Facture client : validation » */
    public function getLabel(): string
    {
        if (null === $this->object) {
            return $this->code;
        }

        return mb_strtoupper(mb_substr($this->object, 0, 1)).mb_substr($this->object, 1).(null !== $this->action ? ' : '.$this->action : '');
    }
}

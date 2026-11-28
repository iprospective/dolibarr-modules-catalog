<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A setting of the tool, changed by an administrator (App\Account\AppSettings). */
#[ORM\Entity]
class Setting
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    private string $name;

    #[ORM\Column(type: Types::JSON)]
    private mixed $value;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $updatedBy = null;

    public function __construct(string $name, mixed $value)
    {
        $this->name = $name;
        $this->set($value, null);
    }

    public function getName(): string { return $this->name; }
    public function getValue(): mixed { return $this->value; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function getUpdatedBy(): ?string { return $this->updatedBy; }

    public function set(mixed $value, ?string $by): void
    {
        $this->value = $value;
        $this->updatedBy = $by;
        $this->updatedAt = new \DateTimeImmutable();
    }
}

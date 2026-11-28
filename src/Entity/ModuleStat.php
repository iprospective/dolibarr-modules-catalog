<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Figures of a module for one month, sent by its editor through the API (downloads, installs,
 * sales): PRIVATE — never shown as such; they feed the quality score, and are shown publicly only
 * as a range ("100 à 1 000 téléchargements par an") when the editor chose it.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['module_id', 'period'])]
class ModuleStat
{
    public const VISIBILITY_PRIVATE = 'private';
    public const VISIBILITY_RANGE = 'range';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Module $module;

    /** First day of the month. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $period;

    #[ORM\Column(nullable: true)]
    private ?int $downloads = null;

    #[ORM\Column(nullable: true)]
    private ?int $installs = null;

    #[ORM\Column(nullable: true)]
    private ?int $sales = null;

    #[ORM\Column(length: 16)]
    private string $visibility = self::VISIBILITY_PRIVATE;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $receivedAt;

    public function __construct(Module $module, \DateTimeImmutable $period)
    {
        $this->module = $module;
        $this->period = $period;
        $this->receivedAt = new \DateTimeImmutable();
    }

    public function record(?int $downloads, ?int $installs, ?int $sales, string $visibility): static
    {
        $this->downloads = null === $downloads ? null : max(0, $downloads);
        $this->installs = null === $installs ? null : max(0, $installs);
        $this->sales = null === $sales ? null : max(0, $sales);
        $this->visibility = self::VISIBILITY_RANGE === $visibility ? self::VISIBILITY_RANGE : self::VISIBILITY_PRIVATE;
        $this->receivedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getModule(): Module { return $this->module; }
    public function getPeriod(): \DateTimeImmutable { return $this->period; }
    public function getDownloads(): ?int { return $this->downloads; }
    public function getInstalls(): ?int { return $this->installs; }
    public function getSales(): ?int { return $this->sales; }
    public function getVisibility(): string { return $this->visibility; }
    public function getReceivedAt(): \DateTimeImmutable { return $this->receivedAt; }
}

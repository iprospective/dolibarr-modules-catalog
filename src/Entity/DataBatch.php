<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** A batch of data applied to this database (RM3968, app:data:apply): in order, never twice. */
#[ORM\Entity]
#[ORM\Table(name: 'data_batch')]
class DataBatch
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** number of the batch in the series of the exporting database */
    #[ORM\Column]
    private int $batch;

    #[ORM\Column(length: 255)]
    private string $label;

    #[ORM\Column]
    private bool $full = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $appliedAt;

    #[ORM\Column(length: 40)]
    private string $checksum;

    /** per table: insert, update, delete, same */
    #[ORM\Column(type: 'json')]
    private array $counts = [];

    public function getId(): ?int { return $this->id; }
    public function getBatch(): int { return $this->batch; }
    public function getLabel(): string { return $this->label; }
    public function isFull(): bool { return $this->full; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getAppliedAt(): \DateTimeImmutable { return $this->appliedAt; }
    public function getCounts(): array { return $this->counts; }
}

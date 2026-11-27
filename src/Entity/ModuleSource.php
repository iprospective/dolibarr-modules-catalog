<?php

namespace App\Entity;

use App\Enum\SourceType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Where a module was seen, with the raw collected payload: every collected
 * field can be traced back to a source and re-collected.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['module_id', 'type', 'reference'])]
class ModuleSource
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'sources')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Module $module;

    #[ORM\Column(length: 16, enumType: SourceType::class)]
    private SourceType $type;

    /** Path, URL or external id, depending on the type. */
    #[ORM\Column(length: 512)]
    private string $reference;

    #[ORM\Column(type: Types::JSON)]
    private array $payload = [];

    #[ORM\Column(length: 64)]
    private string $payloadHash = '';

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $fetchedAt;

    public function __construct(Module $module, SourceType $type, string $reference)
    {
        $this->module = $module;
        $this->type = $type;
        $this->reference = $reference;
        $this->fetchedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getModule(): Module { return $this->module; }
    public function getType(): SourceType { return $this->type; }
    public function getReference(): string { return $this->reference; }
    public function getPayload(): array { return $this->payload; }
    public function getPayloadHash(): string { return $this->payloadHash; }
    public function getFetchedAt(): \DateTimeImmutable { return $this->fetchedAt; }

    /** @return bool true when the payload changed */
    public function record(array $payload): bool
    {
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $changed = $hash !== $this->payloadHash;
        $this->payload = $payload;
        $this->payloadHash = $hash;
        $this->fetchedAt = new \DateTimeImmutable();

        return $changed;
    }
}

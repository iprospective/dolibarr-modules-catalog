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

    /** Human label of where the module was found: "Dolistore", "GitHub · owner/repo", "Dolibiz", "Dépôt local". */
    public function getLabel(): string
    {
        return match ($this->type) {
            SourceType::Dolistore => 'Dolistore',
            SourceType::Github => 'GitHub · '.($this->payload['repository'] ?? preg_replace('#^https?://[^/]+/|\#.*$#', '', $this->reference)).($this->isFork() ? ' (fork)' : ''),
            SourceType::Marketplace => ucfirst((string) ($this->payload['site'] ?? parse_url($this->reference, PHP_URL_HOST) ?? 'Place de marché')),
            SourceType::Local => 'Dépôt local',
            SourceType::Git => 'Dépôt git',
            SourceType::Forge => ($this->payload['forge_name'] ?? 'Forge').' · '.($this->payload['repository'] ?? preg_replace('#^https?://[^/]+/|\#.*$#', '', $this->reference)).($this->isFork() ? ' (fork)' : ''),
        };
    }

    /** A GitHub fork of another repository: its owner is a contributor of the module, not its publisher. */
    public function isFork(): bool
    {
        return !empty($this->payload['fork']);
    }

    /** "owner/name" of the repository this one was forked from. */
    public function getForkParent(): ?string
    {
        return $this->payload['fork_parent'] ?? null;
    }

    /** Public link to the listing / repository, null for a local checkout. */
    public function getPublicUrl(): ?string
    {
        return match ($this->type) {
            SourceType::Dolistore, SourceType::Marketplace => $this->reference,
            SourceType::Github, SourceType::Forge => $this->payload['html_url'] ?? strtok($this->reference, '#'),
            default => null,
        };
    }

    /** @return bool true when the payload changed */
    public function record(array $payload): bool
    {
        // a payload is stored as json: never let one badly encoded string of a third-party page break a whole collection
        array_walk_recursive($payload, static function (&$v): void {
            if (is_string($v) && !mb_check_encoding($v, 'UTF-8')) {
                $v = mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
            }
        });
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $changed = $hash !== $this->payloadHash;
        if ($changed) {
            $this->payload = $payload;
            $this->payloadHash = $hash;
        }
        // unchanged (RM3968): nothing written, except the date of the last reading once a week
        if ($changed || \App\Entity\Seen::stale($this->fetchedAt)) {
            $this->fetchedAt = new \DateTimeImmutable();
        }

        return $changed;
    }
}

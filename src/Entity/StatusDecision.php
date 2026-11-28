<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A decision of an administrator on a status (RM3941): the lifecycle of a module (replaced by…,
 * integrated into the core, withdrawn…), the activity of an editor or a contributor (stopped…).
 * Kept by KEY (module key, editor slug, person login or name) and not by id, in its own table: it
 * survives the recrawls and the reloads of the catalogue (load-data keeps this table), and is
 * applied again over the computed status by app:quality:compute.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['target_type', 'target_key', 'field'])]
class StatusDecision
{
    public const MODULE = 'module';
    public const EDITOR = 'editor';
    public const PERSON = 'person';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $note = null;

    /** for a replaced module: the key of the module that replaces it */
    #[ORM\Column(length: 191, nullable: true)]
    private ?string $relatedKey = null;

    #[ORM\Column(length: 180)]
    private string $decidedBy;

    #[ORM\Column]
    private \DateTimeImmutable $decidedAt;

    public function __construct(
        #[ORM\Column(length: 16)]
        private string $targetType,
        #[ORM\Column(length: 191)]
        private string $targetKey,
        #[ORM\Column(length: 16)]
        private string $field,
        #[ORM\Column(length: 32)]
        private string $value,
        string $decidedBy,
    ) {
        $this->decidedBy = $decidedBy;
        $this->decidedAt = new \DateTimeImmutable();
    }

    /** The key of a person: its login, else its normalized name. */
    public static function personKey(Person $p): string
    {
        return null !== $p->getLogin() ? 'login:'.$p->getLogin() : 'name:'.$p->getNameKey();
    }

    public function getTargetType(): string { return $this->targetType; }
    public function getTargetKey(): string { return $this->targetKey; }
    public function getField(): string { return $this->field; }
    public function getValue(): string { return $this->value; }
    public function getNote(): ?string { return $this->note; }
    public function getRelatedKey(): ?string { return $this->relatedKey; }
    public function getDecidedBy(): string { return $this->decidedBy; }
    public function getDecidedAt(): \DateTimeImmutable { return $this->decidedAt; }

    public function decide(string $value, ?string $note, ?string $relatedKey, string $by): static
    {
        $this->value = $value;
        $this->note = null !== $note && '' !== trim($note) ? mb_substr(trim($note), 0, 2000) : null;
        $this->relatedKey = $relatedKey;
        $this->decidedBy = $by;
        $this->decidedAt = new \DateTimeImmutable();

        return $this;
    }
}

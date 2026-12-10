<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The versions of Dolibarr a module can run on, computed from its code (RM4122, app:analyse:compat):
 * the range its use of the API of the core allows, what sets its bounds, and what it uses that exists
 * nowhere. Read from one of its own repositories, at the commit noted.
 */
#[ORM\Entity]
#[ORM\Table(name: 'module_core_compat')]
#[ORM\UniqueConstraint(columns: ['module_id'])]
class ModuleCoreCompat
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $minMajor = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $maxMajor = null;

    /** the versions indexed when it was computed (« 8 or before », « up to develop ») */
    #[ORM\Column(type: Types::SMALLINT)]
    private int $indexedMin = 0;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $indexedMax = 0;

    #[ORM\Column]
    private int $symbols = 0;

    #[ORM\Column]
    private int $files = 0;

    #[ORM\Column]
    private int $parseErrors = 0;

    #[ORM\Column(length: 300)]
    private string $source = '';

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $commit = null;

    /** @var array{min: list<array{what: string, since: int}>, max: list<array{what: string, until: int, why: string}>} */
    #[ORM\Column(type: Types::JSON)]
    private array $limits = ['min' => [], 'max' => []];

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $unknown = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $computedAt;

    public function __construct(
        #[ORM\OneToOne(targetEntity: Module::class)]
        #[ORM\JoinColumn(name: 'module_id', nullable: false, onDelete: 'CASCADE')]
        private Module $module,
    ) {
        $this->computedAt = new \DateTimeImmutable();
    }

    /** @param array{min: ?int, max: ?int, symbols: int, limits_min: list<array>, limits_max: list<array>, unknown: list<string>} $r */
    public function record(array $r, int $indexedMin, int $indexedMax, int $files, int $parseErrors, string $source, ?string $commit): void
    {
        [$this->minMajor, $this->maxMajor, $this->symbols, $this->unknown] = [$r['min'], $r['max'], $r['symbols'], $r['unknown']];
        $this->limits = ['min' => $r['limits_min'], 'max' => $r['limits_max'], 'php8' => $r['php8'] ?? []];
        [$this->indexedMin, $this->indexedMax, $this->files, $this->parseErrors, $this->source, $this->commit] = [$indexedMin, $indexedMax, $files, $parseErrors, mb_substr($source, 0, 300), $commit];
        $this->computedAt = new \DateTimeImmutable();
    }

    public function getModule(): Module { return $this->module; }
    public function getMinMajor(): ?int { return $this->minMajor; }
    public function getMaxMajor(): ?int { return $this->maxMajor; }
    public function getIndexedMin(): int { return $this->indexedMin; }
    public function getIndexedMax(): int { return $this->indexedMax; }
    public function getSymbols(): int { return $this->symbols; }
    public function getFiles(): int { return $this->files; }
    public function getParseErrors(): int { return $this->parseErrors; }
    public function getSource(): string { return $this->source; }
    public function getCommit(): ?string { return $this->commit; }
    /** @return array{min: list<array{what: string, since: int}>, max: list<array{what: string, until: int, why: string}>} */
    public function getLimits(): array { return $this->limits; }
    /** @return list<string> */
    public function getUnknown(): array { return $this->unknown; }
    public function getComputedAt(): \DateTimeImmutable { return $this->computedAt; }
    /** The range is empty: what it uses never existed all together in one version. */
    public function isConflicting(): bool { return null === $this->minMajor && $this->symbols > 0; }
}

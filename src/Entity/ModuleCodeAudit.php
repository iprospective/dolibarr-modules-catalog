<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The audit of the code of a module (RM4123, app:analyse:compat): scores by family (security,
 * robustness), the results of each rule, the findings with their file and line, its public pages.
 */
#[ORM\Entity]
#[ORM\Table(name: 'module_code_audit')]
#[ORM\UniqueConstraint(columns: ['module_id'])]
class ModuleCodeAudit
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** @var array<string, ?int> family => 0-100 */
    #[ORM\Column(type: Types::JSON)]
    private array $scores = [];

    /** @var array<string, array{ok: int, ko: int}> */
    #[ORM\Column(type: Types::JSON)]
    private array $checks = [];

    /** @var list<array{rule: string, file: string, line: int, message: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $findings = [];

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $publicPages = [];

    /** @var array{below: ?string, removed: array<string, string>, deprecated: array<string, string>} (RM4135) */
    #[ORM\Column(type: Types::JSON, options: ['default' => '{}'])]
    private array $php = [];

    /** @var array<string, mixed> languages, translations, libraries, copies of the core, tests, history (RM4135) */
    #[ORM\Column(type: Types::JSON, options: ['default' => '{}'])]
    private array $package = [];

    #[ORM\Column]
    private int $files = 0;

    #[ORM\Column]
    private int $parseErrors = 0;

    #[ORM\Column(length: 300)]
    private string $source = '';

    /** the directory of the module in its repository (links to the files) */
    #[ORM\Column(length: 300)]
    private string $path = '';

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $commit = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $computedAt;

    public function __construct(
        #[ORM\OneToOne(targetEntity: Module::class)]
        #[ORM\JoinColumn(name: 'module_id', nullable: false, onDelete: 'CASCADE')]
        private Module $module,
    ) {
        $this->computedAt = new \DateTimeImmutable();
    }

    public function record(array $scores, array $checks, array $findings, array $publicPages, int $files, int $parseErrors, string $source, string $path, ?string $commit, array $php = [], array $package = []): void
    {
        [$this->php, $this->package] = [$php, $package];
        [$this->scores, $this->checks, $this->findings, $this->publicPages] = [$scores, $checks, $findings, $publicPages];
        [$this->files, $this->parseErrors, $this->source, $this->path, $this->commit] = [$files, $parseErrors, mb_substr($source, 0, 300), mb_substr($path, 0, 300), $commit];
        $this->computedAt = new \DateTimeImmutable();
    }

    public function getModule(): Module { return $this->module; }
    /** @return array<string, ?int> */
    public function getScores(): array { return $this->scores; }
    /** @return array<string, array{ok: int, ko: int}> */
    public function getChecks(): array { return $this->checks; }
    /** @return list<array{rule: string, file: string, line: int, message: string}> */
    public function getFindings(): array { return $this->findings; }
    /** @return list<string> */
    public function getPublicPages(): array { return $this->publicPages; }
    /** @return array{below?: ?string, removed?: array<string, string>, deprecated?: array<string, string>} */
    public function getPhp(): array { return $this->php; }
    /** @return array<string, mixed> */
    public function getPackage(): array { return $this->package; }
    public function getFiles(): int { return $this->files; }
    public function getParseErrors(): int { return $this->parseErrors; }
    public function getSource(): string { return $this->source; }
    public function getPath(): string { return $this->path; }
    public function getCommit(): ?string { return $this->commit; }
    public function getComputedAt(): \DateTimeImmutable { return $this->computedAt; }
}

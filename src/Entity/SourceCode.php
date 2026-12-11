<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The code of a module as its repository holds it at its last commit: kept in a minimal bare mirror
 * (depth 1; only the directory of the module when the repository holds more), refreshed by
 * app:collect:code. One row per source (a repository, a directory in it).
 */
#[ORM\Entity]
#[ORM\Table(name: 'source_code')]
#[ORM\UniqueConstraint(columns: ['source_id'])]
class SourceCode
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $commit = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $committedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $syncedAt;

    #[ORM\Column(options: ['default' => 0])]
    private int $files = 0;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private string $bytes = '0';

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $error = null;

    /** A fork (RM4121): its commits the repository it comes from has not, and those it lacks (null: not a fork) */
    #[ORM\Column(nullable: true)]
    private ?int $ahead = null;

    #[ORM\Column(nullable: true)]
    private ?int $behind = null;

    public function __construct(
        #[ORM\OneToOne(targetEntity: ModuleSource::class)]
        #[ORM\JoinColumn(name: 'source_id', nullable: false, onDelete: 'CASCADE')]
        private ModuleSource $source,
        #[ORM\Column(length: 300)]
        private string $repository,
        #[ORM\Column(length: 300)]
        private string $path,
    ) {
        $this->syncedAt = new \DateTimeImmutable();
    }

    public function record(?string $commit, ?\DateTimeImmutable $committedAt, int $files, int $bytes, ?string $error, string $repository, string $path): void
    {
        [$this->commit, $this->committedAt, $this->files, $this->bytes, $this->error] = [$commit, $committedAt, $files, (string) $bytes, null === $error ? null : mb_substr($error, 0, 500)];
        [$this->repository, $this->path] = [$repository, $path];
        $this->syncedAt = new \DateTimeImmutable();
    }

    /** @param array{ahead: int, behind: int}|null $divergence */
    public function setDivergence(?array $divergence): void
    {
        [$this->ahead, $this->behind] = [$divergence['ahead'] ?? null, $divergence['behind'] ?? null];
    }

    public function getAhead(): ?int { return $this->ahead; }
    public function getBehind(): ?int { return $this->behind; }
    public function getId(): ?int { return $this->id; }
    public function getSource(): ModuleSource { return $this->source; }
    public function getRepository(): string { return $this->repository; }
    /** The directory of the module in the repository ('' at its top). */
    public function getPath(): string { return $this->path; }
    public function getCommit(): ?string { return $this->commit; }
    public function getCommittedAt(): ?\DateTimeImmutable { return $this->committedAt; }
    public function getSyncedAt(): \DateTimeImmutable { return $this->syncedAt; }
    public function getFiles(): int { return $this->files; }
    public function getBytes(): int { return (int) $this->bytes; }
    public function getError(): ?string { return $this->error; }
}

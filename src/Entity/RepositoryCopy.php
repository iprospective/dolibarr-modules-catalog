<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The private copy of a repository in our GitLab (RM4162): a repository of a module or one of its forks,
 * under dolibarr/thirdparty/{modules,forks}/<owner>/<repository>, and where its import stands.
 */
#[ORM\Entity]
#[ORM\Table(name: 'repository_copy')]
#[ORM\UniqueConstraint(columns: ['url'])]
class RepositoryCopy
{
    public const MODULE = 'module';
    public const FORK = 'fork';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(nullable: true)]
    private ?int $gitlabId = null;

    /** importing, done, failed */
    #[ORM\Column(length: 16)]
    private string $status = 'new';

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $error = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\Column(length: 300)]
        private string $url,
        #[ORM\Column(length: 8)]
        private string $kind,
        #[ORM\Column(length: 300)]
        private string $gitlabPath,
    ) {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function state(string $status, ?int $gitlabId = null, ?string $error = null): void
    {
        [$this->status, $this->error] = [$status, null === $error ? null : mb_substr($error, 0, 500)];
        null !== $gitlabId && $this->gitlabId = $gitlabId;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getUrl(): string { return $this->url; }
    public function getKind(): string { return $this->kind; }
    public function getGitlabPath(): string { return $this->gitlabPath; }
    public function getGitlabId(): ?int { return $this->gitlabId; }
    public function getStatus(): string { return $this->status; }
    public function getError(): ?string { return $this->error; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
}

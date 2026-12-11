<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A symbol of the API of the core of Dolibarr (RM4122): a function, a class, a method or a file, with
 * the major versions that have it and, version by version, its signature (« required,total[,return
 * type] » for a function or a method, the parent of a class). Built by app:core:index from the tags of
 * the repository of Dolibarr; what a module uses of it tells the versions it can run on.
 */
#[ORM\Entity]
#[ORM\Table(name: 'core_symbol')]
#[ORM\UniqueConstraint(columns: ['kind', 'name'])]
class CoreSymbol
{
    public const FUNCTION = 'function';
    public const KLASS = 'class';
    public const METHOD = 'method';
    public const FILE = 'file';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * @param list<int>             $versions major versions that have it
     * @param array<string, string> $detail   major => signature or parent
     */
    public function __construct(
        #[ORM\Column(length: 16)]
        private string $kind,
        #[ORM\Column(length: 300)]
        private string $name,
        #[ORM\Column(type: Types::JSON)]
        private array $versions,
        #[ORM\Column(type: Types::JSON)]
        private array $detail = [],
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getKind(): string { return $this->kind; }
    public function getName(): string { return $this->name; }
    /** @return list<int> */
    public function getVersions(): array { return $this->versions; }
    /** @return array<string, string> */
    public function getDetail(): array { return $this->detail; }
}

<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Where the core of Dolibarr calls a hook, starts a trigger or opens a context of hooks (RM4205), read in
 * its code at its last release — the code is what the documentation of the hooks follows: a page that
 * runs initHooks(['invoicecard']) then executeHooks('doActions') is where a module that implements
 * doActions in the context invoicecard acts. Recomputed as a whole by app:core:calls-index.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(columns: ['kind', 'name', 'file', 'function'])]
#[ORM\Index(columns: ['kind', 'name'])]
class CoreCall
{
    public const HOOK = 'hook';
    public const TRIGGER = 'trigger';
    public const CONTEXT = 'context';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** @param list<string> $contexts for a hook: the contexts the file opens (initHooks) */
    public function __construct(
        #[ORM\Column(length: 8)]
        private string $kind,
        #[ORM\Column(length: 100)]
        private string $name,
        /** path under htdocs/ */
        #[ORM\Column(length: 255)]
        private string $file,
        /** Class::method or function that makes the call, '' at the top of a page */
        #[ORM\Column(length: 160, options: ['default' => ''])]
        private string $function = '',
        #[ORM\Column]
        private int $line = 1,
        #[ORM\Column(options: ['default' => 1])]
        private int $count = 1,
        #[ORM\Column(type: 'json')]
        private array $contexts = [],
        /** the release read */
        #[ORM\Column(length: 20)]
        private string $version = '',
    ) {
    }

    public function getId(): ?int { return $this->id; }
    public function getKind(): string { return $this->kind; }
    public function getName(): string { return $this->name; }
    public function getFile(): string { return $this->file; }
    public function getFunction(): string { return $this->function; }
    public function getLine(): int { return $this->line; }
    public function getCount(): int { return $this->count; }
    /** @return list<string> */
    public function getContexts(): array { return $this->contexts; }
    public function getVersion(): string { return $this->version; }
}

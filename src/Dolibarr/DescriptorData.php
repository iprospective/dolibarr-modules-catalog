<?php

namespace App\Dolibarr;

/** What can be read statically from a module descriptor (core/modules/modXxx.class.php). */
final class DescriptorData
{
    /**
     * @param string[]             $depends
     * @param string[]             $requiredBy
     * @param string[]             $conflictWith
     * @param array<string, mixed> $moduleParts
     */
    public function __construct(
        public readonly string $className,
        public readonly string $name,
        public readonly ?int $numero = null,
        public readonly ?string $family = null,
        public readonly ?string $description = null,
        public readonly ?string $editorName = null,
        public readonly ?string $editorUrl = null,
        public readonly ?string $version = null,
        public readonly array $depends = [],
        public readonly array $requiredBy = [],
        public readonly array $conflictWith = [],
        public readonly ?string $dolibarrMin = null,
        public readonly ?string $phpMin = null,
        public readonly array $moduleParts = [],
        public readonly int $rightsCount = 0,
        public readonly ?string $urlLastVersion = null,
    ) {
    }

    /** Same data with another version (e.g. the real Dolibarr version for core modules declaring "dolibarr"). */
    public function withVersion(?string $version): self
    {
        $args = get_object_vars($this);
        $args['version'] = $version;

        return new self(...$args);
    }

    public function toArray(): array
    {
        return get_object_vars($this);
    }
}

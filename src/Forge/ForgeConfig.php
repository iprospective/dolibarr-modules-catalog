<?php

namespace App\Forge;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/** The forges explored (config/catalog/forges.yaml), for display: all of them, or those of an editor. */
final class ForgeConfig
{
    private ?array $forges = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%/config/catalog/forges.yaml')]
        private readonly string $file,
    ) {
    }

    /** @return array<string, array{type: string, name: string, url: string, editor?: string}> */
    public function all(): array
    {
        return $this->forges ??= Yaml::parseFile($this->file)['forges'] ?? [];
    }

    /** @return array<string, array{type: string, name: string, url: string, editor?: string}> the forges of an editor */
    public function ofEditor(string $slug): array
    {
        return array_filter($this->all(), static fn (array $f) => ($f['editor'] ?? null) === $slug);
    }
}

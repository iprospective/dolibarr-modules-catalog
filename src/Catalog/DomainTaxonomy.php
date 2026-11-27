<?php

namespace App\Catalog;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * The functional domains of features (config/catalog/domains.yaml): two levels, a feature carries
 * the path "domain/subdomain" (or "domain" alone).
 */
final class DomainTaxonomy
{
    /** @var array<string, array{fr: string, en: string, hint: ?string, parent: ?string}> path => node */
    private array $nodes = [];

    public function __construct(
        #[Autowire('%kernel.project_dir%/config/catalog/domains.yaml')]
        string $file,
    ) {
        $data = Yaml::parseFile($file);
        foreach ($data['domains'] ?? [] as $key => $domain) {
            $this->nodes[$key] = ['fr' => $domain['fr'], 'en' => $domain['en'] ?? $domain['fr'], 'hint' => $domain['hint'] ?? null, 'parent' => null];
            foreach ($domain['children'] ?? [] as $childKey => $child) {
                $this->nodes[$key.'/'.$childKey] = ['fr' => $child['fr'], 'en' => $child['en'] ?? $child['fr'], 'hint' => $child['hint'] ?? null, 'parent' => $key];
            }
        }
    }

    public function has(string $path): bool
    {
        return isset($this->nodes[$path]);
    }

    /** "stock/lots" → "Produits et stock › Lots, séries et péremption" */
    public function label(?string $path, bool $full = true): string
    {
        if (null === $path || !isset($this->nodes[$path])) {
            return (string) $path;
        }
        $node = $this->nodes[$path];

        return null !== $node['parent'] && $full ? $this->nodes[$node['parent']]['fr'].' › '.$node['fr'] : $node['fr'];
    }

    /** @return list<string> top-level domains, in file order */
    public function roots(): array
    {
        return array_keys(array_filter($this->nodes, static fn ($n) => null === $n['parent']));
    }

    /** @return list<string> subdomains of a domain */
    public function children(string $root): array
    {
        return array_keys(array_filter($this->nodes, static fn ($n) => $n['parent'] === $root));
    }

    /** @return array<string, string> path => full label, for a select */
    public function choices(): array
    {
        $out = [];
        foreach ($this->roots() as $root) {
            $out[$root] = $this->nodes[$root]['fr'];
            foreach ($this->children($root) as $child) {
                $out[$child] = '— '.$this->nodes[$child]['fr'];
            }
        }

        return $out;
    }

    /** The taxonomy as a list for an agent: "stock/lots — Lots, séries et péremption (hint)". */
    public function asText(): string
    {
        $lines = [];
        foreach ($this->roots() as $root) {
            $lines[] = sprintf('%s — %s / %s', $root, $this->nodes[$root]['fr'], $this->nodes[$root]['en']);
            foreach ($this->children($root) as $child) {
                $n = $this->nodes[$child];
                $lines[] = sprintf('  %s — %s / %s%s', $child, $n['fr'], $n['en'], null !== $n['hint'] ? ' ('.$n['hint'].')' : '');
            }
        }

        return implode("\n", $lines);
    }
}

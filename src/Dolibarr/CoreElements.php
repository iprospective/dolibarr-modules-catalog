<?php

namespace App\Dolibarr;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * The elements of Dolibarr a module can touch (config/catalog/core_elements.yaml): the element behind a
 * name found in a module — a table, the object type of a tab, the element type of an extrafield, the
 * name of a right, a main menu, the folder of a document model.
 */
final class CoreElements
{
    /** @var array<string, string> element => label */
    private array $labels = [];
    /** @var array<string, string> alias => element */
    private array $aliases = [];
    /** @var array<string, string> alias without its underscores => element (« ordersupplier ») */
    private array $compact = [];

    public function __construct(#[Autowire('%kernel.project_dir%/config/catalog/core_elements.yaml')] string $file)
    {
        foreach (Yaml::parseFile($file) as $element => $d) {
            $this->labels[$element] = $d['label'];
            $this->aliases[$element] = $element;
            foreach ($d['aliases'] ?? [] as $alias) {
                $this->aliases[strtolower((string) $alias)] = $element;
            }
        }
        foreach ($this->aliases as $alias => $element) {
            $this->compact[str_replace('_', '', $alias)] ??= $element;
        }
    }

    /** The element behind a name: « llx_facturedet », « invoice », « fk_mainmenu=billing »… (null: none known). */
    public function resolve(?string $name): ?string
    {
        $name = strtolower(trim((string) $name));
        $name = (string) preg_replace(['/^(llx_|main_db_prefix)/', '/_extrafields$/'], '', $name);
        if ('' === $name) {
            return null;
        }
        if (isset($this->aliases[$name])) {
            return $this->aliases[$name];
        }
        // « categories_product », « commande_fournisseur_dispatch »… : the longest known prefix
        $best = null;
        foreach ($this->aliases as $alias => $element) {
            if (\strlen($alias) >= 4 && str_starts_with($name, $alias.'_') && (null === $best || \strlen($alias) > \strlen($best))) {
                $best = $alias;
            }
        }

        return null !== $best ? $this->aliases[$best] : null;
    }

    /** The element of a hook context: « invoicecard », « thirdpartylist », « ordersuppliercard »… */
    public function context(string $context): ?string
    {
        $name = strtolower($context);
        for ($i = 0; $i < 2; ++$i) {
            if (null !== ($e = $this->resolve($name) ?? $this->compact[$name] ?? null)) {
                return $e;
            }
            $name = (string) preg_replace('/(card|list|dao|index|lines?|view|note|document|contact|agenda|info|stats|tab|area|edit|create|setup)$/', '', $name);
        }

        return null;
    }

    /** The element of a trigger of the core: « BILL_VALIDATE », « LINEORDER_SUPPLIER_DELETE »… */
    public function trigger(string $code): ?string
    {
        $parts = explode('_', (string) preg_replace('/^line/', '', strtolower($code)));
        for ($n = \count($parts); $n > 0; --$n) {
            $name = implode('_', \array_slice($parts, 0, $n));
            if (null !== ($e = $this->aliases[$name] ?? $this->compact[str_replace('_', '', $name)] ?? null)) {
                return $e;
            }
        }

        return null;
    }

    public function label(string $element): string
    {
        return $this->labels[$element] ?? $element;
    }

    /** @return array<string, string> element => label */
    public function all(): array
    {
        return $this->labels;
    }
}

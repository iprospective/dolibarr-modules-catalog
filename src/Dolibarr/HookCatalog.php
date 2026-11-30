<?php

namespace App\Dolibarr;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * What a hook or a trigger of Dolibarr is (RM3985), by config/catalog/hooks.yaml: ORDER_VALIDATE →
 * object « commande client », action « validation », domain ventes/commandes; doActions → « actions
 * ajoutées sur les fiches ».
 */
final class HookCatalog
{
    private array $objects;
    private array $actions;
    private array $hooks;
    private array $coreFiles;
    private array $contexts;

    public function __construct(
        #[Autowire('%kernel.project_dir%/config/catalog/hooks.yaml')] string $file,
        #[Autowire('%kernel.project_dir%/config/catalog/hook_contexts.yaml')] ?string $contextsFile = null,
    ) {
        $this->contexts = null !== $contextsFile && is_file($contextsFile) ? (Yaml::parseFile($contextsFile) ?? []) : [];
        $data = Yaml::parseFile($file);
        $this->objects = $data['objects'] ?? [];
        uksort($this->objects, static fn ($a, $b) => \strlen($b) <=> \strlen($a)); // the longest first
        $this->actions = $data['actions'] ?? [];
        uksort($this->actions, static fn ($a, $b) => \strlen($b) <=> \strlen($a));
        $this->hooks = $data['hooks'] ?? [];
        $this->coreFiles = array_flip(array_map('strtolower', $data['core_trigger_files'] ?? []));
    }

    /** @return array{object: string, action: ?string, domain: ?string}|null null: not a trigger of Dolibarr we know */
    public function trigger(string $code): ?array
    {
        foreach ($this->objects as $prefix => [$object, $domain]) {
            if ($code !== $prefix && !str_starts_with($code, $prefix.'_')) {
                continue;
            }
            $rest = (string) substr($code, \strlen($prefix) + 1);
            $action = '' === $rest ? null : strtolower(str_replace('_', ' ', $rest));
            foreach ($this->actions as $suffix => $label) {
                if ($rest === $suffix || str_ends_with($rest, '_'.$suffix)) {
                    $action = $label;
                    break;
                }
            }

            return ['object' => $object, 'action' => $action, 'domain' => $domain];
        }

        return null;
    }

    public function isTrigger(string $code): bool
    {
        return null !== $this->trigger($code);
    }

    /** A trigger file of the Dolibarr core (in a full copy of Dolibarr): not a module's. */
    public function isCoreTriggerFile(string $path): bool
    {
        return isset($this->coreFiles[strtolower(basename($path))]);
    }

    /** @return array{label: ?string, domain: ?string} a context of hooks (invoicecard) */
    public function context(string $name): array
    {
        [$label, $domain] = array_pad((array) ($this->contexts[$name] ?? $this->contexts[strtolower($name)] ?? []), 2, null);

        return ['label' => $label, 'domain' => '' !== (string) $domain ? $domain : null];
    }

    /** @return array{label: ?string, domain: ?string} */
    public function hook(string $method): array
    {
        [$label, $domain] = $this->hooks[$method] ?? $this->hooks[lcfirst($method)] ?? [null, null];

        return ['label' => $label, 'domain' => $domain];
    }
}

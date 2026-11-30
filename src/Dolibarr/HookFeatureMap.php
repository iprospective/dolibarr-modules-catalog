<?php

namespace App\Dolibarr;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * From a hook or a trigger to the feature it stands for (RM3985), by config/catalog/hooks.yaml:
 * ORDER_VALIDATE → "Commande client : validation (trigger)", domain ventes/commandes.
 */
final class HookFeatureMap
{
    private array $objects;
    private array $actions;
    private array $hooks;
    private array $coreFiles;

    public function __construct(#[Autowire('%kernel.project_dir%/config/catalog/hooks.yaml')] string $file)
    {
        $data = Yaml::parseFile($file);
        $this->objects = $data['objects'] ?? [];
        uksort($this->objects, static fn ($a, $b) => \strlen($b) <=> \strlen($a)); // the longest first
        $this->actions = $data['actions'] ?? [];
        uksort($this->actions, static fn ($a, $b) => \strlen($b) <=> \strlen($a));
        $this->hooks = $data['hooks'] ?? [];
        $this->coreFiles = array_flip(array_map('strtolower', $data['core_trigger_files'] ?? []));
    }

    /** @return array{ref: string, label: string, domain: ?string, description: string}|null null: not a trigger we can name */
    public function trigger(string $code): ?array
    {
        foreach ($this->objects as $prefix => [$object, $domain]) {
            if ($code !== $prefix && !str_starts_with($code, $prefix.'_')) {
                continue;
            }
            $rest = (string) substr($code, \strlen($prefix) + 1);
            $action = null;
            foreach ($this->actions as $suffix => $label) {
                if ($rest === $suffix || str_ends_with($rest, '_'.$suffix)) {
                    $action = $label;
                    break;
                }
            }
            $label = mb_strtoupper(mb_substr($object, 0, 1)).mb_substr($object, 1).('' === $rest ? '' : ' : '.($action ?? strtolower(str_replace('_', ' ', $rest)))).' (trigger)';

            return ['ref' => 'trigger.'.strtolower($code), 'label' => $label, 'domain' => $domain,
                'description' => sprintf('Le module réagit au trigger Dolibarr %s (déclenché par le cœur), dans son fichier core/triggers.', $code)];
        }

        return null;
    }

    /** A trigger file of the Dolibarr core (in a full copy of Dolibarr): not a module's. */
    public function isCoreTriggerFile(string $path): bool
    {
        return isset($this->coreFiles[strtolower(basename($path))]);
    }

    public function isTrigger(string $code): bool
    {
        return null !== $this->trigger($code);
    }

    /** @return array{ref: string, label: string, domain: ?string, description: string} */
    public function hook(string $method): array
    {
        [$label, $domain] = $this->hooks[$method] ?? $this->hooks[lcfirst($method)] ?? [null, null];

        return ['ref' => 'hook.'.strtolower($method), 'label' => 'Hook '.$method.(null !== $label ? ' : '.$label : ''), 'domain' => $domain,
            'description' => sprintf('Le module implémente la méthode de hook %s() dans class/actions_*.class.php ; les contextes où elle s\'applique sont ceux que déclare son descripteur.', $method)];
    }
}

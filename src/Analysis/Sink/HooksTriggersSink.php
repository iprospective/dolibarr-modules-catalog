<?php

namespace App\Analysis\Sink;

use App\Analysis\AnalysisReport;
use App\Analysis\AnalysisSink;
use App\Analysis\ModuleSubject;
use App\Dolibarr\HookCatalog;
use Doctrine\DBAL\Connection;

/**
 * Stores the hooks and triggers of each module (RM3985): dolibarr_hook / dolibarr_trigger hold each
 * one once (described by config/catalog/hooks.yaml), module_hook / module_trigger link the module to
 * them with the file that shows it. A link no longer found is removed.
 */
final class HooksTriggersSink implements AnalysisSink
{
    /** @var array<string, int> */
    private array $hookIds = [];
    /** @var array<string, int> */
    private array $triggerIds = [];
    private int $modulesWithHooks = 0;
    private int $modulesWithTriggers = 0;

    public function __construct(private readonly Connection $db, private readonly HookCatalog $catalog)
    {
    }

    public function store(ModuleSubject $subject, AnalysisReport $report): void
    {
        $module = (int) $subject->module()->getId();
        $hooks = [];
        foreach ($report->hooks as $method => $h) {
            $hooks[$this->hookId($method)] = ['contexts' => json_encode($h['contexts']), 'evidence' => mb_substr($h['evidence'], 0, 500)];
        }
        $this->sync('module_hook', 'hook_id', $module, $hooks);
        $triggers = [];
        foreach ($report->triggers as $code => $evidence) {
            $triggers[$this->triggerId($code)] = ['evidence' => mb_substr($evidence, 0, 500)];
        }
        $this->sync('module_trigger', 'trigger_id', $module, $triggers);
        $hooks && ++$this->modulesWithHooks;
        $triggers && ++$this->modulesWithTriggers;
    }

    public function finish(): array
    {
        // descriptions follow config/catalog/hooks.yaml
        foreach ($this->db->fetchAllKeyValue('SELECT id, method FROM dolibarr_hook') as $id => $method) {
            $d = $this->catalog->hook($method);
            $this->db->executeStatement('UPDATE dolibarr_hook SET label = ?, domain = ? WHERE id = ? AND (label IS DISTINCT FROM ? OR domain IS DISTINCT FROM ?)', [$d['label'], $d['domain'], $id, $d['label'], $d['domain']]);
        }
        foreach ($this->db->fetchAllKeyValue('SELECT id, code FROM dolibarr_trigger') as $id => $code) {
            $d = $this->catalog->trigger($code) ?? ['object' => null, 'action' => null, 'domain' => null];
            $this->db->executeStatement('UPDATE dolibarr_trigger SET object = ?, action = ?, domain = ? WHERE id = ? AND (object IS DISTINCT FROM ? OR action IS DISTINCT FROM ? OR domain IS DISTINCT FROM ?)', [$d['object'], $d['action'], $d['domain'], $id, $d['object'], $d['action'], $d['domain']]);
        }
        // hooks and triggers no module uses any more
        $this->db->executeStatement('DELETE FROM dolibarr_hook h WHERE NOT EXISTS (SELECT 1 FROM module_hook m WHERE m.hook_id = h.id) AND NOT EXISTS (SELECT 1 FROM feature_hook f WHERE f.hook_id = h.id)');
        $this->db->executeStatement('DELETE FROM dolibarr_trigger t WHERE NOT EXISTS (SELECT 1 FROM module_trigger m WHERE m.trigger_id = t.id) AND NOT EXISTS (SELECT 1 FROM feature_trigger f WHERE f.trigger_id = t.id)');

        return [
            'avec des hooks' => $this->modulesWithHooks,
            'avec des triggers' => $this->modulesWithTriggers,
            'hooks distincts' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM dolibarr_hook'),
            'triggers distincts' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM dolibarr_trigger'),
            'liens module ↔ hook' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM module_hook'),
            'liens module ↔ trigger' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM module_trigger'),
        ];
    }

    /** @param array<int, array<string, string>> $wanted target id => columns */
    private function sync(string $table, string $column, int $module, array $wanted): void
    {
        $existing = $this->db->fetchAllAssociativeIndexed("SELECT $column, id, ".implode(', ', array_keys(reset($wanted) ?: ['evidence' => 1]))." FROM $table WHERE module_id = ?", [$module]);
        foreach ($wanted as $target => $cols) {
            if (!isset($existing[$target])) {
                $this->db->insert($table, ['module_id' => $module, $column => $target] + $cols);
            } elseif (array_diff_assoc($cols, array_intersect_key(array_map('strval', $existing[$target]), $cols))) {
                $this->db->update($table, $cols, ['id' => $existing[$target]['id']]);
            }
        }
        foreach (array_diff_key($existing, $wanted) as $row) {
            $this->db->delete($table, ['id' => $row['id']]);
        }
    }

    private function hookId(string $method): int
    {
        return $this->hookIds[$method] ??= (int) ($this->db->fetchOne('SELECT id FROM dolibarr_hook WHERE method = ?', [$method])
            ?: $this->insert('dolibarr_hook', ['method' => $method] + $this->catalog->hook($method)));
    }

    private function triggerId(string $code): int
    {
        return $this->triggerIds[$code] ??= (int) ($this->db->fetchOne('SELECT id FROM dolibarr_trigger WHERE code = ?', [$code])
            ?: $this->insert('dolibarr_trigger', ['code' => $code] + ($this->catalog->trigger($code) ?? [])));
    }

    private function insert(string $table, array $row): int
    {
        $this->db->insert($table, $row);

        return (int) $this->db->lastInsertId();
    }
}

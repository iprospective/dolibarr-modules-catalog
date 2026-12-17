<?php

namespace App\DataBatch;

use Doctrine\DBAL\Connection;

/**
 * The tables of the catalogue in their "natural" form (RM3968): a row without its id, each foreign
 * key replaced by the natural key of the row it points to, and identified by its own natural key.
 * The same row reads the same in dev and in prod, whatever their ids: what makes a batch portable.
 *
 * Only the catalogue (what the collections and the agents produce). What lives in prod — accounts,
 * settings, reviews, decisions, private figures, API tokens — is never in a batch.
 */
final class RowCodec
{
    /** table => natural key (columns; a foreign key column stands for the key of its target) */
    public const KEYS = [
        'editor' => ['slug'],
        'person' => ['login', 'name_key'],
        'module' => ['module_key'],
        'feature' => ['ref'],
        'core_proposal' => ['repository', 'number'],
        'module_source' => ['module_id', 'type', 'reference'],
        'module_release' => ['module_id', 'version'],
        'module_dependency' => ['module_id', 'type', 'target_key'],
        'coverage' => ['module_id', 'feature_id'],
        'feature_core_link' => ['feature_id', 'item_id'],
        'feature_link' => ['source_id', 'target_id', 'type'],
        'feature_similarity' => ['feature_id', 'similar_id'],
        'module_similarity' => ['module_id', 'similar_id'],
        'module_contribution' => ['person_id', 'module_id'],
        'editor_member' => ['editor_id', 'person_id'],
        'person_email' => ['email'],
        'person_email_month' => ['email_id', 'scope', 'month'],
        'dolibarr_hook' => ['method'],
        'dolibarr_trigger' => ['code'],
        'module_hook' => ['module_id', 'hook_id'],
        'module_trigger' => ['module_id', 'trigger_id'],
        'dolibarr_hook_context' => ['name'],
        'module_hook_context' => ['module_hook_id', 'context_id'],
        'module_impact' => ['module_id', 'kind', 'name'],
        'feature_hook' => ['feature_id', 'hook_id'],
        'feature_trigger' => ['feature_id', 'trigger_id'],
        'devcamp' => ['slug'],
        'devcamp_editor' => ['devcamp_id', 'editor_id'],
        'devcamp_person' => ['devcamp_id', 'person_id'],
        'partner' => ['name'],
        'module_id_range' => ['start_id', 'end_id'],
        // computed in dev from the code and the core (RM4122, RM4123): sent as they are
        'module_core_compat' => ['module_id'],
        'module_code_audit' => ['module_id'],
        // the modules of the core version by version, read in dev from the clone of Dolibarr (RM4204)
        'core_module_version' => ['major', 'module_key'],
        // where the core calls the hooks and triggers, read in dev from the same clone (RM4205)
        'core_call' => ['kind', 'name', 'file', 'function'],
    ];

    /**
     * Columns computed from what lives in prod only (reviews, private figures, decisions of the
     * administrators): never in a batch — app:quality:compute recomputes them in prod after an apply.
     */
    public const PROD_COMPUTED = [
        'module' => ['rating_avg', 'rating_count', 'quality_score', 'lifecycle', 'lifecycle_reason', 'lifecycle_decided', 'replaced_by_id', 'dolibarr_min', 'dolibarr_max', 'dolibarr_max_source'],
        'editor' => ['quality_score', 'scored_modules', 'activity', 'activity_reason', 'activity_decided'],
        'feature' => ['module_count', 'core_count'],
        'person' => ['quality_score', 'scored_modules', 'activity', 'activity_reason', 'activity_decided', 'core_score', 'core_detail', 'owner_id'],
    ];

    /** A value set by an administrator in prod (prefix), kept when a batch brings another one. */
    public const PROD_KEPT = ['module' => ['test_flag' => 'admin:']];

    /** @var array<string, array<string, string>> table => fk column => referenced table */
    private array $fks = [];
    /** @var array<string, list<string>> */
    private array $columns = [];
    /** @var array<string, array<int, mixed>> table => id => natural key */
    private array $keyOfId = [];
    /** @var array<string, array<string, int>> table => natural key (json) => id */
    private array $idByKey = [];

    public function __construct(private readonly Connection $db)
    {
        $sm = $db->createSchemaManager();
        foreach (array_keys(self::KEYS) as $table) {
            $skip = ['id', ...(self::PROD_COMPUTED[$table] ?? [])];
            $this->columns[$table] = array_values(array_filter(array_map(static fn ($c) => $c->getObjectName()->toString(), $sm->listTableColumns($table)), static fn ($c) => !\in_array($c, $skip, true)));
            foreach ($sm->listTableForeignKeys($table) as $fk) {
                $target = $fk->getReferencedTableName()->toString();
                if (isset(self::KEYS[$target]) && \in_array($fk->getReferencingColumnNames()[0]->toString(), $this->columns[$table], true)) {
                    $this->fks[$table][$fk->getReferencingColumnNames()[0]->toString()] = $target;
                }
            }
        }
    }

    /** The tables, parents before children (self references aside). @return list<string> */
    public function order(): array
    {
        $done = [];
        $visit = function (string $t) use (&$visit, &$done): void {
            if (isset($done[$t])) {
                return;
            }
            $done[$t] = false;
            foreach ($this->fks[$t] ?? [] as $target) {
                if ($target !== $t && false !== ($done[$target] ?? null)) {
                    $visit($target);
                }
            }
            $done[$t] = true;
        };
        foreach (array_keys(self::KEYS) as $t) {
            $visit($t);
        }

        return array_keys($done);
    }

    /** @return list<string> */
    public function columns(string $table): array
    {
        return $this->columns[$table];
    }

    /** @return array<string, string> fk column => referenced table */
    public function foreignKeys(string $table): array
    {
        return $this->fks[$table] ?? [];
    }

    /**
     * Every row of a table, natural form, by natural key (json). Tables must be read in order():
     * the keys of the referenced rows are needed.
     *
     * @return array<string, array{id: int, data: array<string, mixed>, hash: string}>
     */
    public function read(string $table): array
    {
        $out = [];
        $this->keyOfId[$table] = [];
        $this->idByKey[$table] = [];
        $self = array_search($table, $this->foreignKeys($table), true);
        $rows = $this->db->fetchAllAssociative('SELECT * FROM '.$this->db->quoteSingleIdentifier($table).' ORDER BY id');
        // a table pointing to itself (feature.canonical_id): the keys of all its rows first
        if (false !== $self) {
            foreach ($rows as $row) {
                $this->keyOfId[$table][$row['id']] = $this->keyOf($table, $row);
            }
        }
        foreach ($rows as $row) {
            $data = $this->naturalData($table, $row);
            $key = $this->keyOf($table, $row);
            $this->keyOfId[$table][$row['id']] = $key;
            $this->idByKey[$table][self::json($key)] = (int) $row['id'];
            $out[self::json($key)] = ['id' => (int) $row['id'], 'data' => $data, 'hash' => sha1(self::json($data))];
        }

        return $out;
    }

    /** The natural key of a row read from the database. */
    public function keyOf(string $table, array $row): array
    {
        $key = [];
        foreach (self::KEYS[$table] as $col) {
            $key[$col] = isset($this->fks[$table][$col]) ? $this->targetKey($this->fks[$table][$col], $row[$col]) : $row[$col];
        }

        return $key;
    }

    private function naturalData(string $table, array $row): array
    {
        $data = [];
        foreach ($this->columns[$table] as $col) {
            $v = $row[$col];
            if (isset($this->fks[$table][$col])) {
                $v = $this->targetKey($this->fks[$table][$col], $v);
            } elseif (\is_string($v) && \strlen($v) > 1 && ('{' === $v[0] || '[' === $v[0]) && null !== ($j = json_decode($v, true))) {
                $v = ['$json' => $j]; // json columns: compared by content, not by spacing
            }
            $data[$col] = $v;
        }

        return $data;
    }

    private function targetKey(string $target, mixed $id): ?array
    {
        if (null === $id) {
            return null;
        }
        if (!\array_key_exists($id, $this->keyOfId[$target] ?? [])) {
            throw new \RuntimeException("Clé introuvable : $target#$id (tables lues dans le désordre ?)");
        }

        return $this->keyOfId[$target][$id];
    }

    /** id of a row of $table by its natural key, in the rows already read; null when absent. */
    public function idOf(string $table, ?array $key): ?int
    {
        if (null === $key) {
            return null;
        }
        return $this->idByKey[$table][self::json($key)] ?? null;
    }

    /** Back to database values: natural keys of the targets → ids, json → text. */
    public function databaseRow(string $table, array $data): array
    {
        $row = [];
        foreach ($data as $col => $v) {
            if (isset($this->fks[$table][$col])) {
                $v = $this->idOf($this->fks[$table][$col], $v);
            } elseif (\is_array($v) && \array_key_exists('$json', $v)) {
                $v = json_encode($v['$json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } elseif (\is_bool($v)) {
                $v = $v ? 'true' : 'false';
            }
            $row[$col] = $v;
        }

        return $row;
    }

    /** Remembers the key of a row just inserted, for the rows that point to it. */
    public function remember(string $table, int $id, array $key): void
    {
        $this->keyOfId[$table][$id] = $key;
        $this->idByKey[$table][self::json($key)] = $id;
    }

    public static function json(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}

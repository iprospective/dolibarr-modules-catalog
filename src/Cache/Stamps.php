<?php

namespace App\Cache;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The dates of last change of each table (RM3950, table cache_stamp). Writes bump them: the ORM through
 * StampListener, the commands that write with SQL through StampCommandSubscriber, a reload of the data
 * with `app:cache:touch`. Reading them is one small query per page.
 */
final class Stamps
{
    /** @var array<string, string>|null */
    private ?array $all = null;

    public function __construct(private readonly Connection $db)
    {
    }

    /** @param list<string> $tables */
    public function bump(array $tables): void
    {
        $tables = array_values(array_unique(array_filter($tables, static fn ($t) => 'cache_stamp' !== $t)));
        if (!$tables) {
            return;
        }
        sort($tables); // same order in every transaction: no deadlock between two writers
        $values = implode(', ', array_fill(0, \count($tables), '(?, 1, LOCALTIMESTAMP(0))'));
        $this->db->executeStatement("INSERT INTO cache_stamp (name, version, updated_at) VALUES $values ON CONFLICT (name) DO UPDATE SET version = cache_stamp.version + 1, updated_at = EXCLUDED.updated_at", $tables);
        $this->all = null;
    }

    /** Every table of the application. */
    public function bumpAll(): void
    {
        $this->bump($this->db->fetchFirstColumn("SELECT tablename FROM pg_tables WHERE schemaname = current_schema() AND tablename NOT IN ('doctrine_migration_versions', 'cache_stamp')"));
    }

    /**
     * A short fingerprint of the stamps of the given tables (changes as soon as one of them is written).
     *
     * @param list<string> $tables
     */
    public function key(array $tables): string
    {
        $this->all ??= $this->db->fetchAllKeyValue("SELECT name, version || '@' || updated_at FROM cache_stamp");
        $parts = array_map(fn ($t) => $t.'='.($this->all[$t] ?? '0'), $tables);

        return substr(hash('xxh128', implode('|', $parts)), 0, 16);
    }

    /** @return array<string, string> table => version@date */
    public function all(): array
    {
        return $this->all ??= $this->db->fetchAllKeyValue("SELECT name, version || '@' || updated_at FROM cache_stamp");
    }

    public function reset(): void
    {
        $this->all = null;
    }
}

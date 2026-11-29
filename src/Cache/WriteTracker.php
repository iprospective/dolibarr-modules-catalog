<?php

namespace App\Cache;

/**
 * The tables written since the last flush (RM3968): fed by WriteTrackingMiddleware with every
 * INSERT / UPDATE / DELETE that touched at least one row (ORM or plain SQL alike), emptied into the
 * stamps of the page cache at the end of a request or command (StampSubscriber).
 */
final class WriteTracker
{
    private const WRITE = '/\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM|TRUNCATE(?:\s+TABLE)?)\s+(?:ONLY\s+)?((?:"?\w+"?\.)?"?\w+"?)/i';

    /** @var array<string, true> */
    private array $tables = [];

    public function record(string $sql, int|string $rows): void
    {
        $sql = ltrim($sql);
        if (str_starts_with(strtoupper(substr($sql, 0, 6)), 'SELECT') || !preg_match_all(self::WRITE, $sql, $m)) {
            return;
        }
        $truncate = (bool) preg_match('/^\s*TRUNCATE\b/i', $sql);
        if (!$truncate && 0 === (int) $rows) {
            return; // a write that changed nothing
        }
        foreach ($m[1] as $table) {
            $table = strtolower(str_replace('"', '', preg_replace('/^.*\./', '', $table)));
            if (!\in_array($table, ['set', 'cache_stamp'], true)) { // "ON CONFLICT DO UPDATE SET", the stamps themselves
                $this->tables[$table] = true;
            }
        }
    }

    /** @return list<string> the tables written, forgotten after */
    public function take(): array
    {
        $tables = array_keys($this->tables);
        $this->tables = [];

        return $tables;
    }
}

<?php

namespace App\DataBatch;

use App\Docs\RawStore;
use Doctrine\DBAL\Connection;

/**
 * Writes a batch (RM3968): the rows of the catalogue added, changed or removed since the previous
 * batch, in natural form. The fingerprint of every row at the last batch is kept (state.json), so a
 * batch holds the differences only, whoever made them (collection, agents, admin, plain SQL).
 *
 * File: RAW_DIR/batches/<n>-<label>.jsonl.gz — a manifest line, then the removals (children first),
 * then the upserts (parents first). Data: never in git.
 */
final class BatchExporter
{
    public function __construct(private readonly Connection $db, private readonly RawStore $raw)
    {
    }

    public function dir(): string
    {
        return $this->raw->root().'/batches';
    }

    /**
     * @param bool $full every row (a complete snapshot, which also removes in prod what is not in it)
     *
     * @return array{file: ?string, manifest: array} file null when nothing changed
     */
    public function export(string $label, bool $full = false): array
    {
        self::atLeast('2G'); // a batch that rewrites a large table (similarities…) needs more than the default
        $state = $this->state();
        $codec = new RowCodec($this->db);
        $order = $codec->order();
        $upserts = $deletes = [];
        $counts = [];
        $next = [];
        foreach ($order as $table) {
            $rows = $codec->read($table);
            $old = $state['tables'][$table] ?? [];
            $c = ['insert' => 0, 'update' => 0, 'delete' => 0];
            foreach ($rows as $key => $row) {
                $next[$table][$key] = $row['hash'];
                if (!$full && ($old[$key] ?? null) === $row['hash']) {
                    continue;
                }
                $upserts[] = ['t' => $table, 'op' => 'u', 'k' => json_decode($key, true), 'd' => $row['data']];
                ++$c[isset($old[$key]) ? 'update' : 'insert'];
            }
            if (!$full) {
                foreach (array_diff_key($old, $rows) as $key => $hash) {
                    $deletes[$table][] = ['t' => $table, 'op' => 'd', 'k' => json_decode($key, true)];
                    ++$c['delete'];
                }
            }
            if (array_sum($c) > 0) {
                $counts[$table] = $c;
            }
        }
        $id = ($state['last'] ?? 0) + 1;
        $manifest = [
            'batch' => $id, 'previous' => $state['last'] ?? null, 'label' => $label, 'full' => $full,
            'created_at' => date(DATE_ATOM), 'counts' => $counts, 'tables' => $order,
        ];
        if (!$counts) {
            return ['file' => null, 'manifest' => $manifest];
        }
        if (!is_dir($this->dir())) {
            mkdir($this->dir(), 0775, true);
        }
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $label) ?: 'lot')), '-');
        $file = sprintf('%s/%04d-%s-%s.jsonl.gz', $this->dir(), $id, date('Ymd-His'), $slug ?: 'lot');
        $gz = gzopen($file.'.tmp', 'wb6');
        gzwrite($gz, RowCodec::json($manifest)."\n");
        foreach (array_reverse($order) as $table) {
            foreach ($deletes[$table] ?? [] as $line) {
                gzwrite($gz, RowCodec::json($line)."\n");
            }
        }
        foreach ($upserts as $line) {
            gzwrite($gz, RowCodec::json($line)."\n");
        }
        gzclose($gz);
        rename($file.'.tmp', $file);
        // the state moves only once the batch is written
        file_put_contents($this->dir().'/state.json.tmp', RowCodec::json(['last' => $id, 'tables' => $next]));
        rename($this->dir().'/state.json.tmp', $this->dir().'/state.json');

        return ['file' => $file, 'manifest' => $manifest];
    }

    private function state(): array
    {
        $f = $this->dir().'/state.json';

        return is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    }

    /** Raises the memory limit to $limit, never lowers one set higher (php -d memory_limit=…, -1). */
    private static function atLeast(string $limit): void
    {
        $bytes = static function (string $v): int {
            $v = trim($v);
            if ('-1' === $v) {
                return PHP_INT_MAX;
            }
            $n = (int) $v;

            return match (strtoupper(substr($v, -1))) { 'G' => $n << 30, 'M' => $n << 20, 'K' => $n << 10, default => $n };
        };
        if ($bytes((string) ini_get('memory_limit')) < $bytes($limit)) {
            ini_set('memory_limit', $limit);
        }
    }
}

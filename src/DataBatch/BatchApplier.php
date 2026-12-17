<?php

namespace App\DataBatch;

use Doctrine\DBAL\Connection;

/**
 * Applies a batch (RM3968), in one transaction: rows found by their natural key, written only when
 * they differ from what is there (applying a batch twice changes nothing). Batches go in order
 * (data_batch remembers them); a full batch (a snapshot) can be applied at any time, and removes
 * the rows of the catalogue it does not hold. The tables that live in prod are never touched.
 */
final class BatchApplier
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array{0: array, 1: \Generator} the manifest, then the lines */
    public static function open(string $file): array
    {
        $gz = gzopen($file, 'rb');
        if (false === $gz) {
            throw new \RuntimeException("Lot illisible : $file");
        }
        $manifest = json_decode((string) gzgets($gz), true);
        if (!\is_array($manifest) || !isset($manifest['batch'])) {
            throw new \RuntimeException("Pas un lot de données : $file");
        }
        $lines = (static function () use ($gz) {
            while (false !== ($l = gzgets($gz))) {
                if ('' !== trim($l)) {
                    yield json_decode($l, true, 512, JSON_THROW_ON_ERROR);
                }
            }
            gzclose($gz);
        })();

        return [$manifest, $lines];
    }

    public function lastApplied(): ?int
    {
        $v = $this->db->fetchOne('SELECT MAX(batch) FROM data_batch');

        return false === $v || null === $v ? null : (int) $v;
    }

    /**
     * @return array<string, array{insert: int, update: int, delete: int, same: int}> per table
     */
    public function apply(string $file, bool $dryRun = false): array
    {
        self::atLeast('1G'); // the CT of prod is small: no more by default, php -d memory_limit=… to raise it
        [$manifest, $lines] = self::open($file);
        $last = $this->lastApplied();
        if (false !== $this->db->fetchOne('SELECT id FROM data_batch WHERE batch = ? AND checksum = ?', [$manifest['batch'], sha1_file($file)])) {
            throw new \RuntimeException(sprintf('Lot %d déjà appliqué.', $manifest['batch']));
        }
        if (!$manifest['full'] && $manifest['previous'] !== $last) {
            throw new \RuntimeException(sprintf('Lot %d hors d\'ordre : il suit le lot %s, la base en est au lot %s.', $manifest['batch'], $manifest['previous'] ?? 'aucun', $last ?? 'aucun'));
        }
        $codec = new RowCodec($this->db);
        // only the tables the batch touches, and those their rows point to (to translate the keys): the CT of
        // prod is small. Of each row, only what the comparison needs: its id, its hash, the columns an
        // administrator may have decided in prod.
        $needed = $manifest['full'] ? array_fill_keys($codec->order(), true) : [];
        $todo = $manifest['full'] ? [] : array_keys(array_filter((array) ($manifest['counts'] ?? []), static fn ($c) => array_sum((array) $c) > 0));
        while (null !== ($t = array_pop($todo))) {
            if (isset($needed[$t]) || !isset(RowCodec::KEYS[$t])) {
                continue;
            }
            $needed[$t] = true;
            array_push($todo, ...array_values($codec->foreignKeys($t)));
        }
        $current = [];
        foreach ($codec->order() as $table) {
            if (!isset($needed[$table])) {
                continue;
            }
            $kept = RowCodec::PROD_KEPT[$table] ?? [];
            $current[$table] = [];
            foreach ($codec->read($table) as $key => $r) {
                $current[$table][$key] = ['id' => $r['id'], 'hash' => $r['hash'], 'data' => array_intersect_key($r['data'], $kept)];
            }
        }
        $stats = [];
        $seen = [];
        $fixSelf = [];
        $this->db->beginTransaction();
        try {
            foreach ($lines as $line) {
                $table = $line['t'];
                if (!isset(RowCodec::KEYS[$table])) {
                    throw new \RuntimeException("Table inconnue dans le lot : $table");
                }
                if (!isset($needed[$table])) {
                    throw new \RuntimeException("Table absente du manifeste du lot : $table");
                }
                $stats[$table] ??= ['insert' => 0, 'update' => 0, 'delete' => 0, 'same' => 0];
                $key = RowCodec::json($line['k']);
                if ('d' === $line['op']) {
                    if (null !== ($id = $codec->idOf($table, $line['k']))) {
                        $this->db->delete($table, ['id' => $id]);
                        ++$stats[$table]['delete'];
                    }
                    continue;
                }
                $seen[$table][$key] = true;
                $existing = $current[$table][$key] ?? null;
                if (null !== $existing && $existing['hash'] === sha1(RowCodec::json($line['d']))) {
                    ++$stats[$table]['same'];
                    continue;
                }
                $row = $codec->databaseRow($table, $line['d']);
                // a reference to a row of the same table not written yet (feature.canonical_id): set after
                foreach ($codec->foreignKeys($table) as $col => $target) {
                    if ($target === $table && null !== $line['d'][$col] && null === $row[$col]) {
                        $fixSelf[] = [$table, $key, $col, $line['d'][$col]];
                    } elseif (null !== $line['d'][$col] && null === $row[$col]) {
                        throw new \RuntimeException(sprintf('%s %s : %s introuvable (%s).', $table, $key, $col, RowCodec::json($line['d'][$col])));
                    }
                }
                if (null !== $existing) {
                    foreach (RowCodec::PROD_KEPT[$table] ?? [] as $col => $prefix) {
                        if (\is_string($existing['data'][$col] ?? null) && str_starts_with($existing['data'][$col], $prefix)) {
                            unset($row[$col]); // decided by an administrator in prod
                        }
                    }
                    $this->db->update($table, $row, ['id' => $existing['id']]);
                    ++$stats[$table]['update'];
                } else {
                    $this->db->insert($table, $row);
                    $id = (int) $this->db->lastInsertId();
                    $codec->remember($table, $id, $line['k']);
                    $current[$table][$key] = ['id' => $id, 'data' => $line['d'], 'hash' => ''];
                    ++$stats[$table]['insert'];
                }
            }
            foreach ($fixSelf as [$table, $key, $col, $targetKey]) {
                $this->db->update($table, [$col => $codec->idOf($table, $targetKey)], ['id' => $current[$table][$key]['id']]);
            }
            // a snapshot removes what it does not hold (children first)
            if ($manifest['full']) {
                foreach (array_reverse($codec->order()) as $table) {
                    foreach (array_diff_key($current[$table], $seen[$table] ?? []) as $row) {
                        $this->db->delete($table, ['id' => $row['id']]);
                        $stats[$table] ??= ['insert' => 0, 'update' => 0, 'delete' => 0, 'same' => 0];
                        ++$stats[$table]['delete'];
                    }
                }
            }
            $this->db->insert('data_batch', [
                'batch' => $manifest['batch'], 'label' => mb_substr((string) $manifest['label'], 0, 255), '"full"' => $manifest['full'] ? 'true' : 'false',
                'created_at' => $manifest['created_at'], 'applied_at' => date('Y-m-d H:i:s'), 'checksum' => sha1_file($file),
                'counts' => RowCodec::json($stats),
            ]);
            $dryRun ? $this->db->rollBack() : $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $stats;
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

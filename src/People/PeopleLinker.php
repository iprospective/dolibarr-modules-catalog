<?php

namespace App\People;

use Doctrine\DBAL\Connection;

/**
 * Which person each account belongs to (RM3976: person.owner_id), from:
 *  1. what GitHub says — a commit name whose commits GitHub ties to an account (person.linked_login);
 *  2. the decisions taken in this database (person_link, latest first): by an administrator (free),
 *     by the person (code published on the account), after a mail without answer — they win over 1,
 *     and « stays apart » (owner_key null) undoes what GitHub says.
 * Chains are followed to their end (an account of an account of a person), cycles ignored. Written
 * only where it changes. Run after a collection, a batch, a decision.
 */
final class PeopleLinker
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array{accounts: int, changed: int} accounts tied to another person, rows changed */
    public function run(): array
    {
        $idByKey = [];
        $rows = $this->db->fetchAllAssociative('SELECT id, login, name_key, linked_login, owner_id FROM person');
        foreach ($rows as $r) {
            $idByKey[self::key($r)] = (int) $r['id'];
        }
        $edge = [];
        foreach ($rows as $r) {
            if (null !== $r['linked_login'] && null !== ($to = $idByKey['login:'.$r['linked_login']] ?? null) && $to !== (int) $r['id']) {
                $edge[(int) $r['id']] = $to;
            }
        }
        foreach ($this->db->fetchAllAssociative('SELECT account_key, owner_key FROM person_link WHERE undone_at IS NULL ORDER BY created_at, id') as $d) {
            if (null === ($from = $idByKey[$d['account_key']] ?? null)) {
                continue;
            }
            $to = null !== $d['owner_key'] ? ($idByKey[$d['owner_key']] ?? null) : null;
            if (null === $to || $to === $from) {
                unset($edge[$from]);
            } else {
                $edge[$from] = $to;
            }
        }
        $changed = 0;
        $accounts = 0;
        $this->db->beginTransaction();
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $owner = null;
            $seen = [$id => true];
            for ($at = $id; isset($edge[$at]) && !isset($seen[$edge[$at]]); $at = $edge[$at]) {
                $seen[$edge[$at]] = true;
                $owner = $edge[$at];
            }
            $accounts += null !== $owner ? 1 : 0;
            $changed += $this->db->executeStatement('UPDATE person SET owner_id = ? WHERE id = ? AND owner_id IS DISTINCT FROM ?::int', [$owner, $id, $owner]);
        }
        $this->db->commit();

        return ['accounts' => $accounts, 'changed' => $changed];
    }

    /** @param array{login: ?string, name_key: string} $r */
    public static function key(array $r): string
    {
        return null !== $r['login'] ? 'login:'.$r['login'] : 'name:'.$r['name_key'];
    }
}

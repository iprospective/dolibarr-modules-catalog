<?php

namespace App\Contributor;

use App\Entity\Person;
use App\Entity\PersonEmailMonth;
use Doctrine\DBAL\Connection;

/**
 * Keeps the addresses that signed commits and their activity month by month, in each scope (a module,
 * the core) — RM4009. Gathered during a collection, written at its end: the scopes read are replaced,
 * the others kept. A scope reached through two repositories with the same history counts once (the
 * larger figure wins).
 */
final class CommitEmails
{
    /** @var array<string, array<string, array<string, int>>> email => scope => month => commits */
    private array $months = [];
    /** @var array<string, Person> email => person */
    private array $people = [];

    public function __construct(private readonly Connection $db)
    {
    }

    /** The person an address is already tied to (to tie an author found under another name). */
    public function personId(array $emails): ?int
    {
        foreach (array_keys($emails) as $email) {
            if (false !== ($id = $this->db->fetchOne('SELECT person_id FROM person_email WHERE email = ?', [$email]))) {
                return (int) $id;
            }
        }

        return null;
    }

    /** @param array<string, array{months: array<string, int>}> $emails what GitHistoryReader read for one author */
    public function add(Person $person, array $emails, string $scope): void
    {
        foreach ($emails as $email => $e) {
            $this->people[$email] = $person;
            foreach ($e['months'] as $month => $n) {
                $this->months[$email][$scope][$month] = max($n, $this->months[$email][$scope][$month] ?? 0);
            }
        }
    }

    /** Writes what was gathered (the people must have their id: after the flush of the entity manager). */
    public function flush(): int
    {
        $written = 0;
        foreach ($this->months as $email => $scopes) {
            $person = $this->people[$email];
            $id = $this->db->fetchOne('SELECT id FROM person_email WHERE email = ?', [$email]);
            if (false === $id) {
                // a noreply address of GitHub names its account: nothing to ask GitHub
                $login = preg_match('/^(?:\d+\+)?([a-z0-9](?:[a-z0-9-]{0,38}))@users\.noreply\.github\.com$/', $email, $m) ? $m[1] : null;
                $this->db->insert('person_email', ['person_id' => $person->getId(), 'email' => $email, 'domain' => (string) substr(strrchr($email, '@') ?: '@', 1), 'commits' => 0,
                    'login' => $login, 'login_checked_at' => null !== $login ? date('Y-m-d') : null]);
                $id = $this->db->lastInsertId();
            } else {
                $this->db->executeStatement('UPDATE person_email SET person_id = ? WHERE id = ? AND person_id <> ?', [$person->getId(), $id, $person->getId()]);
            }
            foreach ($scopes as $scope => $months) {
                $this->db->executeStatement('DELETE FROM person_email_month WHERE email_id = ? AND scope = ?', [$id, $scope]);
                foreach ($months as $month => $n) {
                    $this->db->insert('person_email_month', ['email_id' => $id, 'scope' => mb_substr($scope, 0, 120), 'month' => $month.'-01', 'commits' => $n]);
                    ++$written;
                }
            }
            // its totals: over all the scopes known
            $this->db->executeStatement("UPDATE person_email e SET commits = s.n, first_at = s.f, last_at = (s.l + INTERVAL '1 month' - INTERVAL '1 day')::date
                FROM (SELECT SUM(commits) n, MIN(month) f, MAX(month) l FROM person_email_month WHERE email_id = ?) s WHERE e.id = ?", [$id, $id]);
        }
        $this->months = $this->people = [];

        return $written;
    }

    public const CORE = PersonEmailMonth::CORE;
}

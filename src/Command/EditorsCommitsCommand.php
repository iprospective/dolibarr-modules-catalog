<?php

namespace App\Command;

use App\Editor\EditorAccounts;
use App\Editor\EditorMembers;
use App\Entity\Editor;
use App\Entity\EditorMember;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The commits made for each editor (RM4009), on its modules, on the modules of the others and on the
 * core of Dolibarr — each commit given to the editor it was made for, month by month:
 *  1. the address that signs it is of the editor's domain, or its account is named after the editor
 *     (« atm-greg »): the editor — whoever the person;
 *  2. else the period the person belonged to an editor, as 1 shows it (3 months more each side), or as an
 *     open membership when it is its only one: the editor, when exactly one covers the month;
 *  3. else no editor (the commit counts for the person only).
 * Also keeps the members found on the way (account named after the editor, address of its domain) and
 * the period of each member.
 */
#[AsCommand(name: 'app:editors:commits', description: 'Rattache chaque commit à l\'éditeur pour lequel il a été fait et compte les commits de chaque éditeur (ses modules, ceux des autres, le cœur).')]
final class EditorsCommitsCommand extends Command
{
    private const MARGIN = 3; // months

    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly EditorMembers $members,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('top', null, InputOption::VALUE_REQUIRED, 'Éditeurs montrés', '30');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $editors = [];
        foreach ($this->db->fetchAllAssociative('SELECT id, slug, name, aliases, website, github_owners FROM editor') as $e) {
            $editors[(int) $e['id']] = ['id' => (int) $e['id'], 'slug' => $e['slug'], 'name' => $e['name'], 'aliases' => json_decode((string) $e['aliases'], true) ?: [],
                'website' => $e['website'], 'owners' => json_decode((string) $e['github_owners'], true) ?: []];
        }
        $accounts = new EditorAccounts($editors);
        $moduleEditor = array_map('intval', array_filter($this->db->fetchAllKeyValue('SELECT module_key, editor_id FROM module WHERE editor_id IS NOT NULL')));

        // the people (an account of another person counts for that person) and their logins
        $who = $logins = [];
        foreach ($this->db->fetchAllAssociative('SELECT id, login, owner_id FROM person') as $p) {
            $who[(int) $p['id']] = (int) ($p['owner_id'] ?? $p['id']);
            null !== $p['login'] && $logins[(int) $p['id']] = $p['login'];
        }

        // members named after the editor: « atm-greg », « nicolas-eoxia »
        $named = []; // editor => login => true
        foreach ($logins as $id => $login) {
            if (null !== ($a = $accounts->account($login)) && 'member' === $a[1]) {
                $named[$a[0]][strtolower($login)] = true;
            }
        }

        // 1. what each commit says by itself
        $emails = $this->db->fetchAllAssociativeIndexed('SELECT id, person_id, email, login FROM person_email');
        $direct = []; // email id => editor
        $domainMembers = []; // editor => login => true
        foreach ($emails as $id => $e) {
            $editor = $accounts->email($e['email']);
            if (null === $editor) {
                $login = $e['login'] ?? $logins[(int) $e['person_id']] ?? null;
                $editor = null !== $login ? ($accounts->account($login)[0] ?? null) : null;
            } elseif (null !== ($login = $e['login'] ?? $logins[$who[(int) $e['person_id']]] ?? $logins[(int) $e['person_id']] ?? null)) {
                $domainMembers[$editor][strtolower($login)] = true;
            }
            null !== $editor && $direct[$id] = $editor;
        }
        $rows = $this->db->fetchAllAssociative('SELECT email_id, scope, month, commits FROM person_email_month');
        // 2. the periods: person => editor => [first month, last month]
        $periods = [];
        foreach ($rows as $r) {
            if (null !== ($editor = $direct[$r['email_id']] ?? null)) {
                $person = $who[(int) $emails[$r['email_id']]['person_id']];
                $p = $periods[$person][$editor] ?? [$r['month'], $r['month']];
                $periods[$person][$editor] = [min($p[0], $r['month']), max($p[1], $r['month'])];
            }
        }
        // open memberships (found otherwise: publishes its modules, member of its organisation)
        $open = [];
        foreach ($this->db->fetchAllAssociative('SELECT m.editor_id, m.person_id FROM editor_member m') as $m) {
            $open[$who[(int) $m['person_id']] ?? (int) $m['person_id']][(int) $m['editor_id']] = true;
        }

        // 3. each month of each address
        $stats = [];
        $since = (new \DateTimeImmutable('first day of this month'))->modify('-3 years')->format('Y-m-d');
        $given = ['direct' => 0, 'period' => 0, 'none' => 0];
        foreach ($rows as $r) {
            $person = $who[(int) $emails[$r['email_id']]['person_id']];
            $editor = $direct[$r['email_id']] ?? null;
            if (null !== $editor) {
                $given['direct'] += $r['commits'];
            } else {
                $covering = [];
                foreach ($periods[$person] ?? [] as $ed => [$first, $last]) {
                    if ($r['month'] >= self::shift($first, -self::MARGIN) && $r['month'] <= self::shift($last, self::MARGIN)) {
                        $covering[$ed] = true;
                    }
                }
                if ([] === $covering && 1 === \count($open[$person] ?? []) && !isset($periods[$person])) {
                    $covering = $open[$person];
                }
                if (1 === \count($covering)) {
                    $editor = array_key_first($covering);
                    $given['period'] += $r['commits'];
                } else {
                    $given['none'] += $r['commits'];
                    continue;
                }
            }
            $scope = self::scope($r['scope'], $moduleEditor[$r['scope']] ?? null, $editor);
            $stats[$editor][$scope]['all'] = ($stats[$editor][$scope]['all'] ?? 0) + $r['commits'];
            $stats[$editor][$scope]['y3'] = ($stats[$editor][$scope]['y3'] ?? 0) + ($r['month'] >= $since ? $r['commits'] : 0);
        }

        // the members found, and the period of each member
        foreach ($editors as $id => $e) {
            $editor = $this->em->getReference(Editor::class, $id);
            $this->members->sync($editor, EditorMember::NAME, array_keys($named[$id] ?? []));
            $this->members->sync($editor, EditorMember::EMAIL, array_keys(array_diff_key($domainMembers[$id] ?? [], $named[$id] ?? [])));
        }
        $this->em->flush();
        $this->em->clear();
        foreach ($this->db->fetchAllAssociative('SELECT id, editor_id, person_id, since, until FROM editor_member') as $m) {
            $p = $periods[$who[(int) $m['person_id']] ?? (int) $m['person_id']][(int) $m['editor_id']] ?? null;
            $since_ = null !== $p ? $p[0] : null;
            $until = null !== $p ? (new \DateTimeImmutable($p[1]))->modify('last day of this month')->format('Y-m-d') : null;
            if ($m['since'] !== $since_ || $m['until'] !== $until) {
                $this->db->update('editor_member', ['since' => $since_, 'until' => $until], ['id' => $m['id']]);
            }
        }
        foreach ($editors as $id => $e) {
            $json = isset($stats[$id]) ? json_encode($stats[$id]) : null;
            $this->db->executeStatement('UPDATE editor SET commit_stats = ? WHERE id = ? AND commit_stats::text IS DISTINCT FROM ?::json::text', [$json, $id, $json]);
        }

        $io->definitionList(
            ['Commits rattachés par l\'adresse ou le compte' => $given['direct']],
            ['… par la période d\'appartenance' => $given['period']],
            ['… à aucun éditeur' => $given['none']],
            ['Membres : compte au nom de l\'éditeur' => array_sum(array_map('count', $named))],
            ['Membres : adresse de l\'éditeur' => array_sum(array_map('count', $domainMembers))],
        );
        uasort($stats, static fn ($a, $b) => (($b['core']['y3'] ?? 0) + ($b['others']['y3'] ?? 0)) <=> (($a['core']['y3'] ?? 0) + ($a['others']['y3'] ?? 0)));
        $table = [];
        foreach (\array_slice($stats, 0, (int) $input->getOption('top'), true) as $id => $s) {
            $table[] = [$editors[$id]['name'], ...array_map(static fn ($k) => ($s[$k]['y3'] ?? 0).' / '.($s[$k]['all'] ?? 0), ['core', 'others', 'own'])];
        }
        $io->table(['Éditeur', 'Cœur (3 ans / total)', 'Autres modules', 'Ses modules'], $table);

        return Command::SUCCESS;
    }

    /** core, own (a module of the editor), others (a module of another editor, or of none) */
    private static function scope(string $scope, ?int $moduleEditor, int $editor): string
    {
        return match (true) {
            \App\Entity\PersonEmailMonth::CORE === $scope => 'core',
            $moduleEditor === $editor => 'own',
            default => 'others',
        };
    }

    private static function shift(string $month, int $months): string
    {
        return (new \DateTimeImmutable($month))->modify(sprintf('%+d months', $months))->format('Y-m-d');
    }
}

<?php

namespace App\Command;

use App\Editor\EditorAccounts;
use App\Entity\Editor;
use App\Entity\EditorMember;
use App\Entity\Person;
use App\Entity\PersonLink;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The accounts that carry the name of an editor (RM4152) — « pscoffoni-opendsi », « ATM john »,
 * « John BOTELLA (ATM) », « Pichinov-Jose » — in their login or their name. For each:
 *  - the editor: a member link to suggest when its person is not one yet (an administrator's refusal
 *    stands);
 *  - the person behind, by what is left once the name of the editor is taken out: another account of the
 *    same login (« pscoffoni »), a person whose name it is (initial and last name, or the whole name:
 *    « Philippe Scoffoni »), or — a first name alone — the only member of that editor with that first name.
 * Suggests by default; --apply writes the member links of the logins written « editor-person » or
 * « person-editor » (origin « account » ; a name shown stays a suggestion), --apply-links ties the people
 * found for sure (as an administrator's decision, noted). Run again after each collection: what is already
 * done is not suggested again.
 */
#[AsCommand(name: 'app:people:company-accounts', description: 'Comptes au nom d\'une société : membres d\'éditeur et même personne à rattacher (suggestions, --apply).')]
final class CompanyAccountsCommand extends Command
{
    public function __construct(private readonly Connection $db, private readonly EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Enregistrer les liens de membre suggérés')
            ->addOption('apply-links', null, InputOption::VALUE_NONE, 'Rattacher les personnes retrouvées avec certitude (même login, même nom)')
            ->addOption('json', null, InputOption::VALUE_REQUIRED, 'Écrire les suggestions dans ce fichier JSON');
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

        // the people (accounts gathered under their owner), their logins, their names, their editors
        $people = $this->db->fetchAllAssociative('SELECT id, login, name, name_key, COALESCE(owner_id, id) AS owner FROM person');
        $byLogin = $byName = $firstNames = [];
        $memberOf = []; // owner => editor => true
        foreach ($this->db->fetchAllAssociative('SELECT m.editor_id, COALESCE(p.owner_id, p.id) AS owner FROM editor_member m JOIN person p ON p.id = m.person_id') as $r) {
            $memberOf[(int) $r['owner']][(int) $r['editor_id']] = true;
        }
        $refused = [];
        foreach ($this->db->fetchAllAssociative('SELECT editor_slug, login FROM editor_member_decision WHERE member = false') as $r) {
            $refused[$r['editor_slug']][strtolower((string) $r['login'])] = true;
        }
        foreach ($people as $p) {
            $owner = (int) $p['owner'];
            null !== $p['login'] && $byLogin[strtolower((string) $p['login'])][$owner] = true;
            $words = self::words((string) $p['name']);
            if (\count($words) >= 2) {
                [$first, $last] = [$words[0], end($words)];
                foreach ([implode('', $words), $first[0].$last, $last.$first, $first.$last, $first.'.'.$last] as $k) {
                    $byName[$k][$owner] = true;
                }
                // a first name as it is written in a real name (« Cedric GROSS »): not an acronym (« ATM john »),
                // nor a login copied as a name (« atm-greg »)
                $written = (string) strtok(trim(preg_replace('/\(.*?\)/', '', (string) $p['name']) ?? ''), " \t-_.");
                if (preg_match('/\pL\s+\pL/u', (string) $p['name']) && !(ctype_upper($written) && \strlen($written) <= 5)) {
                    $firstNames[$first][$owner] = true;
                }
            }
        }

        $suggest = [];
        $seen = [];
        foreach ($people as $p) {
            $owner = (int) $p['owner'];
            foreach (array_filter([$p['login'], $p['name']]) as $text) {
                $split = $accounts->split((string) $text);
                if (null === $split || isset($seen[$owner.':'.$split['editor']])) {
                    continue;
                }
                $seen[$owner.':'.$split['editor']] = true;
                $editor = $editors[$split['editor']];
                // the editor's own account (nothing left once its name is out): no member to add — its
                // accounts are known otherwise (GitHub owners); an editor named like a first name several
                // people bear (« Cedric »): « Cedric GROSS » is not one of its members
                // an account of a service (« Serveur ATM », « atm-server », « Support Open-DSI »): no person
                $service = static fn ($t) => (bool) preg_match('/^(serveur|server|srv\d*|support|bot|admin|ci|test|tests|deploy|build|noreply|contact|info|demo)$/', $t);
                if ([] === $split['rest'] || [] === array_filter($split['rest'], static fn ($t) => !$service($t))
                    // a first name several people bear (« Cedric »): not the name of an editor in theirs
                    || \count($firstNames[$split['word']] ?? []) >= 2) {
                    continue;
                }
                $row = ['account' => (string) ($p['login'] ?? $p['name']), 'text' => (string) $text, 'person' => $owner, 'editor' => $editor['name'], 'editor_id' => $editor['id'],
                    'member' => isset($memberOf[$owner][$editor['id']]) ? 'déjà' : (isset($refused[$editor['slug']][strtolower((string) $p['login'])]) ? 'refusé' : 'à ajouter'),
                    'same' => null, 'how' => null, 'sure' => false,
                    // written for sure: an account written as a login, « editor-person » or « person-editor »
                    // (the name of a commit author may be one), not a name with spaces
                    'sure_member' => !preg_match('/\s/', (string) $text) && (bool) preg_match('/^'.preg_quote($split['word'], '/').'[-_.]|[-_.]'.preg_quote($split['word'], '/').'$/i', str_replace(['consulting', 'services'], '', strtolower((string) $text)))];
                // the person behind: what is left of the name, once the editor is taken out
                $rest = $split['rest'];
                if ([] !== $rest) {
                    $stem = implode('', $rest);
                    $candidates = [];
                    if (\strlen($stem) >= 4 && isset($byLogin[$stem])) {
                        [$candidates, $how, $sure] = [$byLogin[$stem], 'même login « '.$stem.' »', true];
                    } elseif (\strlen($stem) >= 6 && isset($byName[$stem])) {
                        [$candidates, $how, $sure] = [$byName[$stem], 'même nom', true];
                    } elseif (1 === \count($rest) && \strlen($rest[0]) >= 3 && isset($firstNames[$rest[0]])) {
                        // a first name alone: only among the members of that editor
                        $candidates = array_filter($firstNames[$rest[0]], static fn ($_, $o) => isset($memberOf[$o][$editor['id']]), ARRAY_FILTER_USE_BOTH);
                        [$how, $sure] = ['prénom « '.$rest[0].' », seul membre de '.$editor['name'].' à le porter', false];
                    }
                    unset($candidates[$owner]);
                    if (1 === \count($candidates)) {
                        $row['same'] = (int) array_key_first($candidates);
                        [$row['how'], $row['sure']] = [$how ?? null, $sure ?? false];
                    }
                }
                if ('à ajouter' === $row['member'] || null !== $row['same']) {
                    $suggest[] = $row;
                }
            }
        }

        $label = [];
        foreach ($people as $p) {
            $label[(int) $p['id']] = (string) ($p['login'] ?? $p['name']);
        }
        $io->table(['Compte', 'Éditeur', 'Membre', 'Même personne que', 'Pourquoi'], array_map(static fn ($r) => [
            $r['text'], $r['editor'], $r['member'].('à ajouter' === $r['member'] ? ($r['sure_member'] ? ' (sûr)' : ' (à vérifier)') : ''), null !== $r['same'] ? $label[$r['same']] ?? '#'.$r['same'] : '', null !== $r['same'] ? $r['how'].($r['sure'] ? '' : ' (à vérifier)') : '',
        ], $suggest));
        if (null !== ($file = $input->getOption('json'))) {
            file_put_contents((string) $file, json_encode($suggest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        $members = $links = 0;
        if ($input->getOption('apply')) {
            foreach ($suggest as $r) {
                if ('à ajouter' === $r['member'] && $r['sure_member']) {
                    $this->em->persist(new EditorMember($this->em->getReference(Editor::class, $r['editor_id']), $this->em->getReference(Person::class, $r['person']), EditorMember::ACCOUNT));
                    ++$members;
                }
            }
        }
        if ($input->getOption('apply-links')) {
            foreach ($suggest as $r) {
                if (null === $r['same'] || !$r['sure']) {
                    continue;
                }
                // the account found joins the person whose account carries the editor's name
                $from = $this->em->find(Person::class, $r['same']);
                $to = $this->em->find(Person::class, $r['person']);
                if (null !== $from && null !== $to) {
                    $this->em->persist(new PersonLink($from->getAccountKey(), $to->getAccountKey(), PersonLink::ADMIN, null, sprintf('même personne : %s (compte au nom de %s)', $r['how'], $r['editor'])));
                    ++$links;
                }
            }
        }
        $this->em->flush();
        $io->success(sprintf('%d suggestion(s) : %d lien(s) de membre, %d même(s) personne(s)%s.', \count($suggest),
            \count(array_filter($suggest, static fn ($r) => 'à ajouter' === $r['member'])), \count(array_filter($suggest, static fn ($r) => null !== $r['same'])),
            $members || $links ? sprintf(' — enregistrés : %d lien(s) de membre, %d rattachement(s) (appliqués au prochain app:quality:compute)', $members, $links) : ''));

        return Command::SUCCESS;
    }

    /** @return list<string> the words of a name, lower case, without accents nor what is between brackets */
    private static function words(string $name): array
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower(preg_replace('/\(.*?\)/', '', $name) ?? $name));

        return preg_split('/[^a-z0-9]+/', false !== $ascii ? $ascii : '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}

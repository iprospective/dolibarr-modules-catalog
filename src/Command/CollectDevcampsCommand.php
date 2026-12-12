<?php

namespace App\Command;

use App\Community\DevcampParser;
use App\Editor\EditorNames;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The DevCamps of Dolibarr and who was there (RM4007), read from their pages on the wiki and their
 * registration pages on dolibarr.org (found in its sitemap and on its home page; the companies of the validated attendees,
 * their date): the people registered are tied to the contributors of the catalogue (same name, in any order, when only one
 * matches), the companies to the editors (same name or alias); an editor whose member came was there
 * too. Since the wiki no longer names them, the attendees of the registration pages are found by the beginning of
 * their e-mail the page shows (« jon…@atm… », RM4151): the known contributor — among the members of the editor
 * registered, else among all — whose commit address begins the same, when only one does. Only these ties are kept:
 * never a name alone, an address, even cut, nor anything else of a registration.
 */
#[AsCommand(name: 'app:collect:devcamps', description: 'DevCamps de Dolibarr (wiki) : éditeurs et contributeurs présents.')]
final class CollectDevcampsCommand extends Command
{
    private const API = 'https://wiki.dolibarr.org/api.php';

    public function __construct(private readonly HttpClientInterface $http, private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $titles = [];
        foreach ($this->get(['action' => 'query', 'list' => 'categorymembers', 'cmtitle' => 'Category:DevCamps', 'cmlimit' => 200])['query']['categorymembers'] ?? [] as $p) {
            $titles[] = $p['title'];
        }
        foreach (['DevCamp', 'Devcamp'] as $prefix) {
            foreach ($this->get(['action' => 'query', 'list' => 'allpages', 'apprefix' => $prefix, 'aplimit' => 200])['query']['allpages'] ?? [] as $p) {
                $titles[] = $p['title'];
            }
        }
        // one DevCamp may have several pages (French, English): their registrations add up
        $camps = [];
        foreach (array_unique($titles) as $title) {
            if (null === $t = DevcampParser::title($title)) {
                continue;
            }
            $raw = $this->raw($title);
            if (null === $raw) {
                $io->warning('Page illisible sur le wiki : '.$title);
                continue;
            }
            $a = DevcampParser::attendees($raw);
            $camps[$t['slug']] ??= $t + ['wiki' => $title, 'page' => null, 'people' => [], 'companies' => [], 'starts' => null, 'cancelled' => false];
            $camps[$t['slug']]['starts'] ??= DevcampParser::startsOn($raw, $t['year'])?->format('Y-m-d');
            $camps[$t['slug']]['cancelled'] = $camps[$t['slug']]['cancelled'] || DevcampParser::cancelled($raw);
            $camps[$t['slug']]['people'] = array_merge($camps[$t['slug']]['people'], $a['people']);
            $camps[$t['slug']]['companies'] = array_merge($camps[$t['slug']]['companies'], $a['companies']);
            if (str_contains($title, 'Organization') || \count($a['people']) > 0) {
                $camps[$t['slug']]['wiki'] = $title;
            }
        }

        // the registration pages of dolibarr.org: validated attendees (companies), dates, DevCamps the wiki misses
        $sitemap = $this->http->request('GET', 'https://www.dolibarr.org/sitemap.xml', ['headers' => ['User-Agent' => 'doli-modules-catalog']])->getContent(false);
        preg_match_all('#<loc>(https://www\.dolibarr\.org/(?:dolibarr-devcamp|international-devcamp)-[a-z0-9_-]+\.php)</loc>#i', $sitemap, $pages);
        $urls = $pages[1];
        // the latest one is announced on the home page before it reaches the sitemap
        $home = $this->http->request('GET', 'https://www.dolibarr.org/', ['headers' => ['User-Agent' => 'doli-modules-catalog']])->getContent(false);
        if (preg_match_all('#href="(?:https://www\.dolibarr\.org/)?((?:dolibarr-devcamp|international-devcamp)-[a-z0-9_-]+\.php)"#i', $home, $links)) {
            foreach ($links[1] as $l) {
                $urls[] = 'https://www.dolibarr.org/'.$l;
            }
        }
        foreach (array_unique($urls) as $url) {
            usleep(500_000);
            $r = $this->http->request('GET', $url, ['headers' => ['User-Agent' => 'doli-modules-catalog']]);
            $html = 200 === $r->getStatusCode() ? $r->getContent() : '';
            if (!preg_match('#<title>([^<]+)#i', $html, $m) || null === $t = DevcampParser::title($m[1])) {
                continue;
            }
            $e = DevcampParser::eventPage($html, $t['year']);
            $camps[$t['slug']] ??= $t + ['wiki' => null, 'page' => null, 'people' => [], 'companies' => [], 'starts' => null, 'cancelled' => false];
            $camps[$t['slug']]['page'] = $url;
            $camps[$t['slug']]['starts'] = $e['starts']?->format('Y-m-d') ?? $camps[$t['slug']]['starts'];
            $camps[$t['slug']]['companies'] = array_merge($camps[$t['slug']]['companies'], $e['companies']);
            $camps[$t['slug']]['attendees'] = array_merge($camps[$t['slug']]['attendees'] ?? [], $e['attendees']);
        }

        [$people, $editors, $members] = $this->indexes();
        [$addresses, $staff] = $this->addresses();
        $rows = [];
        $unknown = [];
        foreach ($camps as $slug => $c) {
            $id = $this->db->fetchOne('SELECT id FROM devcamp WHERE slug = ?', [$slug]);
            if (false === $id) {
                $this->db->insert('devcamp', ['slug' => $slug, 'name' => $c['name'], 'city' => $c['city'], 'year' => $c['year']]);
                $id = $this->db->lastInsertId();
            }
            $this->db->update('devcamp', ['name' => $c['name'], 'wiki_title' => $c['wiki'], 'page_url' => $c['page'], 'starts_on' => $c['starts'], 'cancelled' => $c['cancelled'] ? 'true' : 'false'], ['id' => $id]);
            $p = $e = [];
            if ($c['cancelled']) {
                $c['people'] = $c['companies'] = []; // nobody was there
            }
            foreach (array_unique($c['people']) as $name) {
                $person = $people[DevcampParser::nameKey($name)] ?? null;
                if (null === $person) {
                    $unknown[$name] = true;
                    continue;
                }
                $p[$person] = true;
                foreach ($members[$person] ?? [] as $editor) {
                    $e[$editor] = true; // its editor came through it
                }
            }
            foreach (array_unique($c['companies']) as $company) {
                if (null !== $editor = $this->editor($company, $editors)) {
                    $e[$editor] = true;
                } elseif (null !== $person = $people[DevcampParser::nameKey($company)] ?? null) {
                    $p[$person] = true; // an attendee on their own: « Company: Charlene BENKE »
                    foreach ($members[$person] ?? [] as $editor) {
                        $e[$editor] = true;
                    }
                }
            }
            // the attendees of the registration page, by the beginning of their e-mail (RM4151)
            $byAddress = 0;
            foreach ($c['cancelled'] ? [] : ($c['attendees'] ?? []) as $a) {
                $person = $this->byAddress($a, $this->editor($a['company'], $editors), $addresses, $staff);
                if (null !== $person && !isset($p[$person])) {
                    $p[$person] = true;
                    ++$byAddress;
                    foreach ($members[$person] ?? [] as $editor) {
                        $e[$editor] = true;
                    }
                }
            }
            $this->sync('devcamp_person', 'person_id', (int) $id, array_keys($p));
            $this->sync('devcamp_editor', 'editor_id', (int) $id, array_keys($e));
            $rows[] = [$c['name'].($c['cancelled'] ? ' (annulé)' : ''), $c['starts'] ?? '—', null !== $c['page'] ? 'oui' : '', \count(array_unique($c['people'])), \count($c['attendees'] ?? []), \count($p), $byAddress, \count($e)];
        }
        // DevCamps no longer found under this name (a title read better since)
        if ($camps) {
            $this->db->executeStatement('DELETE FROM devcamp WHERE slug NOT IN (?)', [array_keys($camps)], [\Doctrine\DBAL\ArrayParameterType::STRING]);
        }
        usort($rows, static fn ($a, $b) => strcmp($a[0], $b[0]));
        $io->table(['DevCamp', 'début', 'page', 'inscrits nommés', 'inscrits validés', 'contributeurs reconnus', 'dont par l\'adresse', 'éditeurs'], $rows);
        if ($output->isVerbose() && $unknown) {
            $io->writeln('Non rapprochés (pas de contributeur connu de ce nom) : '.implode(', ', array_keys($unknown)));
        }

        return Command::SUCCESS;
    }

    /** @return array{array<string, int>, array<string, int>, array<int, list<int>>} name key => person, editor key => editor, person => its editors */
    private function indexes(): array
    {
        $people = $seen = [];
        // every account (its name may be on an account tied to a person: « Laurent Destailleur » → eldy)
        foreach ($this->db->fetchAllAssociative('SELECT COALESCE(owner_id, id) AS id, name FROM person') as $r) {
            $k = DevcampParser::nameKey(preg_replace('/\(.*?\)/', '', (string) $r['name']));
            if (substr_count($k, ' ') < 1) {
                continue; // a single word (a login): too weak to tie a name to
            }
            $id = (int) $r['id'];
            isset($seen[$k]) && $seen[$k] !== $id ? $people[$k] = null : $people[$k] = $id;
            $seen[$k] = $id;
        }
        $editors = $seen = [];
        foreach ($this->db->fetchAllAssociative('SELECT id, name, aliases FROM editor') as $r) {
            foreach ([$r['name'], ...(json_decode((string) $r['aliases'], true) ?: [])] as $n) {
                if (null !== $k = EditorNames::key($n)) {
                    isset($seen[$k]) && $seen[$k] !== $r['id'] ? $editors[$k] = null : $editors[$k] = (int) $r['id'];
                    $seen[$k] = $r['id'];
                }
            }
        }
        $members = [];
        foreach ($this->db->fetchAllAssociative('SELECT person_id, editor_id FROM editor_member') as $r) {
            $members[(int) $r['person_id']][] = (int) $r['editor_id'];
        }

        return [array_filter($people), array_filter($editors), $members];
    }

    /**
     * The commit addresses known, by person (the person they belong to, accounts gathered), and the
     * people of each editor (RM4151): in memory for the time of the collection.
     *
     * @return array{list<array{0: string, 1: string, 2: int}>, array<int, array<int, true>>} [local part, domain, person], editor => people
     */
    private function addresses(): array
    {
        $addresses = [];
        foreach ($this->db->fetchAllAssociative('SELECT e.email, COALESCE(p.owner_id, p.id) AS person FROM person_email e JOIN person p ON p.id = e.person_id') as $r) {
            $at = strrpos((string) $r['email'], '@');
            if (false !== $at && !str_contains((string) $r['email'], 'noreply')) {
                $addresses[] = [mb_strtolower(substr((string) $r['email'], 0, $at)), mb_strtolower(substr((string) $r['email'], $at + 1)), (int) $r['person']];
            }
        }
        $staff = [];
        foreach ($this->db->fetchAllAssociative('SELECT m.editor_id, COALESCE(p.owner_id, p.id) AS person FROM editor_member m JOIN person p ON p.id = m.person_id') as $r) {
            $staff[(int) $r['editor_id']][(int) $r['person']] = true;
        }

        return [$addresses, $staff];
    }

    /**
     * The known contributor an attendee is (RM4151): one whose commit address begins as the cut one of
     * the registration — among the people of the editor registered first, else among all; null unless
     * exactly one person matches.
     *
     * @param array{local: string, domain: string, company: string}      $a
     * @param list<array{0: string, 1: string, 2: int}>                   $addresses
     * @param array<int, array<int, true>>                                $staff
     */
    private function byAddress(array $a, ?int $editor, array $addresses, array $staff): ?int
    {
        $matching = [];
        foreach ($addresses as [$local, $domain, $person]) {
            if (str_starts_with($local, $a['local']) && str_starts_with($domain, $a['domain'])) {
                $matching[$person] = true;
            }
        }
        if (null !== $editor && [] !== ($inEditor = array_intersect_key($matching, $staff[$editor] ?? []))) {
            $matching = $inEditor;
        }

        return 1 === \count($matching) ? (int) array_key_first($matching) : null;
    }

    /** @param array<string, int> $editors */
    private function editor(string $company, array $editors): ?int
    {
        $key = EditorNames::key(preg_replace('/\s+-\s+.*$/', '', $company));
        if (null === $key || \strlen($key) < 3) {
            return null;
        }
        if (isset($editors[$key])) {
            return $editors[$key];
        }
        // « ATM » for « ATM Consulting »: the only editor whose name starts with it
        $found = array_unique(array_values(array_filter($editors, static fn ($id, $k) => str_starts_with($k, $key), ARRAY_FILTER_USE_BOTH)));

        return 1 === \count($found) ? reset($found) : null;
    }

    /** @param list<int> $ids */
    private function sync(string $table, string $column, int $devcamp, array $ids): void
    {
        $existing = array_map('intval', $this->db->fetchFirstColumn("SELECT $column FROM $table WHERE devcamp_id = ?", [$devcamp]));
        foreach (array_diff($ids, $existing) as $id) {
            $this->db->insert($table, ['devcamp_id' => $devcamp, $column => $id]);
        }
        foreach (array_diff($existing, $ids) as $id) {
            $this->db->delete($table, ['devcamp_id' => $devcamp, $column => $id]);
        }
    }

    /** The wikitext of a page: a few tries, the wiki refuses requests too close together. */
    private function raw(string $title): ?string
    {
        for ($try = 1; $try <= 3; ++$try) {
            usleep(500_000 * $try);
            $r = $this->http->request('GET', 'https://wiki.dolibarr.org/index.php', ['query' => ['title' => str_replace(' ', '_', $title), 'action' => 'raw'], 'headers' => ['User-Agent' => 'doli-modules-catalog']]);
            if (200 === $r->getStatusCode()) {
                return $r->getContent();
            }
        }

        return null;
    }

    private function get(array $query): array
    {
        return $this->http->request('GET', self::API, ['query' => $query + ['format' => 'json'], 'headers' => ['User-Agent' => 'doli-modules-catalog']])->toArray(false);
    }
}

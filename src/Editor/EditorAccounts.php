<?php

namespace App\Editor;

/**
 * Which editor an account or an address belongs to (RM4009), by its name only:
 *  - an account named after the editor (« ATM-Consulting », « atm-consulting-archives ») is the editor's
 *    own account; named after the editor and a person (« atm-greg », « nicolas-eoxia », « evarisk-theo »)
 *    it is the account of one of its members;
 *  - an address of the domain of the editor's website signs commits made for the editor; the domains of
 *    public mailboxes say nothing.
 * The names used are the distinctive words of the editor's name, aliases and website: a word shared by
 * several editors, or a common word (consulting, solutions…), is not used.
 */
final class EditorAccounts
{
    /** words that say nothing about one editor */
    private const COMMON = ['consulting', 'consultants', 'conseil', 'solutions', 'solution', 'informatique', 'web', 'digital', 'dev', 'developpement', 'development',
        'soft', 'software', 'group', 'groupe', 'systems', 'system', 'it', 'tech', 'technologies', 'technology', 'data', 'net', 'online', 'france', 'french', 'modules',
        'module', 'dolibarr', 'doli', 'extended', 'model', 'models', 'mail', 'templates', 'template', 'by', 'de', 'du', 'la', 'le', 'les', 'and', 'for', 'open', 'opensource',
        'erp', 'crm', 'pro', 'plus', 'app', 'apps', 'studio', 'lab', 'labs', 'cloud', 'services', 'service', 'agency', 'agence', 'creation', 'creations', 'networks',
        'network', 'business', 'management', 'gestion', 'innovation', 'partner', 'partners', 'team', 'com', 'www', 'my', 'easy', 'smart', 'global', 'international', 'sas',
        'sarl', 'ltd', 'inc', 'gmbh', 'srl', 'sl', 'spa', 'bv', 'company', 'societe', 'office', 'store', 'shop', 'compta', 'expert', 'experts',
        'soluciones', 'solucion', 'soluzioni', 'loesungen', 'losungen', 'computacionales', 'informatica', 'informatik', 'sistemas', 'sistemi', 'servicios', 'servizi'];

    /** what may follow the editor's name in one of its own accounts */
    private const ORG_SUFFIXES = ['archives', 'archive', 'dev', 'devs', 'modules', 'module', 'dolibarr', 'team', 'lab', 'labs', 'git', 'github', 'gitlab', 'official', 'org',
        'oss', 'opensource', 'extensions', 'extension', 'plugins', 'apps', 'tools', 'public', 'private', 'old', 'legacy', 'sas', 'sarl', 'fr', 'france', 'consulting', 'services',
        'solutions', 'informatique', 'software', 'group', 'groupe', 'tech', 'it', 'erp'];

    /** mailboxes anyone can have: their domain says nothing about an employer */
    private const PUBLIC_MAIL = '/^(g(oogle)?mail|hotmail|outlook|live|msn|yahoo|ymail|aol|icloud|me|mac|gmx|web|t-online|free|orange|wanadoo|laposte|sfr|neuf|bbox|numericable|club-internet|aliceadsl|proton(mail)?|pm|tutanota|mail|email|yandex|qq|163|126|libero|virgilio|tiscali|hotmail|seznam|wp|o2|interia|rediffmail|zoho|fastmail|hey|posteo|mailbox|users\.noreply\.github|noreply|example|localhost)\./i';

    /** @var array<string, int> distinctive word => editor id */
    private array $words = [];
    /** @var array<string, int> domain => editor id */
    private array $domains = [];

    /**
     * @param iterable<array{id: int, name: string, aliases: list<string>, website: ?string, owners?: list<string>}> $editors
     */
    public function __construct(iterable $editors)
    {
        $byWord = $byDomain = $exact = [];
        foreach ($editors as $e) {
            $words = [];
            $domain = self::domain(EditorNames::host($e['website'] ?? null));
            $confirm = []; // what confirms a short word: the website, the editor's own accounts
            null !== $domain && $confirm[] = (string) strtok($domain, '.');
            foreach ($e['owners'] ?? [] as $o) {
                $confirm[] = strtolower((string) $o);
            }
            foreach ([$e['name'], ...$e['aliases'], ...(null !== $domain ? [(string) strtok($domain, '.')] : [])] as $name) {
                $ws = self::words($name);
                $distinct = array_values(array_filter($ws, static fn ($w) => \strlen($w) >= 3 && !\in_array($w, self::COMMON, true)));
                // its one distinctive word (« ATM » of « ATM Consulting »), not the first name of « Kevin Seebach »
                if (1 === \count($distinct)) {
                    $w = $distinct[0];
                    if (\strlen($w) >= 5 || [] !== array_filter($confirm, static fn ($c) => 1 === preg_match('/^'.preg_quote($w, '/').'([^a-z0-9]|$)/', $c))) {
                        $words[$w] = true;
                    }
                }
                // the whole name in one word (« kevinseebach »)
                \strlen($compact = implode('', $ws)) >= 6 && \count($ws) > 1 && $words[$compact] = true;
            }
            null !== $domain && $byDomain[$domain][$e['id']] = true;
            foreach (array_keys($words) as $w) {
                $byWord[$w][$e['id']] = true;
            }
            // its name is that one word (« Eoxia »): it wins over « Mail templates by Eoxia »
            1 === \count($ws = self::words($e['name'])) && $exact[$ws[0]][$e['id']] = true;
        }
        // a word or a domain shared by several editors names none
        foreach ($byWord as $w => $ids) {
            if (1 === \count($ids)) {
                $this->words[$w] = array_key_first($ids);
            } elseif (1 === \count($own = array_intersect_key($exact[$w] ?? [], $ids))) {
                $this->words[$w] = array_key_first($own);
            }
        }
        foreach ($byDomain as $d => $ids) {
            1 === \count($ids) && !preg_match(self::PUBLIC_MAIL, $d.'.') && $this->domains[$d] = array_key_first($ids);
        }
    }

    /**
     * The editor an account is named after: [editor id, owner (its own account) | member (one of its
     * members)], null: none.
     *
     * @return array{0: int, 1: 'owner'|'member'}|null
     */
    public function account(string $login): ?array
    {
        $split = $this->split($login);

        return null === $split ? null : [$split['editor'], [] === $split['rest'] ? 'owner' : 'member'];
    }

    /**
     * An account or a name that carries the name of an editor (RM4152): the editor, and what is left once
     * its name and the words of an organisation are taken out — the person, when there is one
     * (« pscoffoni-opendsi » → Opendsi, [pscoffoni] ; « John BOTELLA (ATM) » → ATM, [john, botella]).
     *
     * @return array{editor: int, rest: list<string>, word: string}|null
     */
    public function split(string $text): ?array
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', strtolower($text));
        $tokens = preg_split('/[^a-z0-9]+/', false !== $ascii ? $ascii : strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $editor = null;
        $rest = [];
        foreach ($tokens as $i => $t) {
            if (null === $editor && isset($this->words[$t])) {
                $editor = $this->words[$t];
                $word = $t;
                continue;
            }
            // two tokens that make the editor's name (« atm-consulting »)
            if (null === $editor && isset($tokens[$i + 1], $this->words[$t.$tokens[$i + 1]])) {
                $editor = $this->words[$t.$tokens[$i + 1]];
                $word = $t.$tokens[$i + 1];
                $skip = $i + 1;
                continue;
            }
            if (($skip ?? null) === $i) {
                continue;
            }
            $rest[] = $t;
        }
        if (null === $editor) {
            return null;
        }
        $rest = array_values(array_filter($rest, static fn ($t) => !\in_array($t, self::ORG_SUFFIXES, true) && !\in_array($t, self::COMMON, true)));

        return ['editor' => $editor, 'rest' => $rest, 'word' => $word ?? ''];
    }

    /** The editor whose domain signs an address, null: none (a public mailbox, an unknown domain). */
    public function email(string $email): ?int
    {
        $domain = self::domain((string) substr((string) strrchr($email, '@'), 1));

        return null !== $domain ? ($this->domains[$domain] ?? null) : null;
    }

    /** « www.atm-consulting.fr », « mail.atm-consulting.fr » → « atm-consulting.fr » */
    public static function domain(?string $host): ?string
    {
        $host = strtolower(trim((string) $host, " .\t"));
        if ('' === $host || !str_contains($host, '.')) {
            return null;
        }
        $labels = explode('.', $host);
        // co.uk, com.br…: three labels
        $n = \count($labels) >= 3 && \strlen($labels[\count($labels) - 2]) <= 3 && \in_array($labels[\count($labels) - 2], ['co', 'com', 'org', 'net', 'gov', 'ac', 'gouv'], true) ? 3 : 2;

        return implode('.', \array_slice($labels, -$n));
    }

    /** @return list<string> the words of a name, without legal forms */
    private static function words(?string $name): array
    {
        $ascii = (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower((string) $name));
        $ws = preg_split('/[^a-z0-9]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($ws, static fn ($w) => !\in_array($w, ['sarl', 'sas', 'sasu', 'eurl', 'sa', 'ltd', 'llc', 'inc', 'gmbh', 'srl', 'sl', 'spa', 'bv', 'the', 'by', 'de', 'la', 'le', 'les'], true)));
    }
}

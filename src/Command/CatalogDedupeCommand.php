<?php

namespace App\Command;

use App\Catalog\ModuleCatalogUpdater;
use App\Editor\EditorNames;
use App\Entity\Module;
use App\Enum\SourceType;
use App\Repository\ModuleRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Finds the same module catalogued twice, and merges only when it is SURE (a wrong merge hides
 * a module: false positives are worse than leftovers). Everything else is listed for a human.
 *
 * 1. A store listing (Dolistore, Dolibiz…, no code) and a module known by its descriptor:
 *    - sure when the descriptor cites the Dolistore listing (url_last_version, editor url…);
 *    - sure when the full normalized title, or the title cut at its first separator ("DoliCRM Pro –
 *      The most complete CRM…"), matches one module only AND the editor is the same (a homonym
 *      — "Calling", "Customer portal" — is always possible);
 *    - otherwise (other editor, several modules) : candidate.
 * 2. Several store listings of one module (one Dolistore listing per Dolibarr major version,
 *    the same product on two stores): sure when the full title, version numbers removed, is the
 *    same AND the editor is the same — "Customer portal" by two editors stays two modules,
 *    "User book (English)" and "(Romanian)" stay two products.
 */
#[AsCommand(name: 'app:catalog:dedupe', description: 'Rapproche les fiches d\'un même module (boutiques ↔ code, fiches par version) ; ne fusionne que les cas sûrs.')]
final class CatalogDedupeCommand extends Command
{
    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly ModuleCatalogUpdater $updater,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Afficher sans fusionner')
            ->addOption('candidates', null, InputOption::VALUE_REQUIRED, 'Écrire les cas à trancher à la main dans ce fichier CSV');
    }

    /** "DoliCRM Pro – The Most Complete CRM for Dolibarr" → "DoliCRM Pro" */
    public static function titlePrefix(string $title): string
    {
        return trim((string) preg_split('/\s+[–—\-|:]\s+|\s*[(:|–—]\s*/u', $title, 2)[0]);
    }

    /** Same editor? null when it cannot be told (one side unknown). */
    public static function sameEditor(Module $a, Module $b): ?bool
    {
        if (null !== $a->getEditor() && null !== $b->getEditor()) {
            if ($a->getEditor() === $b->getEditor()) {
                return true;
            }
        }
        $ka = EditorNames::key($a->getEditorName());
        $kb = EditorNames::key($b->getEditorName());
        if (null === $ka || null === $kb) {
            return null;
        }
        if ($ka === $kb) {
            return true;
        }
        // "EasySoft Tech SL" / "EasySoft Tech S.L.", "Association Dolibarr" / "Dolibarr Association",
        // "TH INVESTISSEMENTS" / "TH Investissements / Matelas No Stress": same words, legal forms aside
        $wa = self::editorWords((string) $a->getEditorName());
        $wb = self::editorWords((string) $b->getEditorName());
        if ([] === $wa || [] === $wb) {
            return false;
        }
        [$small, $large] = count($wa) <= count($wb) ? [$wa, $wb] : [$wb, $wa];

        return [] === array_diff($small, $large) && max(array_map('strlen', $small)) >= 4;
    }

    /** @return list<string> significant words of an editor name, legal forms and stop words removed */
    public static function editorWords(string $name): array
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower(strip_tags($name))) ?: '';
        $ascii = (string) preg_replace('/\b([a-z])\.(?=[a-z]\.)|(?<=\b[a-z])\.(?=\s|$)/', '$1', $ascii); // s.l. → sl
        $words = preg_split('/[^a-z0-9]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $noise = ['sl', 'sas', 'sasu', 'sarl', 'eurl', 'sa', 'scop', 'sci', 'inc', 'ltd', 'llc', 'gmbh', 'ag', 'bv', 'srl', 'spa', 'sro', 'oy', 'ab',
            'association', 'asso', 'the', 'and', 'et', 'de', 'des', 'du', 'la', 'le', 'les', 'by', 'team', 'company', 'co'];

        return array_values(array_unique(array_diff($words, $noise)));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dry = (bool) $input->getOption('dry-run');
        $all = $this->modules->findBy(['core' => false]);
        $store = array_values(array_filter($all, static fn (Module $m) => $m->isStoreOnly()));
        $described = array_values(array_filter($all, static fn (Module $m) => !$m->isStoreOnly()));

        // index of the modules known by their code: normalized name and key
        $byName = [];
        foreach ($described as $m) {
            foreach (array_unique([ModuleCatalogUpdater::normalizeName($m->getName()), $m->getModuleKey()]) as $k) {
                if (strlen($k) >= 4) {
                    $byName[$k][spl_object_id($m)] = $m;
                }
            }
        }
        // Dolistore listings cited by a descriptor
        $cited = [];
        foreach ($described as $m) {
            $text = implode(' ', array_filter([$m->getUrl(), $m->getEditorUrl(), ...array_map(static fn ($s) => $s->getPayload()['urlLastVersion'] ?? null, $m->getSources()->toArray())]));
            if (preg_match_all('#dolistore\.com/\S*?(?:[?&]id(?:_product)?=|/)(\d{2,6})\b#i', $text, $mm)) {
                foreach ($mm[1] as $id) {
                    $cited['dolistore-'.$id][spl_object_id($m)] = $m;
                }
            }
        }

        $merges = [];      // [from, into, reason]
        $candidates = [];  // [store listing, module(s), reason]
        $taken = [];

        // 1. store listing → module known by its code
        foreach ($store as $s) {
            $sid = spl_object_id($s);
            if (isset($cited[$s->getModuleKey()]) && 1 === count($cited[$s->getModuleKey()])) {
                $merges[] = [$s, reset($cited[$s->getModuleKey()]), 'le descripteur cite la fiche'];
                $taken[$sid] = true;
                continue;
            }
            $full = ModuleCatalogUpdater::normalizeName($s->getName());
            $prefix = ModuleCatalogUpdater::normalizeName(self::titlePrefix($s->getName()));
            foreach ([[$full, 'titre identique'], [$prefix, 'début du titre']] as [$key, $how]) {
                if (strlen($key) < 4 || !isset($byName[$key])) {
                    continue;
                }
                $found = $byName[$key];
                if (count($found) > 1) {
                    $candidates[] = [$s, $found, $how.' : plusieurs modules'];
                    break;
                }
                $into = reset($found);
                $same = self::sameEditor($s, $into);
                $sure = true === $same; // a homonym is always possible: the editor must be the same
                if ($sure) {
                    $merges[] = [$s, $into, $how.(true === $same ? ', même éditeur' : '')];
                    $taken[$sid] = true;
                } else {
                    $candidates[] = [$s, [$into], $how.(false === $same ? ', éditeur différent' : ', éditeur inconnu')];
                }
                break;
            }
        }

        // 2. several store listings of the same module (versions, two stores)
        $groups = [];
        foreach ($store as $s) {
            if (isset($taken[spl_object_id($s)])) {
                continue;
            }
            $key = ModuleCatalogUpdater::normalizeName($s->getName());
            if (strlen($key) >= 4) {
                $groups[$key][] = $s;
            }
        }
        foreach ($groups as $list) {
            if (count($list) < 2) {
                continue;
            }
            // one sub-group per editor: same title by two editors = two modules
            $byEditor = [];
            foreach ($list as $s) {
                $byEditor[EditorNames::key($s->getEditorName()) ?? ('?'.spl_object_id($s))][] = $s;
            }
            foreach ($byEditor as $editorKey => $same) {
                if (count($same) < 2 || str_starts_with((string) $editorKey, '?')) {
                    continue;
                }
                usort($same, static fn (Module $a, Module $b) => self::listingId($a) <=> self::listingId($b));
                $into = array_shift($same);
                foreach ($same as $s) {
                    $merges[] = [$s, $into, 'même titre, même éditeur (autre version ou autre boutique)'];
                }
            }
            if (count($byEditor) > 1) {
                $candidates[] = [$list[0], array_slice($list, 1), 'même titre, éditeurs différents : probablement des modules distincts'];
            }
        }

        foreach ($merges as [$from, $into, $why]) {
            $io->writeln(sprintf('  %s ← %s « %s » (%s)', $into->getModuleKey(), $from->getModuleKey(), $from->getName(), $why));
        }
        if (!$dry) {
            foreach ($merges as [$from, $into]) {
                $this->updater->mergeInto($from, $into);
            }
            $this->updater->flush();
        }

        if ([] !== $candidates) {
            $rows = array_map(static fn (array $c) => [
                $c[0]->getModuleKey().' « '.mb_strimwidth($c[0]->getName(), 0, 60, '…').' » ('.($c[0]->getEditorName() ?? '?').')',
                implode(', ', array_map(static fn (Module $m) => $m->getModuleKey().' ('.($m->getEditorName() ?? '?').')', $c[1])),
                $c[2],
            ], $candidates);
            $io->section(sprintf('%d cas à trancher à la main (non fusionnés)', count($rows)));
            if ($output->isVerbose() || count($rows) <= 30) {
                $io->table(['Fiche', 'Correspond peut-être à', 'Pourquoi pas fusionné'], $rows);
            }
            if (null !== $file = $input->getOption('candidates')) {
                $fh = fopen($file, 'w');
                fputcsv($fh, ['fiche', 'candidats', 'raison'], ',', '"', '');
                foreach ($rows as $r) {
                    fputcsv($fh, $r, ',', '"', '');
                }
                fclose($fh);
                $io->writeln('Cas à trancher écrits dans '.$file);
            }
        }
        $io->success(sprintf('%d fusion(s)%s.', count($merges), $dry ? ' (simulation)' : ''));

        return Command::SUCCESS;
    }

    /** Oldest listing first (smallest Dolistore id), so that a module keeps a stable key. */
    private static function listingId(Module $m): int
    {
        return preg_match('/(\d+)$/', $m->getModuleKey(), $mm) ? (int) $mm[1] : PHP_INT_MAX;
    }
}

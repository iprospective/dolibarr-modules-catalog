<?php

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The hooks and triggers to relate to the classes of features (RM3985), in batches for agents: each one
 * documented (label, domain, where the core calls it, in which contexts, by which method) with classes
 * to consider. The candidates come from the modules that implement it and from its domain — a list to
 * read, not a decision: the agent keeps only what the role of the hook serves, and says why.
 */
#[AsCommand(name: 'app:features:hooks-export', description: 'Exporte hooks et triggers documentés avec des classes candidates (lots JSON pour agents).')]
final class FeaturesHooksExportCommand extends Command
{
    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('dir', InputArgument::REQUIRED, 'Dossier de sortie')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Hooks/triggers par lot', '25')
            ->addOption('candidates', null, InputOption::VALUE_REQUIRED, 'Classes candidates par élément', '40')
            ->addOption('relink', null, InputOption::VALUE_NONE, 'Inclure ceux déjà reliés');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $max = (int) $input->getOption('candidates');
        // the classes: representatives of the features, with how many modules cover them
        $classes = [];
        foreach ($this->db->fetchAllAssociative('SELECT r.id, r.ref, r.label_fr, r.domain, COUNT(DISTINCT c.module_id) AS n FROM coverage c JOIN feature f ON f.id = c.feature_id JOIN feature r ON r.id = COALESCE(f.canonical_id, f.id) GROUP BY r.id') as $r) {
            $classes[(int) $r['id']] = $r;
        }
        $total = max(1, (int) $this->db->fetchOne('SELECT COUNT(DISTINCT module_id) FROM coverage'));
        $byDomain = [];
        foreach ($classes as $id => $c) {
            if ((int) $c['n'] >= 2 && null !== $c['domain']) {
                $byDomain[explode('/', (string) $c['domain'])[0]][$id] = (int) $c['n'];
            }
        }
        $items = [];
        foreach ([['hook', 'dolibarr_hook', 'method', 'module_hook', 'hook_id', 'feature_hook'], ['trigger', 'dolibarr_trigger', 'code', 'module_trigger', 'trigger_id', 'feature_trigger']] as [$kind, $table, $nameCol, $link, $fk, $done]) {
            $label = 'hook' === $kind ? 'label' : "concat_ws(' : ', object, action)";
            $where = $input->getOption('relink') ? '' : " WHERE NOT EXISTS (SELECT 1 FROM $done d WHERE d.$fk = x.id)";
            foreach ($this->db->fetchAllAssociative("SELECT x.id, x.$nameCol AS name, $label AS label, x.domain, (SELECT COUNT(*) FROM $link l WHERE l.$fk = x.id) AS modules FROM $table x$where ORDER BY x.$nameCol") as $x) {
                if (0 === (int) $x['modules']) {
                    continue;
                }
                // classes covered by the modules that implement it, the most specific first (lift)
                $co = $this->db->fetchAllKeyValue("SELECT COALESCE(f.canonical_id, f.id), COUNT(DISTINCT c.module_id) FROM $link l JOIN coverage c ON c.module_id = l.module_id JOIN feature f ON f.id = c.feature_id WHERE l.$fk = ? GROUP BY 1 HAVING COUNT(DISTINCT c.module_id) >= LEAST(2, ?)", [$x['id'], (int) $x['modules']]);
                $scored = [];
                foreach ($co as $id => $n) {
                    $scored[$id] = ((int) $n / (int) $x['modules']) / max(1e-9, (int) $classes[$id]['n'] / $total);
                }
                arsort($scored);
                $pick = \array_slice(array_keys($scored), 0, (int) round($max * 0.6));
                $top = explode('/', (string) $x['domain'])[0];
                if ('' !== $top && isset($byDomain[$top])) {
                    arsort($byDomain[$top]);
                    $pick = array_values(array_unique([...$pick, ...\array_slice(array_keys($byDomain[$top]), 0, $max)]));
                }
                $pick = \array_slice($pick, 0, $max);
                $calls = $this->db->fetchAllAssociative('SELECT file, function, contexts FROM core_call WHERE kind = ? AND lower(name) = lower(?) ORDER BY count DESC, file LIMIT 12', [$kind, $x['name']]);
                $contexts = array_count_values(array_merge(...array_map(static fn ($c) => json_decode((string) $c['contexts'], true) ?: [], $calls), ...[[]]));
                arsort($contexts);
                $items[] = [
                    'kind' => $kind,
                    'name' => $x['name'],
                    'label' => $x['label'],
                    'domain' => $x['domain'],
                    'modules_using_it' => (int) $x['modules'],
                    'core_calls' => array_map(static fn ($c) => $c['file'].('' !== $c['function'] ? ' — '.$c['function'].'()' : ''), $calls),
                    'contexts' => \array_slice(array_keys($contexts), 0, 15),
                    'candidates' => array_map(static fn ($id) => ['ref' => $classes[$id]['ref'], 'label' => $classes[$id]['label_fr'], 'domain' => $classes[$id]['domain']], $pick),
                ];
            }
        }
        $dir = rtrim((string) $input->getArgument('dir'), '/');
        is_dir($dir) || mkdir($dir, 0775, true);
        // every class covered by several modules, to look beyond the candidates
        $referential = [];
        foreach ($classes as $c) {
            if ((int) $c['n'] >= 2) {
                $referential[$c['ref']] = $c['label_fr'].(null !== $c['domain'] ? ' ['.$c['domain'].']' : '');
            }
        }
        ksort($referential);
        file_put_contents($dir.'/classes.json', json_encode($referential, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $batches = array_chunk($items, max(1, (int) $input->getOption('batch-size')));
        foreach ($batches as $i => $batch) {
            file_put_contents(sprintf('%s/hooks-%03d.json', $dir, $i + 1), json_encode($batch, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $io->success(sprintf('%d hook(s)/trigger(s) en %d lot(s) → %s', \count($items), \count($batches), $dir));

        return Command::SUCCESS;
    }
}

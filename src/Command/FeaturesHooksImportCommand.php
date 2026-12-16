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
 * The links hook/trigger ↔ class of features decided by agents (RM3985): [{kind, name, features: [{ref,
 * why, confidence}]}]. A link replaces the previous semantic ones of the same hook; a link set by a
 * human is never touched.
 */
#[AsCommand(name: 'app:features:hooks-import', description: 'Importe les liens hooks/triggers ↔ classes de fonctionnalités décidés par les agents.')]
final class FeaturesHooksImportCommand extends Command
{
    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('files', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Fichiers JSON')
            ->addOption('min-confidence', null, InputOption::VALUE_REQUIRED, 'Confiance minimale', '0.6');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $min = (float) $input->getOption('min-confidence');
        $features = $this->db->fetchAllKeyValue('SELECT ref, COALESCE(canonical_id, id) FROM feature');
        $ids = ['hook' => $this->db->fetchAllKeyValue('SELECT lower(method), id FROM dolibarr_hook'), 'trigger' => $this->db->fetchAllKeyValue('SELECT code, id FROM dolibarr_trigger')];
        $stats = ['items' => 0, 'links' => 0, 'unknown' => 0, 'rejected' => 0, 'low' => 0, 'files' => 0];
        $this->db->beginTransaction();
        foreach ($input->getArgument('files') as $file) {
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (!\is_array($data) || !array_is_list($data)) {
                $io->warning('Fichier rejeté : '.$file);
                continue;
            }
            ++$stats['files'];
            foreach ($data as $entry) {
                $kind = $entry['kind'] ?? null;
                $name = (string) ($entry['name'] ?? '');
                $id = 'hook' === $kind ? ($ids['hook'][strtolower($name)] ?? null) : ('trigger' === $kind ? ($ids['trigger'][$name] ?? null) : null);
                if (null === $id) {
                    ++$stats['unknown'];
                    continue;
                }
                ++$stats['items'];
                [$table, $fk] = 'hook' === $kind ? ['feature_hook', 'hook_id'] : ['feature_trigger', 'trigger_id'];
                $this->db->executeStatement("DELETE FROM $table WHERE $fk = ? AND origin = 'semantic'", [$id]);
                foreach ((array) ($entry['features'] ?? []) as $f) {
                    $feature = \is_array($f) ? ($features[$f['ref'] ?? ''] ?? null) : null;
                    $why = \is_array($f) ? trim((string) ($f['why'] ?? '')) : '';
                    if (null === $feature || '' === $why || !is_numeric($f['confidence'] ?? null)) {
                        ++$stats['rejected'];
                        continue;
                    }
                    if ((float) $f['confidence'] < $min) {
                        ++$stats['low'];
                        continue;
                    }
                    $stats['links'] += $this->db->executeStatement("INSERT INTO $table (feature_id, $fk, origin, note) VALUES (?, ?, 'semantic', ?) ON CONFLICT (feature_id, $fk) DO NOTHING", [$feature, $id, mb_substr($why, 0, 500)]);
                }
            }
        }
        $this->db->commit();
        $io->definitionList(['Fichiers' => $stats['files']], ['Hooks/triggers traités' => $stats['items']], ['Liens posés' => $stats['links']], ['Sous la confiance minimale' => $stats['low']],
            ['Entrées rejetées (classe inconnue, sans justification)' => $stats['rejected']], ['Noms inconnus' => $stats['unknown']]);
        $io->success('Import terminé.');

        return Command::SUCCESS;
    }
}

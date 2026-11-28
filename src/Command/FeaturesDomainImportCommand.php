<?php

namespace App\Command;

use App\Catalog\DomainTaxonomy;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Imports the domains chosen by the agents (result-*.json: [{ref, domain, confidence}]), then
 * gives every member of an equivalence class the domain of its class. A path outside the
 * taxonomy is refused (listed); a referential domain is kept unless --overwrite.
 */
#[AsCommand(name: 'app:features:domain-import', description: 'Importe les domaines choisis par les agents et les propage aux membres des classes.')]
final class FeaturesDomainImportCommand extends Command
{
    public function __construct(
        private readonly Connection $db,
        private readonly DomainTaxonomy $taxonomy,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('files', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Fichiers result-*.json')
            ->addOption('overwrite', null, InputOption::VALUE_NONE, 'Remplacer aussi les domaines déjà posés (référentiel compris)')
            ->addOption('min-confidence', null, InputOption::VALUE_REQUIRED, 'Ignorer les choix moins sûrs', '0.3');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $overwrite = (bool) $input->getOption('overwrite');
        $min = (float) $input->getOption('min-confidence');
        $stats = ['read' => 0, 'set' => 0, 'kept' => 0, 'unknown_ref' => 0, 'invalid_domain' => 0, 'low_confidence' => 0];
        $invalid = [];

        $this->db->beginTransaction();
        foreach ($input->getArgument('files') as $file) {
            $rows = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            foreach ($rows as $row) {
                ++$stats['read'];
                $ref = (string) ($row['ref'] ?? '');
                $domain = trim((string) ($row['domain'] ?? ''), " /\t");
                if (!$this->taxonomy->has($domain)) {
                    ++$stats['invalid_domain'];
                    $invalid[$domain] = ($invalid[$domain] ?? 0) + 1;
                    continue;
                }
                if ((float) ($row['confidence'] ?? 1) < $min) {
                    ++$stats['low_confidence'];
                    continue;
                }
                $n = $this->db->executeStatement(
                    'UPDATE feature SET domain = :d WHERE ref = :r'.($overwrite ? '' : ' AND domain IS NULL'),
                    ['d' => $domain, 'r' => $ref],
                );
                if (1 === $n) {
                    ++$stats['set'];
                } elseif (0 === (int) $this->db->fetchOne('SELECT COUNT(*) FROM feature WHERE ref = :r', ['r' => $ref])) {
                    ++$stats['unknown_ref'];
                } else {
                    ++$stats['kept'];
                }
            }
        }
        // the members of a class take the domain of their class
        $propagated = $this->db->executeStatement(
            'UPDATE feature m SET domain = c.domain FROM feature c WHERE m.canonical_id = c.id AND c.domain IS NOT NULL AND ('.($overwrite ? 'm.domain IS DISTINCT FROM c.domain' : 'm.domain IS NULL').')',
        );
        $this->db->commit();

        $io->definitionList(
            ['Choix lus' => $stats['read']],
            ['Domaines posés' => $stats['set']],
            ['Déjà rangées (gardées)' => $stats['kept']],
            ['Membres de classes rangés avec leur classe' => $propagated],
            ['Choix trop peu sûrs (ignorés)' => $stats['low_confidence']],
            ['Domaine hors taxonomie (refusés)' => $stats['invalid_domain']],
            ['Fonctionnalité inconnue' => $stats['unknown_ref']],
        );
        if ([] !== $invalid) {
            arsort($invalid);
            $io->warning('Domaines refusés : '.implode(', ', array_map(static fn ($d, $n) => "« $d » ($n)", array_keys($invalid), $invalid)));
        }
        $total = (int) $this->db->fetchOne('SELECT COUNT(*) FROM feature');
        $done = (int) $this->db->fetchOne('SELECT COUNT(*) FROM feature WHERE domain IS NOT NULL');
        $io->success(sprintf('%d / %d fonctionnalités ont un domaine.', $done, $total));

        return Command::SUCCESS;
    }
}

<?php

namespace App\Command;

use App\Classification\CoverageWriter;
use App\Enum\CoverageDegree;
use App\Repository\FeatureRepository;
use App\Repository\ModuleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Imports classification results produced outside the application.
 * Expected format (one or more files): a JSON array of
 *   {"key": "<module key>", "features": [{"ref": "...", "degree": "complete|partial|announced", "confidence": 0.0-1.0}]}
 * Unknown modules, unknown refs and malformed entries are rejected and counted,
 * never guessed.
 */
#[AsCommand(name: 'app:classify:import', description: 'Importe des résultats de classement produits hors application (lots JSON).')]
final class ClassifyImportCommand extends Command
{
    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly FeatureRepository $features,
        private readonly CoverageWriter $writer,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('files', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Fichiers de résultats JSON')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Qui a classé (tracé dans la preuve), ex. subagent-claude-sonnet', 'external')
            ->addOption('min-confidence', null, InputOption::VALUE_REQUIRED, 'Confiance minimale gardée', '0.5');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $featureByRef = [];
        foreach ($this->features->search(null, false) as $feature) {
            $featureByRef[$feature->getRef()] = $feature;
        }
        $degrees = array_map(static fn (CoverageDegree $d) => $d->value, CoverageDegree::cases());
        $evidence = 'llm:'.preg_replace('/[^a-z0-9._-]+/i', '-', (string) $input->getOption('source'));
        $min = (float) $input->getOption('min-confidence');

        $stats = ['modules' => 0, 'coverages' => 0, 'unknown_module' => 0, 'invalid_entries' => 0, 'invalid_files' => 0];
        foreach ($input->getArgument('files') as $file) {
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (!is_array($data) || !array_is_list($data)) {
                ++$stats['invalid_files'];
                $io->warning('Fichier illisible ou au mauvais format : '.$file);
                continue;
            }
            foreach ($data as $entry) {
                $module = is_array($entry) && is_string($entry['key'] ?? null) ? $this->modules->findOneByKey($entry['key']) : null;
                if (null === $module) {
                    ++$stats['unknown_module'];
                    continue;
                }
                $features = [];
                foreach ((array) ($entry['features'] ?? []) as $item) {
                    if (!is_array($item) || !isset($featureByRef[$item['ref'] ?? null]) || !in_array($item['degree'] ?? null, $degrees, true) || !is_numeric($item['confidence'] ?? null)) {
                        ++$stats['invalid_entries'];
                        continue;
                    }
                    $features[] = ['ref' => $item['ref'], 'degree' => $item['degree'], 'confidence' => max(0.0, min(1.0, (float) $item['confidence']))];
                }
                $stats['coverages'] += $this->writer->apply($module, $features, $featureByRef, $min, $evidence);
                ++$stats['modules'];
            }
            $this->em->flush();
        }

        $io->definitionList(
            ['Modules classés' => $stats['modules']],
            ['Couvertures (llm) posées' => $stats['coverages']],
            ['Modules inconnus' => $stats['unknown_module']],
            ['Entrées rejetées (réf. inconnue, degré ou confiance invalide)' => $stats['invalid_entries']],
            ['Fichiers rejetés' => $stats['invalid_files']],
        );
        $io->success('Import terminé — couvertures marquées « '.$evidence.' », à valider par un humain.');

        return Command::SUCCESS;
    }
}

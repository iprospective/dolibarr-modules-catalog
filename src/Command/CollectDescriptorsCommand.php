<?php

namespace App\Command;

use App\Catalog\ModuleCatalogUpdater;
use App\Dolibarr\DescriptorParser;
use App\Dolibarr\FeaturesManifestParser;
use App\Dolibarr\ModuleScanner;
use App\Enum\SourceType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:collect:descriptors',
    description: 'Inventorie les modules Dolibarr d\'un ou plusieurs dossiers (descripteurs + docs/features.yml), par analyse statique.',
)]
final class CollectDescriptorsCommand extends Command
{
    public function __construct(
        private readonly ModuleScanner $scanner,
        private readonly DescriptorParser $parser,
        private readonly FeaturesManifestParser $manifestParser,
        private readonly ModuleCatalogUpdater $updater,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('paths', InputArgument::IS_ARRAY | InputArgument::REQUIRED, 'Dossiers à parcourir (modules, htdocs/custom, htdocs de Dolibarr…)')
            ->addOption('skip-core', null, InputOption::VALUE_NONE, 'Ignorer les modules du cœur de Dolibarr')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Analyser sans écrire en base');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $skipCore = (bool) $input->getOption('skip-core');

        $stats = ['found' => 0, 'created' => 0, 'updated' => 0, 'unparsable' => 0, 'core_skipped' => 0, 'features' => 0];
        $batch = 0;
        foreach ($this->scanner->scan($input->getArgument('paths')) as $found) {
            ++$stats['found'];
            if ($found['core'] && $skipCore) {
                ++$stats['core_skipped'];
                continue;
            }
            $data = $this->parser->parseFile($found['descriptor']);
            if (null === $data) {
                ++$stats['unparsable'];
                $io->warning(sprintf('Descripteur illisible : %s', $found['descriptor']));
                continue;
            }
            if ($found['core'] && null !== $found['coreVersion'] && in_array($data->version, [null, 'dolibarr', 'dolibarr_deprecated'], true)) {
                $data = $data->withVersion($found['coreVersion']);
            }
            if ($output->isVerbose()) {
                $io->writeln(sprintf('  %s %s (%s)', $data->className, $data->version ?? '?', $found['moduleRoot']));
            }
            if ($dryRun) {
                continue;
            }

            $result = $this->updater->upsertDescriptor($data, SourceType::Local, $found['descriptor'], $found['core']);
            ++$stats[$result['created'] ? 'created' : 'updated'];

            $manifestPath = $found['moduleRoot'].'/'.FeaturesManifestParser::RELATIVE_PATH;
            $manifest = $this->manifestParser->parseFile($manifestPath);
            if (null !== $manifest) {
                $stats['features'] += $this->updater->importManifest($result['module'], $manifest, $manifestPath);
            }

            if (0 === ++$batch % 50) {
                $this->updater->flush();
            }
        }
        if (!$dryRun) {
            $this->updater->flush();
        }

        $io->definitionList(
            ['Descripteurs trouvés' => $stats['found']],
            ['Modules créés' => $stats['created']],
            ['Modules mis à jour' => $stats['updated']],
            ['Fonctionnalités importées (features.yml)' => $stats['features']],
            ['Modules du cœur ignorés' => $stats['core_skipped']],
            ['Illisibles' => $stats['unparsable']],
        );
        $io->success($dryRun ? 'Simulation terminée (rien écrit).' : 'Inventaire terminé.');

        return Command::SUCCESS;
    }
}

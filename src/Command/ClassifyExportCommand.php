<?php

namespace App\Command;

use App\Classification\CoverageWriter;
use App\Repository\FeatureRepository;
use App\Repository\ModuleRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Exports the modules to classify, with the referential, as JSON batches, so
 * that the classification can be done OUTSIDE the application (an agent, an
 * opencode session…) and re-imported with app:classify:import.
 */
#[AsCommand(name: 'app:classify:export', description: 'Exporte les modules à classer (+ référentiel) en lots JSON, pour un classement hors application.')]
final class ClassifyExportCommand extends Command
{
    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly FeatureRepository $features,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('dir', InputArgument::REQUIRED, 'Dossier de sortie')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Modules par lot', '100')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de modules')
            ->addOption('category', null, InputOption::VALUE_REQUIRED, 'Ne prendre que cette catégorie')
            ->addOption('reclassify', null, InputOption::VALUE_NONE, 'Inclure les modules déjà classés par un LLM');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $referential = [];
        foreach ($this->features->search(null, false) as $feature) {
            $referential[$feature->getRef()] = trim(($feature->getLabelEn() ?? $feature->getLabelFr()).' — '.(string) $feature->getDescription(), ' —');
        }
        if ([] === $referential) {
            $io->error('Référentiel vide : lancer d\'abord app:features:import.');

            return Command::FAILURE;
        }

        $items = [];
        foreach ($this->modules->search(null, null, false, $input->getOption('category')) as $module) {
            $text = CoverageWriter::moduleText($module);
            if (mb_strlen($text) < CoverageWriter::MIN_TEXT_LENGTH) {
                continue;
            }
            if (!$input->getOption('reclassify') && CoverageWriter::hasLlmCoverage($module)) {
                continue;
            }
            $items[] = ['key' => $module->getModuleKey(), 'text' => $text];
        }
        if (null !== $input->getOption('limit')) {
            $items = array_slice($items, 0, (int) $input->getOption('limit'));
        }

        $dir = rtrim((string) $input->getArgument('dir'), '/');
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            $io->error('Impossible de créer '.$dir);

            return Command::FAILURE;
        }
        file_put_contents($dir.'/referential.json', json_encode($referential, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $batches = array_chunk($items, max(1, (int) $input->getOption('batch-size')));
        foreach ($batches as $i => $batch) {
            file_put_contents(sprintf('%s/batch-%03d.json', $dir, $i + 1), json_encode($batch, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $io->success(sprintf('%d module(s) en %d lot(s), référentiel de %d fonctionnalité(s) → %s', count($items), count($batches), count($referential), $dir));

        return Command::SUCCESS;
    }
}

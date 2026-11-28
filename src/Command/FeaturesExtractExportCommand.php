<?php

namespace App\Command;

use App\Classification\CoverageWriter;
use App\Entity\Feature;
use App\Repository\ModuleRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Exports module descriptions in JSON batches so that an agent lists the
 * features each module describes (app:features:extract-import).
 */
#[AsCommand(name: 'app:features:extract-export', description: 'Exporte les descriptions de modules (lots JSON) pour en extraire les fonctionnalités.')]
final class FeaturesExtractExportCommand extends Command
{
    public function __construct(private readonly ModuleRepository $modules)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('dir', InputArgument::REQUIRED, 'Dossier de sortie')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Modules par lot', '150')
            ->addOption('chars', null, InputOption::VALUE_REQUIRED, 'Longueur maximale du texte exporté', '4000')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Inclure les modules déjà traités');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $qb = $this->modules->searchQuery(null, null, false);
        if (!$input->getOption('all')) {
            $qb->andWhere('NOT EXISTS (SELECT 1 FROM App\Entity\Feature fx WHERE fx.sourceModule = m AND fx.origin = :extracted)')
               ->setParameter('extracted', Feature::ORIGIN_EXTRACTED);
        }
        $items = [];
        foreach ($qb->getQuery()->toIterable() as $module) {
            $text = CoverageWriter::moduleText($module);
            if (mb_strlen($text) < CoverageWriter::MIN_TEXT_LENGTH) {
                continue;
            }
            $items[] = ['key' => $module->getModuleKey(), 'text' => mb_substr($text, 0, (int) $input->getOption('chars'))];
        }
        $dir = rtrim((string) $input->getArgument('dir'), '/');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $batches = array_chunk($items, max(1, (int) $input->getOption('batch-size')));
        foreach ($batches as $i => $batch) {
            file_put_contents(sprintf('%s/modules-%03d.json', $dir, $i + 1), json_encode($batch, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $io->success(sprintf('%d module(s) en %d lot(s) → %s', count($items), count($batches), $dir));

        return Command::SUCCESS;
    }
}

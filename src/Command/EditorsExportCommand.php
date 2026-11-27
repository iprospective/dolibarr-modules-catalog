<?php

namespace App\Command;

use App\Classification\CoverageWriter;
use App\Repository\EditorRepository;
use App\Repository\ModuleRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Exports, per editor, what its modules' public descriptions say, so that an
 * agent can extract the editor's presentation (app:editors:import).
 */
#[AsCommand(name: 'app:editors:export', description: 'Exporte, par éditeur, les descriptions de ses modules (lots JSON) pour en extraire sa fiche.')]
final class EditorsExportCommand extends Command
{
    private const MAX_MODULES = 15;

    public function __construct(
        private readonly EditorRepository $editors,
        private readonly ModuleRepository $modules,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('dir', InputArgument::REQUIRED, 'Dossier de sortie')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Éditeurs par lot', '50')
            ->addOption('only-missing', null, InputOption::VALUE_NONE, 'Seulement les éditeurs sans présentation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $items = [];
        foreach ($this->editors->findBy([], ['slug' => 'ASC']) as $editor) {
            if ($input->getOption('only-missing') && null !== $editor->getSummary()) {
                continue;
            }
            $modules = $this->modules->searchQuery(null, null, false, null, $editor->getSlug())->setMaxResults(self::MAX_MODULES)->getQuery()->getResult();
            if ([] === $modules) {
                continue;
            }
            $items[] = [
                'slug' => $editor->getSlug(),
                'name' => $editor->getName(),
                'aliases' => $editor->getAliases(),
                'website_known' => $editor->getWebsite(),
                'modules' => array_map(static fn ($m) => mb_substr(CoverageWriter::moduleText($m), 0, 900), $modules),
            ];
        }
        $dir = rtrim((string) $input->getArgument('dir'), '/');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $batches = array_chunk($items, max(1, (int) $input->getOption('batch-size')));
        foreach ($batches as $i => $batch) {
            file_put_contents(sprintf('%s/editors-%03d.json', $dir, $i + 1), json_encode($batch, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $io->success(sprintf('%d éditeur(s) en %d lot(s) → %s', count($items), count($batches), $dir));

        return Command::SUCCESS;
    }
}

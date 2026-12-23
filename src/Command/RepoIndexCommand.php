<?php

namespace App\Command;

use App\Repo\DoliModsIndex;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Writes the index of the catalogue for the module MMI DoliMods (served at /repo/index.json when the administrators publish it). */
#[AsCommand(name: 'app:repo:index', description: 'Écrit l\'index DoliMods du catalogue (modules installables depuis leur dépôt git d\'origine).')]
final class RepoIndexCommand extends Command
{
    public function __construct(private readonly DoliModsIndex $index)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('refresh-refs', null, InputOption::VALUE_NONE, 'Relever d\'abord branches et étiquettes de chaque dépôt (un ls-remote chacun, sans téléchargement)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $t = microtime(true);
        if ($input->getOption('refresh-refs')) {
            $io->progressStart();
            $n = $this->index->refreshRefs(static function (int $i, int $total) use ($io) {
                1 === $i && $io->progressStart($total);
                $io->progressAdvance();
            });
            $io->progressFinish();
            $io->writeln(sprintf('%d dépôt(s) relevés.', $n));
        }
        $stats = $this->index->write();
        $io->success(sprintf('%d module(s), %d version(s) étiquetée(s), %d écarté(s), %d famille(s) à trancher — %s (%.0f s).', $stats['modules'], $stats['releases'], $stats['skipped'], $stats['to_decide'] ?? 0, $this->index->file(), microtime(true) - $t));

        return Command::SUCCESS;
    }
}

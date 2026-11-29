<?php

namespace App\Command;

use App\DataBatch\BatchApplier;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Applies batches of data, in order, each in one transaction (RM3968). */
#[AsCommand(name: 'app:data:apply', description: 'Applique des lots de données, dans l\'ordre, chacun en une transaction.')]
final class DataApplyCommand extends Command
{
    public function __construct(private readonly BatchApplier $applier)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('files', InputArgument::IS_ARRAY | InputArgument::REQUIRED, 'Fichiers de lots (.jsonl.gz), ou un dossier : ses lots pas encore appliqués, dans l\'ordre')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Calculer sans rien écrire');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $files = [];
        foreach ($input->getArgument('files') as $arg) {
            if (!is_dir($arg)) {
                $files[] = $arg;
                continue;
            }
            // a folder: the batches after the last one applied here
            $last = $this->applier->lastApplied() ?? 0;
            foreach (glob(rtrim($arg, '/').'/*.jsonl.gz') ?: [] as $f) {
                if ((int) basename($f) > $last) {
                    $files[] = $f;
                }
            }
        }
        usort($files, static fn ($a, $b) => strcmp(basename($a), basename($b)));
        if (!$files) {
            $io->success('Aucun lot à appliquer.');

            return Command::SUCCESS;
        }
        foreach ($files as $file) {
            [$manifest] = BatchApplier::open($file);
            $io->section(sprintf('Lot %d — %s%s', $manifest['batch'], $manifest['label'], $manifest['full'] ? ' (complet)' : ''));
            try {
                $stats = $this->applier->apply($file, (bool) $input->getOption('dry-run'));
            } catch (\Throwable $e) {
                $io->error($e->getMessage().' — rien n\'a été écrit pour ce lot.');

                return Command::FAILURE;
            }
            $rows = [];
            foreach ($stats as $table => $c) {
                $rows[] = [$table, $c['insert'], $c['update'], $c['delete'], $c['same']];
            }
            $io->table(['Table', 'ajouts', 'modifications', 'retraits', 'identiques'], $rows);
        }
        $io->success($input->getOption('dry-run') ? 'Essai : rien n\'a été écrit.' : sprintf('%d lot(s) appliqué(s). Notes, cycles de vie et activités ne voyagent pas : lancer app:quality:compute.', \count($files)));

        return Command::SUCCESS;
    }
}

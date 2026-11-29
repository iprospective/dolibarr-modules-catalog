<?php

namespace App\Command;

use App\DataBatch\BatchExporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Writes the next batch of data: what changed in the catalogue since the previous one (RM3968). */
#[AsCommand(name: 'app:data:export', description: 'Écrit le lot de données suivant : ce qui a changé dans le catalogue depuis le lot précédent.')]
final class DataExportCommand extends Command
{
    public function __construct(private readonly BatchExporter $exporter)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('label', InputArgument::OPTIONAL, 'Ce que contient le lot (ex. « collecte GitHub du 30/11 »)', 'lot')
            ->addOption('full', null, InputOption::VALUE_NONE, 'Tout le catalogue (instantané : en prod, retire aussi ce qui n\'y est pas)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $r = $this->exporter->export((string) $input->getArgument('label'), (bool) $input->getOption('full'));
        $rows = [];
        foreach ($r['manifest']['counts'] as $table => $c) {
            $rows[] = [$table, $c['insert'], $c['update'], $c['delete']];
        }
        if (null === $r['file']) {
            $io->success('Rien n\'a changé depuis le lot '.($r['manifest']['previous'] ?? '—').' : pas de lot.');

            return Command::SUCCESS;
        }
        $io->table(['Table', 'ajouts', 'modifications', 'retraits'], $rows);
        $io->success(sprintf('Lot %d%s : %s (%d Ko)', $r['manifest']['batch'], $r['manifest']['full'] ? ' (complet)' : '', $r['file'], (int) ceil(filesize($r['file']) / 1024)));

        return Command::SUCCESS;
    }
}

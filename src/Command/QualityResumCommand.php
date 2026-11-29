<?php

namespace App\Command;

use App\Quality\ScoreRecalculator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** RM3975: the scores again from their stored elements, with the current weights (nothing read again). */
#[AsCommand(name: 'app:quality:resum', description: 'Refait la somme des éléments de score enregistrés avec les poids actuels (sans rien relire).')]
final class QualityResumCommand extends Command
{
    public function __construct(private readonly ScoreRecalculator $recalculator)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $r = $this->recalculator->resum();
        (new SymfonyStyle($input, $output))->success(sprintf('%d module(s), %d note(s) changée(s), en %s s ; éditeurs et contributeurs recalculés.', $r['modules'], $r['changed'], $r['seconds']));

        return Command::SUCCESS;
    }
}

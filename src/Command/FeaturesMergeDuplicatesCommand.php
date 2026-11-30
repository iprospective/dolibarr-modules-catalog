<?php

namespace App\Command;

use App\Catalog\LocalFeatureMerger;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** RM4005: the features a module states with the same words become one (also done by app:catalog:dedupe). */
#[AsCommand(name: 'app:features:merge-duplicates', description: 'Fusionne les fonctionnalités d\'un même module formulées à l\'identique.')]
final class FeaturesMergeDuplicatesCommand extends Command
{
    public function __construct(private readonly LocalFeatureMerger $merger)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        (new SymfonyStyle($input, $output))->success(sprintf('%d fonctionnalité(s) fusionnée(s) dans une formulation identique du même module.', $this->merger->mergeDuplicates()));

        return Command::SUCCESS;
    }
}

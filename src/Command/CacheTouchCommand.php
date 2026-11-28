<?php

namespace App\Command;

use App\Cache\Stamps;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Marks tables as changed (all of them without argument): the cached pages that show them are recomputed. To run after loading data with SQL (load-data.sh). */
#[AsCommand(name: 'app:cache:touch', description: 'Marque des tables comme modifiées (toutes par défaut) : les pages en cache qui les affichent sont recalculées.')]
final class CacheTouchCommand extends Command
{
    public function __construct(
        private readonly Stamps $stamps,
        #[\Symfony\Component\DependencyInjection\Attribute\Target('cache.pages')] private readonly \Psr\Cache\CacheItemPoolInterface $pages,
        #[\Symfony\Component\DependencyInjection\Attribute\Target('cache.dashboard')] private readonly \Psr\Cache\CacheItemPoolInterface $dashboard,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('tables', InputArgument::IS_ARRAY, 'Tables (toutes si vide)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tables = $input->getArgument('tables');
        if ($tables) {
            $this->stamps->bump($tables);
        } else {
            // data reloaded from elsewhere (its stamps came with it): every cached page goes
            $this->stamps->bumpAll();
            $this->pages->clear();
            $this->dashboard->clear();
        }
        (new SymfonyStyle($input, $output))->success(sprintf('%d table(s) marquée(s) comme modifiée(s).', \count($this->stamps->all())));

        return Command::SUCCESS;
    }
}

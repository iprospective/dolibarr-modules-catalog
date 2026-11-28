<?php

namespace App\Command;

use App\Entity\Module;
use App\Quality\QualityScorer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Recomputes the quality score and the rating of every module (after a collection, at night…). */
#[AsCommand(name: 'app:quality:compute', description: 'Recalcule le score de qualité et la note moyenne des modules.')]
final class QualityComputeCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly QualityScorer $scorer)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT id FROM module WHERE NOT core ORDER BY id');
        $bands = array_fill_keys(['0-24', '25-49', '50-74', '75-100'], 0);
        foreach (array_chunk($ids, 200) as $chunk) {
            foreach ($this->em->getRepository(Module::class)->findBy(['id' => $chunk]) as $module) {
                $s = $this->scorer->refresh($module);
                ++$bands[match (true) { $s < 25 => '0-24', $s < 50 => '25-49', $s < 75 => '50-74', default => '75-100' }];
            }
            $this->em->flush();
            $this->em->clear();
        }
        $io->table(['Score', 'Modules'], array_map(null, array_keys($bands), array_values($bands)));
        $io->success(sprintf('%d module(s) notés (Dolibarr actuel : %d).', \count($ids), $this->scorer->currentMajor()));

        return Command::SUCCESS;
    }
}

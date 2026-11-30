<?php

namespace App\Command;

use App\Analysis\AnalysisPipeline;
use App\Entity\Module;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs the analysis pipeline over the modules (RM3986): the steps read each module and the files its
 * repositories keep in the raw store (app:collect:docs, run before), the sinks store what they found —
 * hooks and triggers (RM3985), good practices of the code, links between classes of features and
 * hooks / triggers. Runs again without changing what did not change.
 */
#[AsCommand(name: 'app:analyse:modules', description: 'Analyse des modules : hooks et triggers, bonnes pratiques du code… (pipeline à étapes branchables).')]
final class AnalyseModulesCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly AnalysisPipeline $pipeline)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('module', null, InputOption::VALUE_REQUIRED, 'Un seul module (clé)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->writeln('Étapes : '.implode(', ', array_map(static fn ($c) => substr(strrchr($c, '\\'), 1), $this->pipeline->steps())));
        $qb = $this->em->getRepository(Module::class)->createQueryBuilder('m')->select('m.id')->where('m.core = false')->andWhere('m.forkOnly = false')->orderBy('m.id');
        if (null !== $input->getOption('module')) {
            $qb->andWhere('m.moduleKey = :k')->setParameter('k', $input->getOption('module'));
        }
        $ids = array_column($qb->getQuery()->getScalarResult(), 'id');
        $io->progressStart(\count($ids));
        $read = 0;
        foreach (array_chunk($ids, 100) as $chunk) {
            foreach ($this->em->getRepository(Module::class)->findBy(['id' => $chunk]) as $module) {
                $io->progressAdvance();
                null !== $this->pipeline->run($module) && ++$read;
            }
            $this->em->clear();
        }
        $io->progressFinish();
        $figures = ['modules lus' => $read] + $this->pipeline->finish();
        $io->table(array_keys($figures), [array_values($figures)]);

        return Command::SUCCESS;
    }
}

<?php

namespace App\Command;

use App\Entity\Module;
use App\Entity\StatusDecision;
use App\Quality\Activity;
use App\Quality\LifecycleResolver;
use App\Quality\QualityScorer;
use App\Quality\ReputationScorer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Recomputes, after a collection or at night: the lifecycle of every module (decisions of the
 * administrators applied again), its quality score and rating, then the score and the activity of
 * the editors and of the contributors (RM3941).
 */
#[AsCommand(name: 'app:quality:compute', description: 'Recalcule cycle de vie et score des modules, note et activité des éditeurs et contributeurs.')]
final class QualityComputeCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly QualityScorer $scorer,
        private readonly LifecycleResolver $lifecycle,
        private readonly ReputationScorer $reputation,
        private readonly \App\Quality\ScoreStore $store,
        private readonly \App\Search\FeatureSearch $featureSearch,
        private readonly \App\Repo\DoliModsIndex $dolimodsIndex,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $decisions = [];
        foreach ($this->em->getRepository(StatusDecision::class)->findBy(['targetType' => StatusDecision::MODULE, 'field' => 'lifecycle']) as $d) {
            $decisions[$d->getTargetKey()] = $d;
        }
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT id FROM module WHERE NOT core ORDER BY id');
        $bands = array_fill_keys(['0-24', '25-49', '50-74', '75-100'], 0);
        $lifecycles = [];
        $facts = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            foreach ($this->em->getRepository(Module::class)->findBy(['id' => $chunk]) as $module) {
                $decision = $decisions[$module->getModuleKey()] ?? null;
                $successor = null !== $decision?->getRelatedKey() ? $this->em->getRepository(Module::class)->findOneBy(['moduleKey' => $decision->getRelatedKey()]) : null;
                $status = $this->lifecycle->apply($module, $decision, $successor);
                $lifecycles[$status] = ($lifecycles[$status] ?? 0) + 1;
                $score = $this->scorer->refreshDetailed($module);
                $this->store->save($module->getId(), $score['criteria'], $score['total']); // RM3975
                $s = $score['total'];
                ++$bands[match (true) { $s < 25 => '0-24', $s < 50 => '25-49', $s < 75 => '50-74', default => '75-100' }];
                if (!$module->isTest() && !$module->isForkOnly()) {
                    $facts[$module->getId()] = ReputationScorer::contribution($score, $module);
                }
            }
            $this->em->flush();
            $this->em->clear();
        }
        $io->table(['Score', 'Modules'], array_map(null, array_keys($bands), array_values($bands)));
        $io->table(['Cycle de vie', 'Modules'], array_map(static fn ($k, $v) => [Activity::moduleLabel($k), $v], array_keys($lifecycles), array_values($lifecycles)));

        $actors = $this->reputation->run($facts);
        $this->featureSearch->refresh(); // the classes of features as they now are, for the search
        $counted = $this->em->getRepository(\App\Entity\Feature::class)->refreshCounts(); // RM3953
        $this->dolimodsIndex->write(); // the index for MMI DoliMods follows the modules as they now are (RM4299)
        $rows = [];
        foreach (Activity::ACTOR as $k => [$label]) {
            $rows[] = [$label, $actors['editors'][$k] ?? 0, $actors['people'][$k] ?? 0];
        }
        $io->table(['Activité', 'Éditeurs', 'Contributeurs'], $rows);
        $io->success(sprintf('%d module(s) notés (Dolibarr actuel : %d), éditeurs et contributeurs notés ; compteurs de %d fonctionnalité(s) mis à jour.', \count($ids), $this->scorer->currentMajor(), $counted));

        return Command::SUCCESS;
    }
}

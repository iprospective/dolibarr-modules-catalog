<?php

namespace App\Command;

use App\Docs\DocsApplier;
use App\Docs\DocsFetcher;
use App\Docs\RawStore;
use App\Entity\Module;
use App\Repository\ModuleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

/**
 * README and changelog of the modules (RM3947), in two steps:
 *  1. fetch: the documentation files of each repository go to the raw store (RAW_DIR), only when its
 *     commit changed since the last time (or never read); several repositories at once (--workers);
 *  2. apply: the modules take their README and changelog from the raw store, without network.
 * --offline does step 2 only: to process the store again after a change of the code.
 */
#[AsCommand(name: 'app:collect:docs', description: 'README et changelog des modules : dépôts relus s\'ils ont changé (magasin brut), puis appliqués aux modules.')]
final class CollectDocsCommand extends Command
{
    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly EntityManagerInterface $em,
        private readonly RawStore $store,
        private readonly DocsFetcher $fetcher,
        private readonly DocsApplier $applier,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('offline', null, InputOption::VALUE_NONE, 'Ne rien télécharger : retraiter le magasin brut')
            ->addOption('fetch-only', null, InputOption::VALUE_NONE, 'Télécharger seulement (sans toucher à la base)')
            ->addOption('workers', null, InputOption::VALUE_REQUIRED, 'Dépôts lus en parallèle (défaut : configuration)')
            ->addOption('shard', null, InputOption::VALUE_REQUIRED, 'Part i/n des dépôts (usage interne des workers)')
            ->addOption('older-than', null, InputOption::VALUE_REQUIRED, 'Ne revérifier que les dépôts vus il y a plus de N heures (défaut : configuration)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Relire même si le commit n\'a pas changé')
            ->addOption('module', null, InputOption::VALUE_REQUIRED, 'Un seul module (clé)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Au plus N dépôts (essai)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $repos = $this->repositories($input->getOption('module'));
        if (null !== $limit = $input->getOption('limit')) {
            $repos = \array_slice($repos, 0, (int) $limit, true);
        }

        if (!$input->getOption('offline')) {
            $workers = max(1, (int) ($input->getOption('workers') ?? \App\Account\AppSettings::value('docs_workers')));
            if (null !== $shard = $input->getOption('shard')) {
                [$i, $n] = array_map('intval', explode('/', $shard));
                $mine = array_filter(array_keys($repos), static fn ($url) => abs(crc32($url)) % $n === $i);
                $stats = $this->fetch(array_intersect_key($repos, array_flip($mine)), $input, null);
                $output->writeln(json_encode($stats));

                return Command::SUCCESS;
            }
            $io->section(sprintf('%d dépôt(s) à vérifier, %d en parallèle', \count($repos), $workers));
            $stats = 1 === $workers || \count($repos) < 20 ? $this->fetch($repos, $input, $io) : $this->fetchInWorkers($input, $workers, $io);
            $io->table(['Dépôts', 'Nombre'], [
                ['inchangés (même commit)', $stats['same']], ['vus récemment, pas revérifiés', $stats['recent']],
                ['lus', $stats['read']], ['illisibles', $stats['failed']], ['fichiers gardés', $stats['files']],
            ]);
        }
        if ($input->getOption('fetch-only')) {
            return Command::SUCCESS;
        }

        // 2. apply, from the store only
        $perRepo = [];
        foreach ($repos as $url => $info) {
            $perRepo[$url] = $info['modules'];
        }
        $with = $without = 0;
        $qb = $this->modules->createQueryBuilder('m')->where('m.core = false');
        if (null !== $key = $input->getOption('module')) {
            $qb->andWhere('m.moduleKey = :k')->setParameter('k', $key);
        }
        $n = 0;
        foreach ($qb->getQuery()->toIterable() as $module) {
            /** @var Module $module */
            if (DocsApplier::repositories($module)) {
                $this->applier->apply($module, $perRepo) ? ++$with : ++$without;
            }
            if (0 === ++$n % 200) {
                $this->em->flush();
                $this->em->clear();
            }
        }
        $this->em->flush();
        $io->success(sprintf('%d module(s) avec README ou changelog, %d module(s) à dépôt sans (magasin : %s).', $with, $without, $this->store->root()));

        return Command::SUCCESS;
    }

    /** @return array<string, array{roots: list<string>, modules: int}> clone URL => module folders */
    private function repositories(?string $key): array
    {
        $qb = $this->modules->createQueryBuilder('m')->leftJoin('m.sources', 's')->addSelect('s')->where('m.core = false');
        if (null !== $key) {
            $qb->andWhere('m.moduleKey = :k')->setParameter('k', $key);
        }
        $repos = [];
        foreach ($qb->getQuery()->getResult() as $module) {
            foreach (DocsApplier::repositories($module) as $url => $roots) {
                foreach ($roots as $root) {
                    $repos[$url]['roots'][$root] = true;
                }
            }
        }
        $this->em->clear();
        ksort($repos);

        return array_map(static fn ($r) => ['roots' => array_keys($r['roots']), 'modules' => \count($r['roots'])], $repos);
    }

    /** @param array<string, array{roots: list<string>, modules: int}> $repos */
    private function fetch(array $repos, InputInterface $input, ?SymfonyStyle $io): array
    {
        $stats = ['same' => 0, 'recent' => 0, 'read' => 0, 'failed' => 0, 'files' => 0];
        $olderThan = (int) ($input->getOption('older-than') ?? \App\Account\AppSettings::value('docs_recheck_hours')) * 3600;
        $force = (bool) $input->getOption('force');
        $io?->progressStart(\count($repos));
        foreach ($repos as $url => $info) {
            $io?->progressAdvance();
            $meta = $this->store->meta($url);
            // branches not read yet (RM3974): checked again, whatever the date
            if (null !== $meta && isset($meta['branches']) && !$force && $olderThan > 0 && time() - strtotime($meta['fetched_at']) < $olderThan) {
                ++$stats['recent'];
                continue;
            }
            $refs = $this->fetcher->refs($url);
            if (null !== $meta && !$force && null !== ($refs['head'] ?? null) && $refs['head'] === $meta['commit']) {
                $this->store->touch($url, $refs['branches']);
                ++$stats['same'];
                continue;
            }
            $result = $this->fetcher->fetch($url, $info['roots']);
            if (null === $result) {
                ++$stats['failed'];
                continue;
            }
            $this->store->save($url, $result['commit'], $result['files']);
            $this->store->touch($url, $refs['branches'] ?? []);
            ++$stats['read'];
            $stats['files'] += \count($result['files']);
        }
        $io?->progressFinish();

        return $stats;
    }

    /** The same command on a part of the repositories in each worker process; their figures added up. */
    private function fetchInWorkers(InputInterface $input, int $workers, SymfonyStyle $io): array
    {
        $console = \dirname(__DIR__, 2).'/bin/console';
        $processes = [];
        for ($i = 0; $i < $workers; ++$i) {
            $args = [\PHP_BINARY, $console, 'app:collect:docs', '--shard='.$i.'/'.$workers, '--no-ansi', '--older-than='.($input->getOption('older-than') ?? \App\Account\AppSettings::value('docs_recheck_hours'))];
            foreach (['force', 'module', 'limit'] as $opt) {
                $v = $input->getOption($opt);
                if (true === $v) {
                    $args[] = '--'.$opt;
                } elseif (\is_string($v)) {
                    $args[] = '--'.$opt.'='.$v;
                }
            }
            $process = new Process($args);
            $process->setTimeout(null);
            $process->start();
            $processes[] = $process;
        }
        $stats = ['same' => 0, 'recent' => 0, 'read' => 0, 'failed' => 0, 'files' => 0];
        foreach ($processes as $i => $process) {
            $process->wait();
            $last = json_decode(trim((string) strrchr("\n".trim($process->getOutput()), "\n")), true);
            if (!$process->isSuccessful() || !\is_array($last)) {
                $io->warning(sprintf('worker %d : %s', $i, trim($process->getErrorOutput()) ?: 'sortie illisible'));
                continue;
            }
            foreach ($stats as $k => $v) {
                $stats[$k] = $v + (int) ($last[$k] ?? 0);
            }
        }

        return $stats;
    }
}

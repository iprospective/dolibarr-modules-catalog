<?php

namespace App\Command;

use App\Code\CodeMirror;
use App\Entity\ModuleSource;
use App\Entity\SourceCode;
use App\Enum\SourceType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Fetches the code of the modules: each repository of a module of its own (not a fork) mirrored at its
 * last commit, then kept up to date (only what changed comes). A module that is a directory of a larger
 * repository gets only that directory. The template of modulebuilder, found in the copies of Dolibarr,
 * is left out.
 */
#[AsCommand(name: 'app:collect:code', description: 'Code des modules : miroir minimal des dépôts (dernier commit), mis à jour.')]
final class CollectCodeCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly CodeMirror $mirror)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de dépôts traités')
            ->addOption('repository', null, InputOption::VALUE_REQUIRED, 'Un seul dépôt (son URL GitHub)')
            ->addOption('new-only', null, InputOption::VALUE_NONE, 'Seulement les dépôts pas encore récupérés');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        /** @var array<string, array<string, list<ModuleSource>>> $repos url => directory => sources */
        $repos = [];
        foreach ($this->em->getRepository(ModuleSource::class)->findBy(['type' => SourceType::Github]) as $source) {
            if ($source->isFork() || $source->getModule()->isCore()) {
                continue;
            }
            [$url, $descriptor] = array_pad(explode('#', $source->getReference(), 2), 2, '');
            $root = '' !== $descriptor ? \dirname($descriptor, 3) : '';
            $root = '.' === $root ? '' : $root;
            if (str_contains($root, 'modulebuilder/template') || null === $this->mirror->dir($url)) {
                continue;
            }
            $repos[$url][$root][] = $source;
        }
        if (null !== ($only = $input->getOption('repository'))) {
            $repos = array_intersect_key($repos, [rtrim($only, '/') => true]);
        }
        if ($input->getOption('new-only')) {
            $repos = array_filter($repos, fn ($url) => !$this->mirror->has($url), \ARRAY_FILTER_USE_KEY);
        }
        if (null !== $input->getOption('limit')) {
            $repos = \array_slice($repos, 0, (int) $input->getOption('limit'), true);
        }

        $existing = [];
        foreach ($this->em->getRepository(SourceCode::class)->findAll() as $code) {
            $existing[$code->getSource()->getId()] = $code;
        }
        $stats = ['dépôts' => 0, 'nouveaux' => 0, 'mis à jour' => 0, 'inchangés' => 0, 'erreurs' => 0];
        $io->progressStart(\count($repos));
        $n = 0;
        foreach ($repos as $url => $roots) {
            $io->progressAdvance();
            ++$stats['dépôts'];
            $new = !$this->mirror->has($url);
            $error = null;
            try {
                $sync = $this->mirror->sync($url, array_map('strval', array_keys($roots)));
                ++$stats[$new ? 'nouveaux' : ($sync['changed'] ? 'mis à jour' : 'inchangés')];
            } catch (\Throwable $e) {
                $sync = null;
                $error = trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? '');
                ++$stats['erreurs'];
            }
            foreach ($roots as $root => $sources) {
                $files = [];
                if (null !== $sync) {
                    try {
                        $files = $this->mirror->files($url, (string) $root);
                    } catch (\Throwable $e) {
                        $error = trim(preg_replace('/\s+/', ' ', $e->getMessage()) ?? '');
                    }
                }
                foreach ($sources as $source) {
                    $code = $existing[$source->getId()] ?? null;
                    if (null === $code) {
                        $code = new SourceCode($source, $url, (string) $root);
                        $this->em->persist($code);
                        $existing[$source->getId()] = $code;
                    }
                    // a failure keeps what was read before (the mirror is still there)
                    $code->record($sync['commit'] ?? $code->getCommit(), $sync['committed_at'] ?? $code->getCommittedAt(),
                        null !== $sync ? \count($files) : $code->getFiles(), null !== $sync ? array_sum(array_column($files, 'size')) : $code->getBytes(),
                        $error, $url, (string) $root);
                }
            }
            if (0 === ++$n % 50) {
                $this->em->flush();
            }
        }
        $this->em->flush();
        $io->progressFinish();
        $io->definitionList(...array_map(static fn ($k, $v) => [ucfirst($k) => $v], array_keys($stats), $stats));
        $io->success('Code des modules récupéré.');

        return Command::SUCCESS;
    }
}

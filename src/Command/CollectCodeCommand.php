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
 * Fetches the code of the modules: each repository of a module mirrored with its history, then kept up
 * to date (only what changed comes). A module that is a directory of a larger repository gets only that
 * directory. The template of modulebuilder, found in the copies of Dolibarr, is left out.
 *
 * The forks (RM4121) go into the mirror of their family — the repository they come from, followed up
 * the chain of forks — each one a remote of it: their family is noted first (forks.json), the mirror a
 * fork had of its own is removed once it is there, and how far each one is ahead of or behind its
 * origin is recorded.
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
            if ($source->getModule()->isCore()) {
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
        $this->mirror->setFamilies($this->families());
        // the family first, then its forks (they share its history)
        uksort($repos, fn ($a, $b) => [null !== $this->mirror->familyOf($a), $a] <=> [null !== $this->mirror->familyOf($b), $b]);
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
        $stats = ['dépôts' => 0, 'nouveaux' => 0, 'mis à jour' => 0, 'inchangés' => 0, 'erreurs' => 0, 'forks regroupés' => 0];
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
                // a fork now in its family: the mirror it had of its own goes
                if (null !== $this->mirror->familyOf($url) && null !== ($own = $this->mirror->ownDir($url)) && is_dir($own) && $own !== $this->mirror->dir($url)) {
                    (new \Symfony\Component\Process\Process(['rm', '-rf', '--', $own]))->run();
                    ++$stats['forks regroupés'];
                }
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
                    if (null !== $sync) {
                        $code->setDivergence($this->mirror->divergence($url));
                    }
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

    /**
     * The repository each fork comes from, up the chain of forks (a fork of a fork belongs to the family
     * of the first one), from what GitHub said of them (fork_parent: « owner/repo »).
     *
     * @return array<string, string> fork URL => URL of the repository of its family
     */
    private function families(): array
    {
        $parent = [];
        foreach ($this->em->getConnection()->fetchAllAssociative("SELECT DISTINCT split_part(reference, '#', 1) AS url, payload::json->>'fork_parent' AS parent FROM module_source WHERE type = 'github' AND payload::json->>'fork_parent' IS NOT NULL") as $r) {
            $parent[strtolower(rtrim($r['url'], '/'))] = 'https://github.com/'.trim((string) $r['parent'], '/');
        }
        $out = [];
        foreach ($parent as $fork => $p) {
            $root = $p;
            for ($i = 0; $i < 10 && isset($parent[strtolower($root)]); ++$i) {
                $root = $parent[strtolower($root)];
            }
            $out[$fork] = $root;
        }

        return $out;
    }
}

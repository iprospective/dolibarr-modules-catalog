<?php

namespace App\Command;

use App\Entity\ModuleContribution;
use App\Entity\Module;
use App\Enum\SourceType;
use App\Github\GitHistoryReader;
use App\Repository\PersonRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Collects who committed on each module, from the git history of its
 * repository (GitHub module repositories, local checkouts), restricted to the
 * module directory when a repository holds several modules. Also creates the
 * people known as authors of core PRs / issues (GitHub login).
 */
#[AsCommand(name: 'app:collect:contributors', description: 'Contributeurs : committers des dépôts de modules (historique git) + auteurs des PR/tickets du cœur.')]
final class CollectContributorsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PersonRepository $people,
        private readonly GitHistoryReader $history,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de dépôts lus')
            ->addOption('skip-history', null, InputOption::VALUE_NONE, 'Ne créer que les auteurs du cœur (pas de lecture git)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $cache = [];

        // 1. core authors (logins are already on the items)
        $logins = $this->em->createQuery('SELECT DISTINCT p.authorLogin FROM App\Entity\CoreProposal p WHERE p.authorLogin IS NOT NULL')->getSingleColumnResult();
        foreach ($logins as $i => $login) {
            if (preg_match('/\[bot\]|dependabot/i', $login)) {
                continue;
            }
            $this->people->resolve($login, $login, $cache);
            if (0 === $i % 1000) {
                $this->em->flush();
            }
        }
        $this->em->flush();
        $io->writeln(sprintf('%d auteur(s) de PR / tickets du cœur.', count($logins)));
        if ($input->getOption('skip-history')) {
            return Command::SUCCESS;
        }

        // 2. repositories → modules with the directory of each module
        /** @var array<string, array<string, Module[]>> $repos repo => path => modules */
        $repos = [];
        foreach ($this->em->getRepository(Module::class)->findBy(['core' => false]) as $module) {
            foreach ($module->getSources() as $source) {
                if (SourceType::Github === $source->getType()) {
                    [$url, $descriptor] = array_pad(explode('#', $source->getReference(), 2), 2, '');
                    $root = '' !== $descriptor ? \dirname($descriptor, 3) : '';
                    $repos[$url.'.git'][('.' === $root ? '' : $root)][] = $module;
                } elseif (SourceType::Local === $source->getType()) {
                    $root = \dirname($source->getReference(), 3);
                    if (is_dir($root)) {
                        $repos[$root][''][] = $module;
                    }
                }
            }
        }
        if (null !== $input->getOption('limit')) {
            $repos = array_slice($repos, 0, (int) $input->getOption('limit'), true);
        }

        $stats = ['repos' => 0, 'errors' => 0, 'contributions' => 0];
        $contributions = [];
        $seen = [];
        $io->progressStart(count($repos));
        foreach ($repos as $repo => $paths) {
            $io->progressAdvance();
            try {
                $authorsByPath = $this->history->authors($repo, array_keys($paths));
            } catch (\Throwable $e) {
                ++$stats['errors'];
                continue;
            } finally {
                $this->history->cleanup();
            }
            ++$stats['repos'];
            foreach ($paths as $path => $modules) {
                foreach ($authorsByPath[$path] ?? [] as $a) {
                    $person = $this->people->resolve($a['login'], $a['name'], $cache);
                    foreach (array_unique($modules, SORT_REGULAR) as $module) {
                        // a module may be reached through two repositories (local checkout + GitHub) with the
                        // same history: one contribution per person × module, the larger count wins
                        $key = spl_object_id($person).':'.spl_object_id($module);
                        $contribution = $contributions[$key]
                            ?? (null === $person->getId() ? null : $this->em->getRepository(ModuleContribution::class)->findOneBy(['person' => $person, 'module' => $module]));
                        if (null === $contribution) {
                            $contribution = new ModuleContribution($person, $module);
                            $this->em->persist($contribution);
                        } elseif (isset($seen[$key]) && $contribution->getCommits() >= $a['commits']) {
                            continue;
                        }
                        $contributions[$key] = $contribution;
                        $seen[$key] = true;
                        $contribution->record($a['commits'], new \DateTimeImmutable($a['first']), new \DateTimeImmutable($a['last']));
                        ++$stats['contributions'];
                    }
                }
            }
            $this->em->flush();
        }
        $io->progressFinish();
        $io->definitionList(
            ['Dépôts lus' => $stats['repos']],
            ['… en erreur' => $stats['errors']],
            ['Contributions (personne × module)' => $stats['contributions']],
            ['Personnes connues' => $this->people->count([])],
        );
        $io->success('Collecte des contributeurs terminée.');

        return Command::SUCCESS;
    }
}

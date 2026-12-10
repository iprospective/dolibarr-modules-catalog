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
        private readonly \App\Contributor\CommitEmails $emails,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de dépôts lus')
            ->addOption('skip-history', null, InputOption::VALUE_NONE, 'Ne créer que les auteurs du cœur (pas de lecture git)')
            ->addOption('core-history', null, InputOption::VALUE_NONE, 'Lire aussi l\'historique git du cœur (auteurs et adresses des commits de Dolibarr)')
            ->addOption('only-core', null, InputOption::VALUE_NONE, 'Ne lire que l\'historique git du cœur (pas les dépôts des modules)');
    }

    private const CORE_REPOSITORY = 'https://github.com/Dolibarr/dolibarr.git';

    /**
     * The person behind an author: the one an address of its commits is already tied to, else by its
     * login or its name. A name that is an address keeps only what comes before the @.
     *
     * @param array{login: ?string, name: string, emails: array<string, mixed>} $a
     */
    private function person(array $a, array &$cache): \App\Entity\Person
    {
        if (null === $a['login'] && null !== ($id = $this->emails->personId($a['emails'])) && null !== ($p = $this->people->find($id))) {
            return $p;
        }
        $person = $this->people->resolve($a['login'], $a['name'], $cache);
        if (str_contains($person->getName(), '@')) {
            $person->setName(GitHistoryReader::cleanName($person->getName()));
        }

        return $person;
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

        if ($input->getOption('only-core')) {
            $input->setOption('core-history', true);
            $input->setOption('limit', '0');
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
                    // the checkout may hold several modules (or be a whole Dolibarr): its history is read
                    // from the top of the repository, restricted to the directory of the module
                    $root = \dirname($source->getReference(), 3);
                    if (is_dir($root)) {
                        [$top, $path] = GitHistoryReader::splitLocal($root);
                        $repos[$top][$path][] = $module;
                    }
                }
            }
        }
        if (null !== $input->getOption('limit')) {
            $repos = array_slice($repos, 0, (int) $input->getOption('limit'), true);
        }

        $stats = ['repos' => 0, 'errors' => 0, 'contributions' => 0, 'core' => 0];
        $contributions = [];
        $seen = [];
        /** @var array<int, Module> $read the modules whose history was read; $failed those with a repository unread */
        $read = $failed = [];
        /** @var array<int, list<\App\Entity\Person>> $authors module id => the people found in this run */
        $authors = [];
        $io->progressStart(count($repos));
        foreach ($repos as $repo => $paths) {
            $io->progressAdvance();
            try {
                $authorsByPath = $this->history->authors($repo, array_keys($paths));
            } catch (\Throwable $e) {
                ++$stats['errors'];
                foreach ($paths as $modules) {
                    foreach ($modules as $module) {
                        $failed[$module->getId()] = true;
                    }
                }
                continue;
            } finally {
                $this->history->cleanup();
            }
            ++$stats['repos'];
            foreach ($paths as $path => $modules) {
                foreach ($modules as $module) {
                    $read[$module->getId()] = $module;
                }
                foreach ($authorsByPath[$path] ?? [] as $a) {
                    $person = $this->person($a, $cache);
                    foreach (array_unique($modules, SORT_REGULAR) as $module) {
                        $authors[$module->getId()][] = $person;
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
                        $this->emails->add($person, $a['emails'], $module->getModuleKey());
                    }
                }
            }
            $this->em->flush();
            $stats['months'] = ($stats['months'] ?? 0) + $this->emails->flush();
        }
        $io->progressFinish();
        // what an earlier collection counted for someone no longer found in the history of a module goes
        // (an history once read too wide: the whole repository instead of the directory of the module)
        $stats['pruned'] = 0;
        // (not on a partial run: a module may have a repository left out)
        foreach (null !== $input->getOption('limit') ? [] : array_diff_key($read, $failed) as $id => $module) {
            $keep = array_values(array_unique(array_map(static fn ($p) => (int) $p->getId(), $authors[$id] ?? [])));
            $stats['pruned'] += $this->em->getConnection()->executeStatement(
                'DELETE FROM module_contribution WHERE module_id = ?'.([] === $keep ? '' : ' AND person_id NOT IN (?)'),
                [] === $keep ? [$id] : [$id, $keep],
                [] === $keep ? [] : [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ArrayParameterType::INTEGER]
            );
        }
        // 3. the history of the core (RM4009): who committed in Dolibarr itself, with which address
        if ($input->getOption('core-history')) {
            $io->writeln('Historique du cœur…');
            try {
                foreach ($this->history->authors(self::CORE_REPOSITORY, [''], false)[''] ?? [] as $a) {
                    $this->emails->add($this->person($a, $cache), $a['emails'], \App\Contributor\CommitEmails::CORE);
                    ++$stats['core'];
                }
                $this->em->flush();
                $stats['months'] = ($stats['months'] ?? 0) + $this->emails->flush();
            } finally {
                $this->history->cleanup();
            }
        }
        $io->definitionList(
            ['Auteurs de commits du cœur' => $stats['core']],
            ['Adresses × périmètre × mois' => $stats['months'] ?? 0],
            ['Dépôts lus' => $stats['repos']],
            ['… en erreur' => $stats['errors']],
            ['Contributions (personne × module)' => $stats['contributions']],
            ['… périmées, retirées' => $stats['pruned']],
            ['Personnes connues' => $this->people->count([])],
        );
        $io->success('Collecte des contributeurs terminée.');

        return Command::SUCCESS;
    }
}

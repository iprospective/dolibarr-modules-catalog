<?php

namespace App\Command;

use App\Entity\Person;
use App\Github\GithubClient;
use App\People\PeopleLinker;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * RM3976: for each commit name without account, asks GitHub which account it ties those commits to
 * (in a repository where they were made). One account only, else nothing: never a likeness of names.
 * Then every account goes to its person (PeopleLinker).
 */
#[AsCommand(name: 'app:people:link-github', description: 'Noms de commit sans compte : le compte GitHub auquel GitHub les rattache, puis regroupement des comptes par personne.')]
final class PeopleLinkGithubCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly GithubClient $github,
        private readonly PeopleLinker $linker,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Redemander aussi les noms déjà vérifiés')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Au plus N noms (essai)')
            ->addOption('link-only', null, InputOption::VALUE_NONE, 'Sans interroger GitHub : seulement regrouper les comptes');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $stats = ['rattachés' => 0, 'sans compte' => 0, 'ambigus' => 0, 'sans dépôt GitHub' => 0, 'erreurs' => 0];
        if (!$input->getOption('link-only')) {
            $db = $this->em->getConnection();
            // the GitHub repositories where each name made the most commits (3 at most: GitHub does not
            // search every repository — archived copies, forks), then the core of Dolibarr
            $rows = $db->fetchAllAssociative(<<<'SQL'
                SELECT p.id, p.name, (array_agg(DISTINCT r.repo) FILTER (WHERE r.repo IS NOT NULL))[1:3] IS NOT NULL AS has,
                       string_agg(r.repo, ' ' ORDER BY r.commits DESC) AS repos
                FROM person p JOIN LATERAL (
                    SELECT substring(s.reference from '^https://github\.com/([^/#]+/[^/#]+)') AS repo, MAX(c.commits) AS commits
                    FROM module_contribution c JOIN module_source s ON s.module_id = c.module_id AND s.type = 'github'
                    WHERE c.person_id = p.id GROUP BY 1 ORDER BY 2 DESC LIMIT 3
                ) r ON true
                WHERE p.login IS NULL AND (p.linked_checked_at IS NULL OR :force)
                GROUP BY p.id, p.name ORDER BY p.id
                SQL, ['force' => $input->getOption('force') ? 'true' : 'false']);
            $stats['sans dépôt GitHub'] = (int) $db->fetchOne('SELECT COUNT(*) FROM person p WHERE p.login IS NULL AND (p.linked_checked_at IS NULL OR :force)', ['force' => $input->getOption('force') ? 'true' : 'false']) - \count($rows);
            if (null !== $input->getOption('limit')) {
                $rows = \array_slice($rows, 0, (int) $input->getOption('limit'));
            }
            $io->progressStart(\count($rows));
            $today = new \DateTimeImmutable('today');
            foreach (array_chunk($rows, 50) as $chunk) {
                $people = [];
                foreach ($this->em->getRepository(Person::class)->findBy(['id' => array_column($chunk, 'id')]) as $p) {
                    $people[$p->getId()] = $p;
                }
                foreach ($chunk as $r) {
                    $io->progressAdvance();
                    $logins = [];
                    try {
                        foreach ([...array_filter(explode(' ', (string) $r['repos'])), 'Dolibarr/dolibarr'] as $repo) {
                            if ([] !== ($logins = $this->github->commitAccounts($repo, $r['name']))) {
                                break;
                            }
                        }
                    } catch (\RuntimeException) {
                        ++$stats['erreurs'];
                        continue; // asked again next time
                    }
                    $one = 1 === \count($logins) ? array_key_first($logins) : null;
                    $people[$r['id']]->setLinked($one, $today);
                    ++$stats[null !== $one ? 'rattachés' : ([] === $logins ? 'sans compte' : 'ambigus')];
                }
                $this->em->flush();
                $this->em->clear();
            }
            $io->progressFinish();
        }
        $linked = $this->linker->run();
        $io->table(['', 'noms'], array_map(null, array_keys($stats), array_values($stats)));
        $io->success(sprintf('%d compte(s) rattaché(s) à une autre personne (%d changement(s)).', $linked['accounts'], $linked['changed']));

        return Command::SUCCESS;
    }
}

<?php

namespace App\Command;

use App\Entity\Person;
use App\Github\GithubClient;
use App\People\PeopleLinker;
use App\Repository\PersonRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The GitHub account of each address that signed commits (RM4009): GitHub ties a commit to an account
 * by its address. Asked once per address (again after --recheck days); an author known by its name only
 * is then tied to that account (person.linked_login, App\People\PeopleLinker), the account created when
 * it is not known yet.
 */
#[AsCommand(name: 'app:contributors:email-accounts', description: 'Retrouve le compte GitHub de chaque adresse de commit et y rattache les auteurs connus par leur seul nom.')]
final class ContributorsEmailAccountsCommand extends Command
{
    public function __construct(
        private readonly Connection $db,
        private readonly GithubClient $github,
        private readonly PersonRepository $people,
        private readonly EntityManagerInterface $em,
        private readonly PeopleLinker $linker,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal d\'adresses demandées')
            ->addOption('recheck', null, InputOption::VALUE_REQUIRED, 'Redemander une adresse sans compte après ce nombre de jours', '180');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->github->hasToken()) {
            $io->error('GITHUB_TOKEN manquant : la recherche de commits l\'exige.');

            return Command::FAILURE;
        }
        $sql = "SELECT e.id, e.email, e.person_id, p.login AS person_login FROM person_email e JOIN person p ON p.id = e.person_id
                WHERE e.login_checked_at IS NULL OR (e.login IS NULL AND e.login_checked_at < CURRENT_DATE - (?::int * INTERVAL '1 day'))
                ORDER BY e.commits DESC";
        $rows = $this->db->fetchAllAssociative($sql, [(int) $input->getOption('recheck')]);
        if (null !== $input->getOption('limit')) {
            $rows = \array_slice($rows, 0, (int) $input->getOption('limit'));
        }
        $found = $linked = 0;
        $cache = [];
        $io->progressStart(\count($rows));
        foreach ($rows as $r) {
            $io->progressAdvance();
            try {
                $login = $this->github->emailAccount($r['email']);
            } catch (\Throwable $e) {
                $io->warning($e->getMessage());
                break;
            }
            $this->db->update('person_email', ['login' => $login, 'login_checked_at' => date('Y-m-d')], ['id' => $r['id']]);
            if (null === $login) {
                continue;
            }
            ++$found;
            // the author known by its name only: an account of that GitHub user
            if (null === $r['person_login']) {
                $account = $this->people->resolve($login, $login, $cache); // created when not known yet
                $this->em->flush();
                if ($account->getId() !== (int) $r['person_id']) {
                    $linked += $this->db->executeStatement('UPDATE person SET linked_login = ?, linked_checked_at = CURRENT_DATE WHERE id = ? AND login IS NULL AND linked_login IS DISTINCT FROM ?', [$login, $r['person_id'], $login]);
                }
            }
        }
        $io->progressFinish();
        $result = $this->linker->run();
        $io->definitionList(
            ['Adresses demandées' => \count($rows)],
            ['… avec un compte GitHub' => $found],
            ['Auteurs rattachés à un compte' => $linked],
            ['Comptes d\'une autre personne (total)' => $result['accounts']],
        );

        return Command::SUCCESS;
    }
}

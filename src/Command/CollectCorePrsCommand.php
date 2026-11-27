<?php

namespace App\Command;

use App\Entity\CoreProposal;
use App\Github\GithubClient;
use App\Repository\CoreProposalRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Collects the pull requests of Dolibarr's core that were NOT merged (open, or
 * closed without merge). The search API returns at most 1000 results per
 * query, so the period is split until each slice fits.
 */
#[AsCommand(name: 'app:collect:core-prs', description: 'Collecte les PR non mergées du cœur de Dolibarr (ouvertes + fermées sans merge).')]
final class CollectCorePrsCommand extends Command
{
    private const MAX_PER_QUERY = 1000;

    public function __construct(
        private readonly GithubClient $github,
        private readonly CoreProposalRepository $proposals,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('repo', null, InputOption::VALUE_REQUIRED, 'Dépôt du cœur', 'Dolibarr/dolibarr')
            ->addOption('since', null, InputOption::VALUE_REQUIRED, 'Date de création minimale (AAAA-MM-JJ)', '2010-01-01')
            ->addOption('until', null, InputOption::VALUE_REQUIRED, 'Date de création maximale (AAAA-MM-JJ)', 'today');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $repo = (string) $input->getOption('repo');
        $since = new \DateTimeImmutable((string) $input->getOption('since'));
        $until = new \DateTimeImmutable((string) $input->getOption('until'));

        $stats = ['created' => 0, 'updated' => 0];
        foreach ([CoreProposal::STATE_OPEN => 'is:open', CoreProposal::STATE_CLOSED_UNMERGED => 'is:closed is:unmerged'] as $state => $filter) {
            $base = sprintf('repo:%s is:pr %s', $repo, $filter);
            foreach ($this->slices($base, $since, $until) as [$from, $to]) {
                $query = sprintf('%s created:%s..%s', $base, $from->format('Y-m-d'), $to->format('Y-m-d'));
                foreach ($this->github->search('issues', $query) as $item) {
                    $this->upsert($repo, $state, $item, $stats);
                }
                $this->em->flush();
                $this->em->clear();
                if ($output->isVerbose()) {
                    $io->writeln(sprintf('  %s %s..%s', $state, $from->format('Y-m-d'), $to->format('Y-m-d')));
                }
            }
        }

        $io->definitionList(
            ['PR créées' => $stats['created']],
            ['PR mises à jour' => $stats['updated']],
            ['Total non mergées' => $this->proposals->countBy(null, false)],
            ['… dont nouvelles fonctionnalités' => $this->proposals->countBy(null, true)],
        );
        $io->success('Collecte des PR du cœur terminée.');

        return Command::SUCCESS;
    }

    /**
     * Splits [from, to] in halves until each slice has at most 1000 results.
     *
     * @return iterable<array{\DateTimeImmutable, \DateTimeImmutable}>
     */
    private function slices(string $base, \DateTimeImmutable $from, \DateTimeImmutable $to): iterable
    {
        $count = $this->github->totalCount('issues', sprintf('%s created:%s..%s', $base, $from->format('Y-m-d'), $to->format('Y-m-d')));
        if (0 === $count) {
            return;
        }
        $days = (int) $from->diff($to)->days;
        if ($count <= self::MAX_PER_QUERY || $days < 1) {
            yield [$from, $to];

            return;
        }
        $middle = $from->modify(sprintf('+%d days', intdiv($days, 2)));
        yield from $this->slices($base, $from, $middle);
        yield from $this->slices($base, $middle->modify('+1 day'), $to);
    }

    private function upsert(string $repo, string $state, array $item, array &$stats): void
    {
        $number = (int) $item['number'];
        $proposal = $this->proposals->findOneBy(['repository' => $repo, 'number' => $number]);
        if (null === $proposal) {
            $proposal = new CoreProposal($repo, $number);
            $this->em->persist($proposal);
            ++$stats['created'];
        } else {
            ++$stats['updated'];
        }
        $labels = array_values(array_filter(array_map(static fn ($l) => is_array($l) ? ($l['name'] ?? null) : $l, $item['labels'] ?? [])));
        $proposal->setTitle((string) $item['title'])
            ->setAuthorLogin($item['user']['login'] ?? null)
            ->setState($state)
            ->setLabels($labels)
            ->setFeatureLike(CoreProposal::isFeatureTitle((string) $item['title'], $labels))
            ->setComments((int) ($item['comments'] ?? 0))
            ->setCreatedAt(new \DateTimeImmutable((string) $item['created_at']))
            ->setClosedAt(isset($item['closed_at']) ? new \DateTimeImmutable((string) $item['closed_at']) : null)
            ->setUrl((string) ($item['html_url'] ?? ''));
    }
}

<?php

namespace App\Command;

use App\Github\GithubClient;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The public download counts of the modules (RM4009), kept in the payload of their sources
 * (downloads, downloads_at): the files attached to the releases of a GitHub repository, the files of
 * a SourceForge project. Neither the Dolistore (its API nor its pages) nor the other forges publish
 * any. A repository holding several modules is left aside: its downloads cannot be shared out.
 */
#[AsCommand(name: 'app:collect:downloads', description: 'Collecte les téléchargements publics des modules (fichiers des versions GitHub, SourceForge).')]
final class CollectDownloadsCommand extends Command
{
    public function __construct(private readonly Connection $db, private readonly GithubClient $github, private readonly HttpClientInterface $http)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Au plus N dépôts (essai)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        // the repositories of one module only, forks aside
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT s.id, s.type, s.payload->>'forge' AS forge, split_part(s.reference, '#', 1) AS repo
            FROM module_source s
            WHERE (s.type = 'github' OR (s.type = 'forge' AND s.payload->>'forge' = 'sourceforge'))
              AND COALESCE(s.payload->>'fork', '') NOT IN ('1', 'true')
              AND (SELECT COUNT(DISTINCT o.module_id) FROM module_source o WHERE split_part(o.reference, '#', 1) = split_part(s.reference, '#', 1)) = 1
            ORDER BY s.id
            SQL);
        if (null !== $input->getOption('limit')) {
            $rows = \array_slice($rows, 0, (int) $input->getOption('limit'));
        }
        $found = $with = 0;
        $io->progressStart(\count($rows));
        foreach ($rows as $r) {
            $io->progressAdvance();
            $n = match (true) {
                'github' === $r['type'] && preg_match('~github\.com/([^/]+/[^/?]+)~i', $r['repo'], $m) => $this->github->releaseDownloads(preg_replace('/\.git$/', '', $m[1])),
                'sourceforge' === $r['forge'] && preg_match('#sourceforge\.net/projects/([^/]+)#i', $r['repo'], $m) => $this->sourceforge($m[1]),
                default => null,
            };
            if (null === $n) {
                continue;
            }
            ++$found;
            $n > 0 && ++$with;
            $this->db->executeStatement("UPDATE module_source SET payload = (payload::jsonb || jsonb_build_object('downloads', ?::int, 'downloads_at', ?::text))::json WHERE id = ?", [$n, date('Y-m-d'), $r['id']]);
        }
        $io->progressFinish();
        $io->definitionList(['Dépôts lus' => $found], ['… avec des téléchargements' => $with]);

        return Command::SUCCESS;
    }

    /** The downloads of the files of a SourceForge project, since its beginning. */
    private function sourceforge(string $project): ?int
    {
        try {
            $data = $this->http->request('GET', 'https://sourceforge.net/projects/'.rawurlencode($project).'/files/stats/json', [
                'query' => ['start_date' => '2000-01-01', 'end_date' => date('Y-m-d')], 'timeout' => 30,
                'headers' => ['User-Agent' => 'doli-modules-catalog (+https://dolibarr-modules.iprospective.fr)'],
            ])->toArray();

            return (int) ($data['total'] ?? 0);
        } catch (\Throwable) {
            return null;
        }
    }
}

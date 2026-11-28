<?php

namespace App\Command;

use Doctrine\ORM\EntityManagerInterface;
use App\Catalog\ModuleCatalogUpdater;
use App\Dolibarr\DescriptorParser;
use App\Dolibarr\FeaturesManifestParser;
use App\Enum\SourceType;
use App\Github\GithubClient;
use App\Github\RepositoryFetcher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Discovers Dolibarr module repositories on GitHub (search API) and reads their
 * descriptors through a partial git clone (no API quota, nothing executed).
 */
#[AsCommand(name: 'app:collect:github', description: 'Collecte les modules Dolibarr publiés sur GitHub (recherche + lecture des descripteurs).')]
final class CollectGithubCommand extends Command
{
    /**
     * The search API returns at most 1000 results per query: each query is split by creation
     * date until every slice fits (GithubClient::searchComplete), so nothing is lost silently.
     */
    public const DEFAULT_QUERIES = [
        'topic:dolibarr-module',
        'topic:dolibarr-modules',
        'topic:dolibarr-plugin',
        'topic:dolibarr fork:false',
        'dolibarr module in:name,description fork:false',
        'dolibarr in:name fork:false',
        // a module does not always say "module", nor "dolibarr" in its name: its README usually does
        'dolibarr in:name,description,readme fork:false',
    ];
    private const FIRST_DAY = '2008-01-01';

    public function __construct(
        private readonly GithubClient $github,
        private readonly RepositoryFetcher $fetcher,
        private readonly DescriptorParser $parser,
        private readonly FeaturesManifestParser $manifestParser,
        private readonly ModuleCatalogUpdater $updater,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('query', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Requête(s) de recherche GitHub (défaut : jeu standard)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de dépôts à lire')
            ->addOption('skip-known', null, InputOption::VALUE_NONE, 'Ne pas relire les dépôts déjà connus du catalogue')
            ->addOption('owners', null, InputOption::VALUE_NONE, 'Lire aussi tous les dépôts des comptes qui publient déjà un module (jeton GitHub conseillé)')
            ->addOption('forks', null, InputOption::VALUE_NONE, 'Lire aussi les forks des dépôts de modules qui ont des commits propres (jeton GitHub conseillé)')
            ->addOption('include-forks', null, InputOption::VALUE_NONE, 'Garder les forks trouvés par la recherche (sinon seuls --forks les lit, tagués)')
            ->addOption('max-size-mb', null, InputOption::VALUE_REQUIRED, 'Ignorer les dépôts plus gros (copies de Dolibarr…)', '300')
            ->addOption('discover-only', null, InputOption::VALUE_NONE, 'Lister les dépôts sans les lire');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $queries = $input->getOption('query') ?: self::DEFAULT_QUERIES;
        $maxSizeKb = (int) $input->getOption('max-size-mb') * 1024;
        if (($input->getOption('owners') || $input->getOption('forks')) && !$this->github->hasToken()) {
            $io->warning('Sans GITHUB_TOKEN, l\'API GitHub est limitée à 60 appels par heure : --owners / --forks seront très lents (export GITHUB_TOKEN=$(gh auth token)).');
        }
        $known = $this->knownRepositories();

        // 1. discovery (search, split by creation date)
        $repos = [];
        $skipped = ['fork' => 0, 'too_big' => 0, 'dolibarr_itself' => 0, 'known' => 0];
        $truncated = [];
        $from = new \DateTimeImmutable(self::FIRST_DAY);
        $to = new \DateTimeImmutable('today');
        foreach ($queries as $query) {
            $n = 0;
            foreach ($this->github->searchComplete('repositories', $query, $from, $to, $truncated) as $repo) {
                ++$n;
                $this->consider($repo, $repos, $skipped, $maxSizeKb, $known, $input);
            }
            $io->writeln(sprintf('« %s » : %d résultat(s) lus', $query, $n));
        }
        foreach ($truncated as $t) {
            $io->warning('Requête tronquée à 1000 résultats (un seul jour au-delà du plafond) : '.$t);
        }
        ksort($repos);
        $io->writeln(sprintf('%d dépôt(s) retenu(s) ; écartés : %d fork(s), %d trop gros, %d copie(s) de Dolibarr, %d déjà connus.', count($repos), $skipped['fork'], $skipped['too_big'], $skipped['dolibarr_itself'], $skipped['known']));
        if ($input->getOption('discover-only')) {
            return Command::SUCCESS;
        }
        if (null !== $input->getOption('limit')) {
            $repos = array_slice($repos, 0, (int) $input->getOption('limit'), true);
        }

        // 2. read descriptors
        $stats = ['repos_with_modules' => 0, 'repos_without' => 0, 'errors' => 0, 'created' => 0, 'updated' => 0, 'core_ignored' => 0, 'features' => 0, 'forks' => 0];
        $this->readAll($repos, $stats, $io, $output);

        // 3. every repository of the accounts that publish modules
        if ($input->getOption('owners')) {
            $owners = array_keys($this->knownRepositories(true));
            $more = [];
            $io->writeln(sprintf('Comptes publiant au moins un module : %d', count($owners)));
            foreach ($owners as $owner) {
                try {
                    foreach ($this->github->ownerRepositories($owner) as $repo) {
                        $this->consider($repo, $more, $skipped, $maxSizeKb, [], $input);
                    }
                } catch (\Throwable $e) {
                    ++$stats['errors'];
                }
            }
            $more = array_diff_key($more, $this->knownRepositories(), $repos); // already read
            $io->writeln(sprintf('%d dépôt(s) de plus chez ces comptes.', count($more)));
            $this->readAll($more, $stats, $io, $output);
        }

        // 4. forks with commits of their own, tagged and tied to their parent
        if ($input->getOption('forks')) {
            $parents = array_keys(array_filter($this->knownRepositories(), static fn (bool $isFork) => !$isFork));
            $forks = [];
            foreach ($parents as $parent) {
                try {
                    foreach ($this->github->forks($parent) as $repo) {
                        if (!self::hasOwnCommits($repo) || (int) ($repo['size'] ?? 0) > $maxSizeKb) {
                            continue;
                        }
                        $repo['fork_parent'] = $parent;
                        $forks[(string) $repo['full_name']] = $repo;
                    }
                } catch (\Throwable $e) {
                    ++$stats['errors'];
                }
            }
            $forks = array_diff_key($forks, $this->knownRepositories());
            $io->writeln(sprintf('%d fork(s) avec des commits propres, à lire.', count($forks)));
            $this->readAll($forks, $stats, $io, $output);
        }

        $io->definitionList(
            ['Dépôts lus avec au moins un module' => $stats['repos_with_modules']],
            ['… sans descripteur de module' => $stats['repos_without']],
            ['… en erreur' => $stats['errors']],
            ['Modules créés' => $stats['created']],
            ['Modules déjà connus mis à jour' => $stats['updated']],
            ['Sources « fork » enregistrées' => $stats['forks']],
            ['Copies de modules du cœur ignorées' => $stats['core_ignored']],
            ['Fonctionnalités importées (features.yml)' => $stats['features']],
        );
        $io->success('Collecte GitHub terminée.');

        return Command::SUCCESS;
    }

    /** A fork with pushes after its creation has commits of its own; otherwise it is a mere copy. */
    public static function hasOwnCommits(array $repo): bool
    {
        $created = strtotime((string) ($repo['created_at'] ?? ''));
        $pushed = strtotime((string) ($repo['pushed_at'] ?? ''));

        return false !== $created && false !== $pushed && $pushed > $created + 3600;
    }

    private function consider(array $repo, array &$repos, array &$skipped, int $maxSizeKb, array $known, InputInterface $input): void
    {
        $name = (string) $repo['full_name'];
        if (isset($repos[$name])) {
            return;
        }
        if (!empty($repo['fork']) && !$input->getOption('include-forks')) {
            ++$skipped['fork'];

            return;
        }
        if ('dolibarr/dolibarr' === strtolower($name) || 'dolibarr' === strtolower((string) $repo['name'])) {
            ++$skipped['dolibarr_itself'];

            return;
        }
        if ((int) ($repo['size'] ?? 0) > $maxSizeKb) {
            ++$skipped['too_big'];

            return;
        }
        if ($input->getOption('skip-known') && isset($known[$name])) {
            ++$skipped['known'];

            return;
        }
        $repos[$name] = $repo;
    }

    /**
     * GitHub repositories already in the catalogue: "owner/name" => is a fork; or, with $byOwner,
     * owner => true for the owners of a (non-fork) repository holding a module.
     *
     * @return array<string, bool>
     */
    private function knownRepositories(bool $byOwner = false): array
    {
        $out = [];
        foreach ($this->em->createQuery('SELECT s.reference, s.payload FROM App\Entity\ModuleSource s WHERE s.type = :t')->setParameter('t', SourceType::Github)->getArrayResult() as $row) {
            if (!preg_match('#^https?://[^/]+/([\w.\-]+)/([\w.\-]+)#', $row['reference'], $m)) {
                continue;
            }
            $isFork = !empty($row['payload']['fork']);
            if ($byOwner) {
                if (!$isFork) {
                    $out[$m[1]] = true;
                }
            } else {
                $out[$m[1].'/'.$m[2]] = ($out[$m[1].'/'.$m[2]] ?? true) && $isFork;
            }
        }

        return $out;
    }

    /** @param array<string, array<string, mixed>> $repos */
    private function readAll(array $repos, array &$stats, SymfonyStyle $io, OutputInterface $output): void
    {
        $io->progressStart(count($repos));
        foreach ($repos as $name => $repo) {
            $io->progressAdvance();
            try {
                $found = $this->fetcher->fetchDescriptors((string) $repo['clone_url']);
            } catch (\Throwable $e) {
                ++$stats['errors'];
                if ($output->isVerbose()) {
                    $io->warning(sprintf('%s : %s', $name, $e->getMessage()));
                }
                continue;
            }
            try {
                $this->readRepository($name, $repo, $found, $stats);
            } catch (\Throwable $e) {
                // one repository must never stop the collection; a database error closes the
                // entity manager, and then nothing more can be written: stop there
                if (!$this->em->isOpen()) {
                    throw $e;
                }
                ++$stats['errors'];
                $io->warning(sprintf('%s : %s', $name, $e->getMessage()));
            }
        }
        $io->progressFinish();
    }

    private function readRepository(string $name, array $repo, array $found, array &$stats): void
    {
        ++$stats[[] === $found ? 'repos_without' : 'repos_with_modules'];
        $meta = [
            'repository' => $name,
            'html_url' => $repo['html_url'] ?? null,
            'owner' => $repo['owner']['login'] ?? null,
            'stars' => $repo['stargazers_count'] ?? 0,
            'forks' => $repo['forks_count'] ?? null,
            'pushed_at' => $repo['pushed_at'] ?? null,
            'archived' => (bool) ($repo['archived'] ?? false),
            'license' => $repo['license']['spdx_id'] ?? null,
            'topics' => $repo['topics'] ?? [],
            'repo_description' => $repo['description'] ?? null,
        ];
        if (!empty($repo['fork'])) {
            $meta['fork'] = true;
            $meta['fork_parent'] = $repo['fork_parent'] ?? ($repo['parent']['full_name'] ?? null);
        }
        foreach ($found as $item) {
            $data = $this->parser->parseCode($item['descriptor']);
            if (null === $data) {
                continue;
            }
            $result = $this->updater->upsertDescriptor($data, SourceType::Github, $repo['html_url'].'#'.$item['path'], false, $meta);
            if ($result['skipped']) {
                ++$stats['core_ignored'];
                continue;
            }
            if (!empty($meta['fork'])) {
                ++$stats['forks'];
            }
            ++$stats[$result['created'] ? 'created' : 'updated'];
            $module = $result['module'];
            if (!empty($meta['fork']) && !$result['created']) {
                continue; // a fork never rewrites the module described by its original
            }
            $module->setUrl($module->getUrl() ?? $repo['html_url']);
            if (null === $module->getLicense() && null !== $meta['license'] && 'NOASSERTION' !== $meta['license']) {
                $module->setLicense($meta['license']);
            }
            if (null === $module->getDescription() || !str_contains((string) $module->getDescription(), ' ')) {
                $module->setDescription($meta['repo_description'] ?? $module->getDescription());
            }
            if (null !== $item['manifest'] && null !== ($manifest = $this->manifestParser->parseString($item['manifest']))) {
                $stats['features'] += $this->updater->importManifest($module, $manifest, $repo['html_url'].'#'.$item['path']);
            }
        }
        $this->updater->flush();
    }
}

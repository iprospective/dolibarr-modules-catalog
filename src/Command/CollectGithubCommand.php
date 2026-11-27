<?php

namespace App\Command;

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
    public const DEFAULT_QUERIES = [
        'topic:dolibarr-module',
        'topic:dolibarr-modules',
        'topic:dolibarr-plugin',
        'topic:dolibarr fork:false',
        'dolibarr module in:name,description fork:false',
        'dolibarr in:name fork:false',
    ];

    public function __construct(
        private readonly GithubClient $github,
        private readonly RepositoryFetcher $fetcher,
        private readonly DescriptorParser $parser,
        private readonly FeaturesManifestParser $manifestParser,
        private readonly ModuleCatalogUpdater $updater,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('query', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Requête(s) de recherche GitHub (défaut : jeu standard)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de dépôts à lire')
            ->addOption('include-forks', null, InputOption::VALUE_NONE, 'Lire aussi les forks')
            ->addOption('max-size-mb', null, InputOption::VALUE_REQUIRED, 'Ignorer les dépôts plus gros (copies de Dolibarr…)', '300')
            ->addOption('discover-only', null, InputOption::VALUE_NONE, 'Lister les dépôts sans les lire');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $queries = $input->getOption('query') ?: self::DEFAULT_QUERIES;
        $maxSizeKb = (int) $input->getOption('max-size-mb') * 1024;

        // 1. discovery
        $repos = [];
        $skipped = ['fork' => 0, 'archived_kept' => 0, 'too_big' => 0, 'dolibarr_itself' => 0];
        foreach ($queries as $query) {
            $total = 0;
            foreach ($this->github->search('repositories', $query, $total) as $repo) {
                $name = (string) $repo['full_name'];
                if (isset($repos[$name])) {
                    continue;
                }
                if (!empty($repo['fork']) && !$input->getOption('include-forks')) {
                    ++$skipped['fork'];
                    continue;
                }
                if (in_array(strtolower($name), ['dolibarr/dolibarr'], true) || 'dolibarr' === strtolower((string) $repo['name'])) {
                    ++$skipped['dolibarr_itself'];
                    continue;
                }
                if ((int) ($repo['size'] ?? 0) > $maxSizeKb) {
                    ++$skipped['too_big'];
                    continue;
                }
                $repos[$name] = $repo;
            }
            $io->writeln(sprintf('« %s » : %d résultat(s)', $query, $total));
        }
        ksort($repos);
        $io->writeln(sprintf('%d dépôt(s) retenu(s) ; écartés : %d fork(s), %d trop gros, %d copie(s) de Dolibarr.', count($repos), $skipped['fork'], $skipped['too_big'], $skipped['dolibarr_itself']));
        if ($input->getOption('discover-only')) {
            return Command::SUCCESS;
        }
        if (null !== $input->getOption('limit')) {
            $repos = array_slice($repos, 0, (int) $input->getOption('limit'), true);
        }

        // 2. read descriptors
        $stats = ['repos_with_modules' => 0, 'repos_without' => 0, 'errors' => 0, 'created' => 0, 'updated' => 0, 'core_ignored' => 0, 'features' => 0];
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
            ++$stats[[] === $found ? 'repos_without' : 'repos_with_modules'];
            $meta = [
                'repository' => $name,
                'html_url' => $repo['html_url'] ?? null,
                'owner' => $repo['owner']['login'] ?? null,
                'stars' => $repo['stargazers_count'] ?? 0,
                'pushed_at' => $repo['pushed_at'] ?? null,
                'archived' => (bool) ($repo['archived'] ?? false),
                'license' => $repo['license']['spdx_id'] ?? null,
                'topics' => $repo['topics'] ?? [],
                'repo_description' => $repo['description'] ?? null,
            ];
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
                ++$stats[$result['created'] ? 'created' : 'updated'];
                $module = $result['module'];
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
        $io->progressFinish();

        $io->definitionList(
            ['Dépôts lus' => count($repos)],
            ['… avec au moins un module' => $stats['repos_with_modules']],
            ['… sans descripteur de module' => $stats['repos_without']],
            ['… en erreur' => $stats['errors']],
            ['Modules créés' => $stats['created']],
            ['Modules déjà connus mis à jour' => $stats['updated']],
            ['Copies de modules du cœur ignorées' => $stats['core_ignored']],
            ['Fonctionnalités importées (features.yml)' => $stats['features']],
        );
        $io->success('Collecte GitHub terminée.');

        return Command::SUCCESS;
    }
}

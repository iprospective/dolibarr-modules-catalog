<?php

namespace App\Command;

use App\Catalog\ModuleCatalogUpdater;
use App\Dolibarr\DescriptorParser;
use App\Dolibarr\FeaturesManifestParser;
use App\Enum\SourceType;
use App\Forge\ArchiveDescriptorReader;
use App\Forge\ForgeClient;
use App\Forge\ForgeProject;
use App\Github\RepositoryFetcher;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;

/**
 * Collects the Dolibarr modules published on the other public forges (config/catalog/forges.yaml):
 * lists the projects matching the queries / topics, reads each one (partial git clone, or the
 * latest .zip) and catalogues its descriptors as "forge" sources. Never executes anything.
 */
#[AsCommand(name: 'app:collect:forges', description: 'Collecte les modules publiés sur GitLab.com, Framagit, Codeberg, SourceForge… (config/catalog/forges.yaml).')]
final class CollectForgesCommand extends Command
{
    public function __construct(
        private readonly ForgeClient $forges,
        private readonly RepositoryFetcher $fetcher,
        private readonly ArchiveDescriptorReader $archives,
        private readonly DescriptorParser $parser,
        private readonly FeaturesManifestParser $manifestParser,
        private readonly ModuleCatalogUpdater $updater,
        private readonly EntityManagerInterface $em,
        private readonly Connection $db,
        #[Autowire('%kernel.project_dir%/config/catalog/forges.yaml')]
        private readonly string $configFile,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('forge', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Seulement ces forges (clés de forges.yaml)')
            ->addOption('list', null, InputOption::VALUE_NONE, 'Lister les projets trouvés sans les lire')
            ->addOption('skip-known', null, InputOption::VALUE_NONE, 'Ne pas relire les projets déjà catalogués')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Au plus N projets lus par forge')
            ->addOption('config', null, InputOption::VALUE_REQUIRED, 'Autre fichier de forges (défaut : config/catalog/forges.yaml)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $config = Yaml::parseFile($input->getOption('config') ?? $this->configFile);
        $only = $input->getOption('forge');
        $limit = null !== $input->getOption('limit') ? (int) $input->getOption('limit') : null;
        $known = $input->getOption('skip-known') ? array_flip($this->db->fetchFirstColumn("SELECT DISTINCT split_part(reference, '#', 1) FROM module_source WHERE type = 'forge'")) : [];
        $summary = [];
        foreach ($config['forges'] as $key => $forge) {
            if ([] !== $only && !\in_array($key, $only, true)) {
                continue;
            }
            $stats = ['projets' => 0, 'avec modules' => 0, 'modules créés' => 0, 'sources' => 0, 'déjà connus' => 0, 'erreurs' => 0];
            $io->section($forge['name']);
            try {
                $projects = iterator_to_array($this->forges->projects($key, $forge, $config['queries'] ?? ['dolibarr'], $config['topics'] ?? []), false);
            } catch (\Throwable $e) {
                $io->warning($forge['name'].' : '.$e->getMessage());
                $summary[] = [$forge['name'], 'injoignable', '', '', '', '', ''];
                continue;
            }
            $stats['projets'] = \count($projects);
            // a forge of an editor (a partner's self-hosted GitLab…): its modules are the editor's
            $owner = isset($forge['editor']) ? $this->em->getRepository(\App\Entity\Editor::class)->findOneBy(['slug' => $forge['editor']]) : null;
            if (isset($forge['editor']) && null === $owner) {
                $io->warning(sprintf('%s : éditeur « %s » inconnu du catalogue (forges.yaml)', $forge['name'], $forge['editor']));
            }
            if ($input->getOption('list')) {
                $io->listing(array_map(static fn (ForgeProject $p) => $p->fullName.'  '.($p->cloneUrl ?? $p->archiveUrl).($p->fork ? '  (fork)' : ''), $projects));
                continue;
            }
            $read = 0;
            foreach ($projects as $project) {
                if (isset($known[$project->htmlUrl])) {
                    ++$stats['déjà connus'];
                    continue;
                }
                if (null !== $limit && $read >= $limit) {
                    break;
                }
                ++$read;
                try {
                    $found = null !== $project->cloneUrl ? $this->fetcher->fetchDescriptors($project->cloneUrl) : $this->archives->fetchDescriptors((string) $project->archiveUrl);
                } catch (\Throwable $e) {
                    ++$stats['erreurs'];
                    $io->writeln(sprintf('  <comment>%s : %s</comment>', $project->fullName, mb_strimwidth(trim($e->getMessage()), 0, 160, '…')), OutputInterface::VERBOSITY_VERBOSE);
                    continue;
                }
                $any = false;
                foreach ($found as $item) {
                    $data = $this->parser->parseCode($item['descriptor']);
                    if (null === $data) {
                        continue;
                    }
                    try {
                        $result = $this->updater->upsertDescriptor($data, SourceType::Forge, $project->htmlUrl.'#'.$item['path'], false, $project->payload());
                    } catch (\Throwable $e) {
                        ++$stats['erreurs'];
                        if (!$this->em->isOpen()) {
                            throw $e;
                        }
                        continue;
                    }
                    if ($result['skipped']) {
                        continue;
                    }
                    $any = true;
                    ++$stats['sources'];
                    $stats['modules créés'] += $result['created'] ? 1 : 0;
                    $io->writeln(sprintf('  %s → %s%s', $project->fullName, $data->className, $result['created'] ? ' <info>(nouveau)</info>' : ''));
                    if ($project->fork && !$result['created']) {
                        continue; // a fork never rewrites the module described by its original
                    }
                    $module = $result['module'];
                    $module->setUrl($module->getUrl() ?? $project->htmlUrl);
                    if (null !== $owner && null === $module->getEditorName() && null === $module->getEditorUrl()) {
                        // written as a descriptor would: app:editors:build finds the editor again
                        $owner = $this->em->contains($owner) ? $owner : $this->em->getRepository(\App\Entity\Editor::class)->find($owner->getId());
                        $module->setEditorName($owner->getName())->setEditorUrl($owner->getWebsite())->setEditor($owner);
                    }
                    if (null === $module->getDescription() || !str_contains((string) $module->getDescription(), ' ')) {
                        $module->setDescription($project->description ?? $module->getDescription());
                    }
                    if (null !== $item['manifest'] && null !== ($manifest = $this->manifestParser->parseString($item['manifest']))) {
                        $this->updater->importManifest($module, $manifest, $project->htmlUrl.'#'.$item['path']);
                    }
                }
                $stats['avec modules'] += $any ? 1 : 0;
                $this->updater->flush(); // also forgets its cache of modules: the entity manager is cleared below
            }
            $this->em->clear();
            $summary[] = [$forge['name'], ...array_values($stats)];
        }
        if (!$input->getOption('list')) {
            $io->table(['Forge', 'Projets', 'Avec modules', 'Modules créés', 'Sources', 'Déjà connus', 'Erreurs'], $summary);
        }

        return Command::SUCCESS;
    }
}

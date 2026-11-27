<?php

namespace App\Command;

use App\Entity\Feature;
use App\Entity\FeatureLink;
use App\Enum\FeatureLinkType;
use App\Repository\FeatureRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Yaml\Yaml;

/**
 * Imports (upserts) catalogue features from a referential YAML file
 * (config/catalog/referential.yaml). Idempotent; a feature edited by hand in
 * the application keeps its importance once set (the file only seeds it).
 */
#[AsCommand(name: 'app:features:import', description: 'Importe le référentiel de fonctionnalités (YAML).')]
final class FeaturesImportCommand extends Command
{
    public function __construct(
        private readonly FeatureRepository $features,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::OPTIONAL, 'Fichier YAML', 'config/catalog/referential.yaml');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $data = Yaml::parseFile((string) $input->getArgument('file'));
        $items = $data['features'] ?? [];
        $domains = $data['domains'] ?? [];

        $byRef = [];
        $created = 0;
        foreach ($items as $item) {
            $ref = (string) $item['ref'];
            if (!preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)+$/', $ref)) {
                $io->error(sprintf('Référence invalide : %s', $ref));

                return Command::FAILURE;
            }
            $feature = $this->features->findOneByRef($ref);
            if (null === $feature) {
                $feature = new Feature($ref, (string) $item['fr']);
                $this->em->persist($feature);
                $feature->setImportance(isset($item['importance']) ? (int) $item['importance'] : null);
                ++$created;
            } elseif (null === $feature->getImportance() && isset($item['importance'])) {
                $feature->setImportance((int) $item['importance']);
            }
            $domain = (string) ($item['domain'] ?? strtok($ref, '.'));
            $feature->setLabelFr((string) $item['fr'])
                ->setLabelEn($item['en'] ?? null)
                ->setDescription($item['description'] ?? null)
                ->setDomain($domain)
                ->setSourceModule(null)
                ->setOrigin(Feature::ORIGIN_REFERENTIAL);
            $byRef[$ref] = $feature;
        }

        $links = 0;
        foreach ($items as $item) {
            $source = $byRef[$item['ref']];
            foreach (['includes' => FeatureLinkType::Includes, 'depends_on' => FeatureLinkType::DependsOn, 'alternative_to' => FeatureLinkType::AlternativeTo] as $key => $type) {
                foreach ($item[$key] ?? [] as $targetRef) {
                    $target = $byRef[$targetRef] ?? $this->features->findOneByRef($targetRef);
                    if (null === $target) {
                        $io->error(sprintf('%s → %s : fonctionnalité inconnue.', $item['ref'], $targetRef));

                        return Command::FAILURE;
                    }
                    $before = $source->getLinks()->count();
                    $source->addLink(new FeatureLink($source, $target, $type));
                    $links += $source->getLinks()->count() - $before;
                }
            }
        }
        $this->em->flush();

        $io->success(sprintf('%d fonctionnalité(s) dans %d domaine(s) : %d créée(s), %d lien(s) ajouté(s).', count($byRef), count($domains), $created, $links));

        return Command::SUCCESS;
    }
}

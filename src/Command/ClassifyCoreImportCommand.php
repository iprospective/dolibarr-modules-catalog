<?php

namespace App\Command;

use App\Entity\FeatureCoreLink;
use App\Enum\CoverageOrigin;
use App\Repository\CoreProposalRepository;
use App\Repository\FeatureRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Imports the mapping of core PRs / issues onto features. Format: a JSON array
 * of {"number": 1234, "features": [{"ref": "...", "confidence": 0.0-1.0}],
 * "other_features": ["short label", ...]}. Links are of origin "llm", never
 * above a human one; other_features are kept on the item as candidates.
 */
#[AsCommand(name: 'app:classify:core-import', description: 'Importe les liens PR/tickets du cœur ↔ fonctionnalités produits hors application.')]
final class ClassifyCoreImportCommand extends Command
{
    public function __construct(
        private readonly CoreProposalRepository $items,
        private readonly FeatureRepository $features,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('files', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Fichiers JSON')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Qui a classé', 'external')
            ->addOption('repo', null, InputOption::VALUE_REQUIRED, 'Dépôt du cœur', 'Dolibarr/dolibarr')
            ->addOption('min-confidence', null, InputOption::VALUE_REQUIRED, 'Confiance minimale', '0.5');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $featureByRef = [];
        foreach ($this->features->search(null, false) as $f) {
            $featureByRef[$f->getRef()] = $f;
        }
        $evidence = 'llm:'.preg_replace('/[^a-z0-9._-]+/i', '-', (string) $input->getOption('source'));
        $min = (float) $input->getOption('min-confidence');
        $linkRepo = $this->em->getRepository(FeatureCoreLink::class);
        $stats = ['items' => 0, 'links' => 0, 'candidates' => 0, 'unknown' => 0, 'rejected' => 0, 'invalid_files' => 0];

        foreach ($input->getArgument('files') as $file) {
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (!is_array($data) || !array_is_list($data)) {
                ++$stats['invalid_files'];
                continue;
            }
            foreach ($data as $entry) {
                $item = is_array($entry) && is_numeric($entry['number'] ?? null)
                    ? $this->items->findOneBy(['repository' => $input->getOption('repo'), 'number' => (int) $entry['number']])
                    : null;
                if (null === $item) {
                    ++$stats['unknown'];
                    continue;
                }
                ++$stats['items'];
                foreach ((array) ($entry['features'] ?? []) as $f) {
                    $feature = is_array($f) ? ($featureByRef[$f['ref'] ?? ''] ?? null) : null;
                    if (null === $feature || !is_numeric($f['confidence'] ?? null)) {
                        ++$stats['rejected'];
                        continue;
                    }
                    $confidence = max(0.0, min(1.0, (float) $f['confidence']));
                    if ($confidence < $min) {
                        continue;
                    }
                    $link = $linkRepo->findOneBy(['feature' => $feature, 'item' => $item]);
                    if (null !== $link && !$link->isClassifierOwned()) {
                        continue;
                    }
                    if (null === $link) {
                        $link = new FeatureCoreLink($feature, $item, CoverageOrigin::Llm);
                        $this->em->persist($link);
                    }
                    $link->setConfidence($confidence)->setEvidence($evidence);
                    ++$stats['links'];
                }
                $others = array_values(array_filter(array_map(
                    static fn ($s) => is_string($s) ? mb_substr(trim($s), 0, 120) : null,
                    (array) ($entry['other_features'] ?? []),
                )));
                $item->setExtractedFeatures(array_slice($others, 0, 20))->markClassified();
                $stats['candidates'] += count($others);
            }
            $this->em->flush();
        }

        $io->definitionList(
            ['Éléments traités' => $stats['items']],
            ['Liens fonctionnalité posés' => $stats['links']],
            ['Fonctionnalités hors référentiel relevées' => $stats['candidates']],
            ['Numéros inconnus' => $stats['unknown']],
            ['Entrées rejetées' => $stats['rejected']],
            ['Fichiers rejetés' => $stats['invalid_files']],
        );
        $io->success('Import terminé — liens marqués « '.$evidence.' », à valider.');

        return Command::SUCCESS;
    }
}

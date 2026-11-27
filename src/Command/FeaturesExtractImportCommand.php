<?php

namespace App\Command;

use App\Editor\EditorNames;
use App\Entity\Coverage;
use App\Entity\Feature;
use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use App\Repository\FeatureRepository;
use App\Repository\ModuleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Imports the features an agent read in module descriptions. Format: a JSON
 * array of {"key": "<module key>", "features": [{"fr": "...", "en": "...",
 * "summary": "..."?}]}. Each becomes a module-local feature (origin
 * "extracted", ref x.<module>.<slug>) covered by its module; they are grouped
 * with equivalent ones later (RM3868). A module's previous extraction is
 * replaced, except features a human took over.
 */
#[AsCommand(name: 'app:features:extract-import', description: 'Importe les fonctionnalités extraites des descriptions de modules.')]
final class FeaturesExtractImportCommand extends Command
{
    private const MAX_PER_MODULE = 15;

    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly FeatureRepository $features,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('files', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Fichiers JSON')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Qui a extrait', 'external');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $evidence = 'llm:'.preg_replace('/[^a-z0-9._-]+/i', '-', (string) $input->getOption('source'));
        $stats = ['modules' => 0, 'features' => 0, 'removed' => 0, 'unknown' => 0, 'rejected' => 0, 'invalid_files' => 0];

        foreach ($input->getArgument('files') as $file) {
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (!is_array($data) || !array_is_list($data)) {
                ++$stats['invalid_files'];
                continue;
            }
            foreach ($data as $entry) {
                $module = is_array($entry) && is_string($entry['key'] ?? null) ? $this->modules->findOneByKey($entry['key']) : null;
                if (null === $module) {
                    ++$stats['unknown'];
                    continue;
                }
                ++$stats['modules'];
                $previous = [];
                foreach ($this->features->findBy(['sourceModule' => $module, 'origin' => Feature::ORIGIN_EXTRACTED]) as $f) {
                    $previous[$f->getRef()] = $f;
                }
                $kept = [];
                foreach (array_slice((array) ($entry['features'] ?? []), 0, self::MAX_PER_MODULE) as $item) {
                    $fr = is_array($item) && is_string($item['fr'] ?? null) ? trim($item['fr']) : '';
                    $en = is_array($item) && is_string($item['en'] ?? null) ? trim($item['en']) : '';
                    if ('' === $fr && '' === $en) {
                        ++$stats['rejected'];
                        continue;
                    }
                    $ref = substr('x.'.str_replace('-', '_', EditorNames::slug($module->getModuleKey())).'.'.str_replace('-', '_', EditorNames::slug('' !== $en ? $en : $fr)), 0, 191);
                    if (isset($kept[$ref])) {
                        continue;
                    }
                    $feature = $previous[$ref] ?? $this->features->findOneByRef($ref);
                    if (null === $feature) {
                        $feature = new Feature($ref, '' !== $fr ? $fr : $en);
                        $this->em->persist($feature);
                    }
                    $feature->setOrigin(Feature::ORIGIN_EXTRACTED)->setSourceModule($module)
                        ->setLabelFr(mb_substr('' !== $fr ? $fr : $en, 0, 255))
                        ->setLabelEn('' !== $en ? mb_substr($en, 0, 255) : null)
                        ->setDescription(is_string($item['summary'] ?? null) ? mb_substr($item['summary'], 0, 1000) : null);
                    $coverage = null;
                    foreach ($module->getCoverages() as $c) {
                        if ($c->getFeature() === $feature) {
                            $coverage = $c;
                        }
                    }
                    if (null === $coverage) {
                        $coverage = new Coverage($module, $feature, CoverageDegree::Complete, CoverageOrigin::Llm);
                        $module->addCoverage($coverage);
                        $this->em->persist($coverage);
                    }
                    if ($coverage->isCollectorOwned()) {
                        $coverage->setEvidence($evidence)->setConfidence(0.8);
                    }
                    $kept[$ref] = true;
                    ++$stats['features'];
                }
                foreach ($previous as $ref => $f) {
                    $humanTookOver = false;
                    foreach ($f->getCoverages() as $c) {
                        $humanTookOver = $humanTookOver || !$c->isCollectorOwned();
                    }
                    if (!isset($kept[$ref]) && !$humanTookOver) {
                        $this->em->remove($f);
                        ++$stats['removed'];
                    }
                }
            }
            $this->em->flush();
        }

        $io->definitionList(
            ['Modules traités' => $stats['modules']],
            ['Fonctionnalités extraites' => $stats['features']],
            ['Anciennes extractions retirées' => $stats['removed']],
            ['Modules inconnus' => $stats['unknown']],
            ['Entrées rejetées' => $stats['rejected']],
            ['Fichiers rejetés' => $stats['invalid_files']],
        );
        $io->success('Import terminé — fonctionnalités marquées « extraites », à regrouper (RM3868).');

        return Command::SUCCESS;
    }
}

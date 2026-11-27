<?php

namespace App\Command;

use App\Classification\ModuleClassifier;
use App\Entity\Coverage;
use App\Entity\Module;
use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use App\Repository\FeatureRepository;
use App\Repository\ModuleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Maps modules onto the referential with an LLM. The result is stored as
 * coverages of origin "llm" with their confidence: never presented as
 * validated, never overwriting a coverage asserted by a human or by the
 * module's own features.yml. Each call is billed: --limit and --dry-run first.
 */
#[AsCommand(name: 'app:classify:modules', description: 'Rattache les modules aux fonctionnalités du référentiel (LLM, facturé à l\'appel).')]
final class ClassifyModulesCommand extends Command
{
    private const MIN_TEXT_LENGTH = 60;

    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly FeatureRepository $features,
        private readonly ModuleClassifier $classifier,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de modules à classer')
            ->addOption('module', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Clé(s) de module à classer')
            ->addOption('category', null, InputOption::VALUE_REQUIRED, 'Ne classer que cette catégorie Dolistore')
            ->addOption('reclassify', null, InputOption::VALUE_NONE, 'Reclasser aussi les modules déjà classés par le LLM')
            ->addOption('min-confidence', null, InputOption::VALUE_REQUIRED, 'Confiance minimale gardée', '0.5')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Lister les modules qui seraient envoyés, sans appel');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $referential = [];
        $featureByRef = [];
        foreach ($this->features->search(null, false) as $feature) {
            $referential[$feature->getRef()] = $feature->getLabelEn() ?? $feature->getLabelFr();
            if (null !== $feature->getDescription()) {
                $referential[$feature->getRef()] .= ' — '.$feature->getDescription();
            }
            $featureByRef[$feature->getRef()] = $feature;
        }
        if ([] === $referential) {
            $io->error('Référentiel vide : lancer d\'abord app:features:import.');

            return Command::FAILURE;
        }

        $candidates = [];
        $keys = $input->getOption('module');
        $pool = [] !== $keys
            ? array_filter(array_map(fn (string $k) => $this->modules->findOneByKey($k), $keys))
            : $this->modules->search(null, null, false, $input->getOption('category'));
        foreach ($pool as $module) {
            $text = self::moduleText($module);
            if (mb_strlen($text) < self::MIN_TEXT_LENGTH) {
                continue;
            }
            if (!$input->getOption('reclassify') && $this->hasLlmCoverage($module)) {
                continue;
            }
            $candidates[] = [$module, $text];
        }
        if (null !== $input->getOption('limit')) {
            $candidates = array_slice($candidates, 0, (int) $input->getOption('limit'));
        }
        $io->writeln(sprintf('%d fonctionnalité(s) au référentiel, %d module(s) à classer.', count($referential), count($candidates)));
        if ($input->getOption('dry-run')) {
            foreach (array_slice($candidates, 0, 20) as [$module]) {
                $io->writeln('  '.$module->getModuleKey().' — '.$module->getName());
            }

            return Command::SUCCESS;
        }

        $minConfidence = (float) $input->getOption('min-confidence');
        $stats = ['classified' => 0, 'coverages' => 0, 'refused' => 0, 'errors' => 0, 'input' => 0, 'output' => 0, 'cache_read' => 0];
        $io->progressStart(count($candidates));
        foreach ($candidates as [$module, $text]) {
            $io->progressAdvance();
            try {
                $result = $this->classifier->classify($text, $referential);
            } catch (\Anthropic\Core\Exceptions\AuthenticationException $e) {
                $io->progressFinish();
                $io->error('Identifiants Anthropic absents ou refusés (ANTHROPIC_API_KEY) : '.$e->getMessage());

                return Command::FAILURE;
            } catch (\Anthropic\Core\Exceptions\APIException $e) {
                ++$stats['errors'];
                if ($output->isVerbose()) {
                    $io->warning($module->getModuleKey().' : '.$e->getMessage());
                }
                continue;
            }
            foreach (['input', 'output', 'cache_read'] as $k) {
                $stats[$k] += $result['usage'][$k];
            }
            if ($result['refused']) {
                ++$stats['refused'];
                continue;
            }
            ++$stats['classified'];
            $stats['coverages'] += $this->apply($module, $result['features'], $featureByRef, $minConfidence);
            $this->em->flush();
        }
        $io->progressFinish();

        $io->definitionList(
            ['Modules classés' => $stats['classified']],
            ['Couvertures (llm) posées' => $stats['coverages']],
            ['Refus du modèle' => $stats['refused']],
            ['Erreurs API' => $stats['errors']],
            ['Tokens entrée / sortie / lus du cache' => sprintf('%d / %d / %d', $stats['input'], $stats['output'], $stats['cache_read'])],
        );
        $io->success('Classement terminé — couvertures marquées « llm », à valider par un humain.');

        return Command::SUCCESS;
    }

    /** Text sent to the model: public data only (name, category, store / repository descriptions). */
    public static function moduleText(Module $module): string
    {
        $parts = ['Name: '.$module->getName()];
        if (null !== $module->getCategory()) {
            $parts[] = 'Store category: '.$module->getCategory();
        }
        // a descriptor description is often a translation key ("MyModuleDescription"): useless to the model
        $isText = static fn (mixed $v) => is_string($v) && str_contains(trim($v), ' ');
        if ($isText($module->getDescription())) {
            $parts[] = 'Summary: '.$module->getDescription();
        }
        foreach ($module->getSources() as $source) {
            $payload = $source->getPayload();
            if ($isText($payload['description'] ?? null) && $payload['description'] !== $module->getDescription()) {
                $parts[] = 'Description: '.mb_substr($payload['description'], 0, 4000);
                break;
            }
        }

        return implode("\n", $parts);
    }

    private function hasLlmCoverage(Module $module): bool
    {
        foreach ($module->getCoverages() as $coverage) {
            if (CoverageOrigin::Llm === $coverage->getOrigin()) {
                return true;
            }
        }

        return false;
    }

    /** @return int coverages written */
    private function apply(Module $module, array $features, array $featureByRef, float $minConfidence): int
    {
        $existing = [];
        foreach ($module->getCoverages() as $coverage) {
            $existing[$coverage->getFeature()->getRef()] = $coverage;
        }
        $written = 0;
        $kept = [];
        foreach ($features as $item) {
            if ($item['confidence'] < $minConfidence) {
                continue;
            }
            $kept[$item['ref']] = true;
            $coverage = $existing[$item['ref']] ?? null;
            if (null !== $coverage && CoverageOrigin::Llm !== $coverage->getOrigin()) {
                continue; // features.yml or a human already said it
            }
            if (null === $coverage) {
                $coverage = new Coverage($module, $featureByRef[$item['ref']], CoverageDegree::from($item['degree']), CoverageOrigin::Llm);
                $module->addCoverage($coverage);
                $this->em->persist($coverage);
            }
            $coverage->setDegree(CoverageDegree::from($item['degree']))->setConfidence($item['confidence'])->setEvidence('llm');
            ++$written;
        }
        // a previous LLM guess the model no longer makes is dropped
        foreach ($existing as $ref => $coverage) {
            if (CoverageOrigin::Llm === $coverage->getOrigin() && !$coverage->isValidated() && !isset($kept[$ref])) {
                $module->getCoverages()->removeElement($coverage);
            }
        }

        return $written;
    }
}

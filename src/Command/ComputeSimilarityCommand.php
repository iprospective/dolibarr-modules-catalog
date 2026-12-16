<?php

namespace App\Command;

use App\Catalog\FeatureOverlap;
use App\Catalog\TextSimilarity;
use App\Entity\Module;
use App\Entity\ModuleSimilarity;
use App\Repository\ModuleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Similar modules: mostly what they do (the features they cover, close features counting for
 * their closeness), the words of their name and description as a complement — alone when one of
 * the two modules has no feature yet.
 */
#[AsCommand(name: 'app:compute:similarity', description: 'Recalcule les modules similaires (fonctionnalités couvertes, puis texte).')]
final class ComputeSimilarityCommand extends Command
{
    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly TextSimilarity $similarity,
        private readonly FeatureOverlap $overlap,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('top', null, InputOption::VALUE_REQUIRED, 'Nombre de modules similaires gardés par module', '8')
            ->addOption('min-score', null, InputOption::VALUE_REQUIRED, 'Score minimal (0–1)', '0.2')
            ->addOption('feature-weight', null, InputOption::VALUE_REQUIRED, 'Part des fonctionnalités dans le score quand les deux modules en ont (0–1)', '0.7')
            ->addOption('min-closeness', null, InputOption::VALUE_REQUIRED, 'Proximité minimale entre deux fonctionnalités pour qu\'elles comptent l\'une pour l\'autre', '0.5');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $documents = [];
        $byKey = [];
        foreach ($this->modules->findBy(['core' => false]) as $module) {
            $documents[$module->getModuleKey()] = self::document($module);
            $byKey[$module->getModuleKey()] = $module;
        }
        $top = (int) $input->getOption('top');
        $minScore = (float) $input->getOption('min-score');
        $weight = max(0.0, min(1.0, (float) $input->getOption('feature-weight')));

        // the words: a wider list than kept, to complete the scores computed on the features
        $text = [];
        foreach ($this->similarity->topSimilar($documents, 4 * $top, min($minScore, 0.1)) as $key => $list) {
            foreach ($list as $item) {
                $text[$key][$item['id']] = $item;
            }
        }
        [$vectors, $neighbours, $labels] = $this->features($byKey, (float) $input->getOption('min-closeness'));
        $features = $this->overlap->scores($vectors, $neighbours, $labels);

        $this->em->createQuery('DELETE FROM '.ModuleSimilarity::class.' s')->execute();
        $pairs = 0;
        $withFeatures = 0;
        $kept = 0;
        foreach ($byKey as $key => $module) {
            $candidates = [];
            foreach (array_keys(($text[$key] ?? []) + ($features[$key] ?? [])) as $other) {
                $other = (string) $other;
                $t = $text[$key][$other]['score'] ?? 0.0;
                $f = $features[$key][$other] ?? null;
                $both = isset($vectors[$key], $vectors[$other]);
                // the features first; very close texts still count when the features are worded apart
                $score = $both ? max($weight * ($f['score'] ?? 0.0) + (1 - $weight) * $t, 0.6 * $t) : $t;
                if ($score < $minScore) {
                    continue;
                }
                $candidates[$other] = [$score, $t, $f['score'] ?? null, $f['shared'] ?? $text[$key][$other]['terms'] ?? []];
            }
            uasort($candidates, static fn ($a, $b) => $b[0] <=> $a[0]);
            $candidates = array_slice($candidates, 0, $top, true);
            if ([] !== $candidates) {
                ++$kept;
            }
            foreach ($candidates as $other => [$score, $t, $f, $shared]) {
                $this->em->persist(new ModuleSimilarity($module, $byKey[$other], round($score, 3), $shared, round($t, 3), $f));
                $withFeatures += null !== $f ? 1 : 0;
                if (0 === ++$pairs % 2000) {
                    $this->em->flush();
                }
            }
        }
        $this->em->flush();
        $io->success(sprintf('%d module(s) comparés (%d avec des fonctionnalités), %d avec des modules similaires, %d paire(s) dont %d par les fonctionnalités.', count($documents), count($vectors), $kept, $pairs, $withFeatures));

        return Command::SUCCESS;
    }

    /**
     * The features of each module (each feature counted as the representative of its group), the
     * close features of each one and their labels.
     *
     * @param array<string, Module> $byKey
     *
     * @return array{0: array<string, array<string, float>>, 1: array<string, array<string, float>>, 2: array<string, string>}
     */
    private function features(array $byKey, float $minCloseness): array
    {
        $db = $this->em->getConnection();
        $keyOf = [];
        foreach ($byKey as $key => $module) {
            $keyOf[$module->getId()] = $key;
        }
        $vectors = [];
        $labels = [];
        foreach ($db->fetchAllAssociative("SELECT c.module_id, COALESCE(f.canonical_id, f.id) AS rep, c.degree, c.confidence FROM coverage c JOIN feature f ON f.id = c.feature_id") as $row) {
            $key = $keyOf[$row['module_id']] ?? null;
            if (null === $key) {
                continue;
            }
            $w = ('partial' === $row['degree'] ? 0.6 : 1.0) * max(0.3, min(1.0, (float) $row['confidence']));
            $vectors[$key][$row['rep']] = max($vectors[$key][$row['rep']] ?? 0, $w);
            $labels[$row['rep']] = '';
        }
        foreach ($db->fetchAllNumeric('SELECT id, label_fr FROM feature') as [$id, $label]) {
            if (isset($labels[$id])) {
                $labels[$id] = (string) $label;
            }
        }
        $neighbours = [];
        $sql = 'SELECT COALESCE(a.canonical_id, a.id), COALESCE(b.canonical_id, b.id), s.score FROM feature_similarity s JOIN feature a ON a.id = s.feature_id JOIN feature b ON b.id = s.similar_id WHERE s.score >= ?';
        foreach ($db->fetchAllNumeric($sql, [$minCloseness]) as [$a, $b, $score]) {
            if ($a === $b || !isset($labels[$a], $labels[$b])) {
                continue; // same group, or a feature no module covers
            }
            $neighbours[$a][$b] = max($neighbours[$a][$b] ?? 0, (float) $score);
            $neighbours[$b][$a] = $neighbours[$a][$b];
        }

        return [$vectors, $neighbours, $labels];
    }

    /** Text describing a module: name twice (strong signal), category, description, feature labels. */
    public static function document(Module $module): string
    {
        $parts = [$module->getName(), $module->getName(), (string) $module->getCategory(), (string) $module->getDescription()];
        foreach ($module->getCoverages() as $coverage) {
            $parts[] = $coverage->getFeature()->getLabelFr();
            $parts[] = (string) $coverage->getFeature()->getLabelEn();
        }

        return implode(' ', $parts);
    }
}

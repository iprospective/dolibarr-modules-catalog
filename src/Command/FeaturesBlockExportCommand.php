<?php

namespace App\Command;

use App\Catalog\TextSimilarity;
use App\Entity\Feature;
use App\Entity\FeatureSimilarity;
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
 * Step 1 of the grouping of features (RM3868):
 * - computes the text similarity between features and stores the closest
 *   ones (FeatureSimilarity, a DEGREE, shown on the feature pages);
 * - forms BLOCKS of candidates (connected components of the pairs above a
 *   threshold; a too large component is split again with a stricter
 *   threshold, so that a block stays readable at a glance);
 * - exports the blocks, packed in jobs, for an agent to partition each block
 *   into equivalence classes (app:features:group-import).
 * A feature similar to no other stays alone: its own class.
 */
#[AsCommand(name: 'app:features:block-export', description: 'Similarité entre fonctionnalités + blocs de candidates à regrouper (lots JSON).')]
final class FeaturesBlockExportCommand extends Command
{
    public function __construct(
        private readonly FeatureRepository $features,
        private readonly TextSimilarity $similarity,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('dir', InputArgument::REQUIRED, 'Dossier de sortie')
            ->addOption('min-score', null, InputOption::VALUE_REQUIRED, 'Similarité minimale gardée (degré affiché)', '0.3')
            ->addOption('edge-score', null, InputOption::VALUE_REQUIRED, 'Similarité minimale pour mettre deux fonctionnalités dans le même bloc', '0.45')
            ->addOption('max-block', null, InputOption::VALUE_REQUIRED, 'Taille maximale d\'un bloc', '60')
            ->addOption('job-size', null, InputOption::VALUE_REQUIRED, 'Fonctionnalités par lot exporté', '400');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        /** @var array<string, Feature> $byRef */
        $byRef = [];
        $docs = [];
        foreach ($this->features->createQueryBuilder('f')->leftJoin('f.sourceModule', 'm')->addSelect('m')->getQuery()->toIterable() as $f) {
            if ($f->isGrouped() || $f->isCanonicalConfirmed()) {
                continue;
            }
            $byRef[$f->getRef()] = $f;
            $docs[$f->getRef()] = implode(' ', [$f->getLabelFr(), $f->getLabelFr(), (string) $f->getLabelEn(), (string) $f->getLabelEn(), mb_substr((string) $f->getDescription(), 0, 200)]);
        }
        $io->writeln(sprintf('%d fonctionnalités comparées…', count($docs)));
        $neighbours = $this->similarity->topSimilar($docs, 12, (float) $input->getOption('min-score'));

        // 1. degree of similarity, kept for the feature pages
        $this->em->createQuery('DELETE FROM '.FeatureSimilarity::class.' s')->execute();
        $pairs = 0;
        foreach ($neighbours as $ref => $list) {
            foreach ($list as $n) {
                $this->em->persist(new FeatureSimilarity($byRef[$ref], $byRef[$n['id']], $n['score']));
                if (0 === ++$pairs % 2000) {
                    $this->em->flush();
                }
            }
        }
        $this->em->flush();

        // 2. blocks
        $edges = [];
        foreach ($neighbours as $ref => $list) {
            foreach ($list as $n) {
                $a = min($ref, $n['id']);
                $b = max($ref, $n['id']);
                $edges[$a."\0".$b] = max($edges[$a."\0".$b] ?? 0, $n['score']);
            }
        }
        $blocks = $this->split(array_keys($docs), $edges, (float) $input->getOption('edge-score'), (int) $input->getOption('max-block'));
        $blocks = array_values(array_filter($blocks, static fn (array $b) => count($b) >= 2));
        usort($blocks, static fn ($a, $b) => count($b) <=> count($a));

        // 3. jobs
        $dir = rtrim((string) $input->getArgument('dir'), '/');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $jobSize = (int) $input->getOption('job-size');
        $jobs = [];
        $current = [];
        $count = 0;
        foreach ($blocks as $i => $block) {
            if ($count > 0 && $count + count($block) > $jobSize) {
                $jobs[] = $current;
                $current = [];
                $count = 0;
            }
            $current[] = ['block' => $i + 1, 'features' => array_map(fn (string $ref) => $this->describe($byRef[$ref]), $block)];
            $count += count($block);
        }
        if ([] !== $current) {
            $jobs[] = $current;
        }
        foreach ($jobs as $j => $job) {
            file_put_contents(sprintf('%s/blocks-%03d.json', $dir, $j + 1), json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $inBlocks = array_sum(array_map('count', $blocks));
        $io->success(sprintf('%d paire(s) de similarité gardée(s) ; %d bloc(s) de 2 à %d fonctionnalités (%d au total, %d seules) en %d lot(s) → %s',
            $pairs, count($blocks), [] === $blocks ? 0 : count($blocks[0]), $inBlocks, count($docs) - $inBlocks, count($jobs), $dir));

        return Command::SUCCESS;
    }

    /**
     * Connected components of the edges above $threshold; a component larger
     * than $max is split again with a stricter threshold.
     *
     * @return list<list<string>>
     */
    private function split(array $nodes, array $edges, float $threshold, int $max): array
    {
        $parent = array_combine($nodes, $nodes);
        $find = function (string $x) use (&$parent, &$find): string {
            return $parent[$x] === $x ? $x : ($parent[$x] = $find($parent[$x]));
        };
        $inSet = array_flip($nodes);
        foreach ($edges as $key => $score) {
            [$a, $b] = explode("\0", $key);
            if ($score >= $threshold && isset($inSet[$a], $inSet[$b])) {
                $parent[$find($a)] = $find($b);
            }
        }
        $components = [];
        foreach ($nodes as $n) {
            $components[$find($n)][] = $n;
        }
        $out = [];
        foreach ($components as $component) {
            if (count($component) <= $max) {
                $out[] = $component;
            } elseif ($threshold >= 0.9) {
                array_push($out, ...array_chunk($component, $max)); // nearly identical texts: plain chunks
            } else {
                array_push($out, ...$this->split($component, $edges, $threshold + 0.05, $max));
            }
        }

        return $out;
    }

    private function describe(Feature $f): array
    {
        return array_filter([
            'ref' => $f->getRef(),
            'fr' => $f->getLabelFr(),
            'en' => $f->getLabelEn(),
            'summary' => null !== $f->getDescription() ? mb_substr($f->getDescription(), 0, 160) : null,
            'module' => $f->getSourceModule()?->getName(),
            'referential' => Feature::ORIGIN_REFERENTIAL === $f->getOrigin() ? true : null,
        ], static fn ($v) => null !== $v);
    }
}

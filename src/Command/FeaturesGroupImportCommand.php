<?php

namespace App\Command;

use App\Editor\EditorNames;
use App\Entity\Feature;
use App\Entity\FeatureLink;
use App\Enum\FeatureLinkType;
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
 * Step 2 of the grouping of features (RM3868): imports the equivalence
 * classes an agent made in each block. Format (one entry per block):
 *   {"block": n, "classes": [{"label_fr", "label_en", "description", "members": [refs], "referential": ref|null}],
 *    "relations": [{"from": i, "to": j, "type": "includes|depends_on|alternative_to|overlaps", "confidence": 0-1}]}
 * A class of ≥ 2 members gets a canonical feature (the referential one if
 * any, else a new "grouped" feature); every member points DIRECTLY to it.
 * Relations become links between the classes' representatives (origin llm).
 * A membership confirmed by a human is never changed.
 */
#[AsCommand(name: 'app:features:group-import', description: 'Importe les classes d\'équivalence de fonctionnalités et leurs relations (lots JSON).')]
final class FeaturesGroupImportCommand extends Command
{
    public function __construct(
        private readonly FeatureRepository $features,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('files', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Fichiers JSON')
            ->addOption('min-confidence', null, InputOption::VALUE_REQUIRED, 'Confiance minimale des relations gardées', '0.5');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $min = (float) $input->getOption('min-confidence');
        $stats = ['blocks' => 0, 'classes' => 0, 'grouped' => 0, 'to_referential' => 0, 'members' => 0, 'relations' => 0, 'unknown_refs' => 0, 'duplicates' => 0, 'invalid' => 0, 'removed_empty' => 0];
        $usedRefs = [];
        // the members of each grouped feature before the import: a class left empty hands its links over
        // to the class its former members now belong to (RM4010)
        $former = [];
        foreach ($this->em->getConnection()->fetchAllNumeric("SELECT g.id, f.id FROM feature g JOIN feature f ON f.canonical_id = g.id WHERE g.origin = 'grouped'") as [$g, $f]) {
            $former[(int) $g][] = (int) $f;
        }
        $stats['links_moved'] = 0;

        foreach ($input->getArgument('files') as $file) {
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (!is_array($data) || !array_is_list($data)) {
                ++$stats['invalid'];
                continue;
            }
            foreach ($data as $block) {
                if (!is_array($block) || !is_array($block['classes'] ?? null)) {
                    ++$stats['invalid'];
                    continue;
                }
                ++$stats['blocks'];
                $seen = [];
                $representatives = [];
                foreach ($block['classes'] as $i => $class) {
                    $members = [];
                    foreach ((array) ($class['members'] ?? []) as $ref) {
                        if (!is_string($ref) || isset($seen[$ref])) {
                            ++$stats['duplicates'];
                            continue;
                        }
                        $seen[$ref] = true;
                        $f = $this->features->findOneByRef($ref);
                        if (null === $f) {
                            ++$stats['unknown_refs'];
                            continue;
                        }
                        $members[] = $f;
                    }
                    if ([] === $members) {
                        $representatives[$i] = null;
                        continue;
                    }
                    ++$stats['classes'];
                    $canonical = $this->canonicalFor($class, $members, $usedRefs, $stats);
                    foreach ($members as $m) {
                        if ($m->isCanonicalConfirmed() || $m === $canonical) {
                            continue;
                        }
                        $m->setCanonical($canonical);
                        if (null !== $canonical) {
                            ++$stats['members'];
                        }
                    }
                    $representatives[$i] = $canonical ?? $members[0];
                }

                foreach ((array) ($block['relations'] ?? []) as $rel) {
                    $type = FeatureLinkType::tryFrom((string) ($rel['type'] ?? ''));
                    $from = $representatives[$rel['from'] ?? -1] ?? null;
                    $to = $representatives[$rel['to'] ?? -1] ?? null;
                    $confidence = (float) ($rel['confidence'] ?? 0);
                    if (null === $type || null === $from || null === $to || $from === $to || $confidence < $min) {
                        continue;
                    }
                    $exists = false;
                    foreach ($from->getLinks() as $l) {
                        $exists = $exists || ($l->getTarget() === $to && $l->getType() === $type);
                    }
                    if (!$exists) {
                        $from->addLink((new FeatureLink($from, $to, $type))->setOrigin('llm')->setConfidence(round($confidence, 2)));
                        ++$stats['relations'];
                    }
                }
                $this->em->flush();
            }
        }

        // grouped features left without any member are removed, their links moved first onto the class
        // most of their former members now belong to (else onto the first of them): never lost in the cascade
        $db = $this->em->getConnection();
        foreach ($this->features->findBy(['origin' => Feature::ORIGIN_GROUPED]) as $g) {
            if (0 !== $this->features->count(['canonical' => $g])) {
                continue;
            }
            $members = $former[(int) $g->getId()] ?? [];
            if ([] !== $members) {
                $now = $db->fetchAllKeyValue('SELECT id, COALESCE(canonical_id, id) FROM feature WHERE id IN (?)', [$members], [\Doctrine\DBAL\ArrayParameterType::INTEGER]);
                if ([] !== $now) {
                    $votes = array_count_values(array_map('intval', $now));
                    arsort($votes);
                    $stats['links_moved'] += $this->features->moveLinks((int) $g->getId(), (int) array_key_first($votes));
                }
            }
            $this->em->remove($g);
            ++$stats['removed_empty'];
        }
        $this->em->flush();

        $io->definitionList(
            ['Blocs' => $stats['blocks']],
            ['Liens repris des regroupements vidés' => $stats['links_moved']],
            ['Classes' => $stats['classes']],
            ['… nouvelles fonctionnalités regroupées' => $stats['grouped']],
            ['… rattachées à une fonctionnalité du référentiel' => $stats['to_referential']],
            ['Formulations rattachées à une classe' => $stats['members']],
            ['Relations ajoutées entre classes' => $stats['relations']],
            ['Références inconnues / en double' => $stats['unknown_refs'].' / '.$stats['duplicates']],
            ['Regroupements vidés supprimés' => $stats['removed_empty']],
        );
        $io->success('Import terminé — classes et relations marquées « llm », à confirmer.');

        return Command::SUCCESS;
    }

    /** @param Feature[] $members */
    private function canonicalFor(array $class, array $members, array &$usedRefs, array &$stats): ?Feature
    {
        // 1. the referential feature of the class, if any
        foreach ($members as $m) {
            if (Feature::ORIGIN_REFERENTIAL === $m->getOrigin() && ($class['referential'] ?? null) === $m->getRef()) {
                ++$stats['to_referential'];

                return $m;
            }
        }
        if (count($members) < 2) {
            return null;
        }
        // 2. a grouped feature a member already points to (regrouping keeps it)
        $canonical = null;
        foreach ($members as $m) {
            if (null !== $m->getCanonical() && $m->getCanonical()->isGrouped()) {
                $canonical = $m->getCanonical();
                break;
            }
        }
        $labelFr = is_string($class['label_fr'] ?? null) && '' !== trim($class['label_fr']) ? trim($class['label_fr']) : $members[0]->getLabelFr();
        $labelEn = is_string($class['label_en'] ?? null) && '' !== trim($class['label_en']) ? trim($class['label_en']) : $members[0]->getLabelEn();
        if (null === $canonical) {
            $base = 'g.'.str_replace('-', '_', EditorNames::slug($labelEn ?? $labelFr));
            $ref = $base;
            for ($n = 2; isset($usedRefs[$ref]) || null !== $this->features->findOneByRef($ref); ++$n) {
                $ref = $base.'_'.$n;
            }
            $usedRefs[$ref] = true;
            $canonical = (new Feature(substr($ref, 0, 191), mb_substr($labelFr, 0, 255)))->setOrigin(Feature::ORIGIN_GROUPED);
            $this->em->persist($canonical);
            ++$stats['grouped'];
        }
        $domains = array_count_values(array_filter(array_map(static fn (Feature $m) => $m->getDomain(), $members)));
        arsort($domains);
        $canonical->setLabelFr(mb_substr($labelFr, 0, 255))
            ->setLabelEn(null !== $labelEn ? mb_substr($labelEn, 0, 255) : null)
            ->setDescription(is_string($class['description'] ?? null) && !preg_match('/^(Fonctionnalité|Capacité)\b/u', $class['description']) ? mb_substr($class['description'], 0, 1000) : $canonical->getDescription())
            ->setDomain(array_key_first($domains) ?? $canonical->getDomain());

        return $canonical;
    }
}

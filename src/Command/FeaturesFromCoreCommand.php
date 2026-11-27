<?php

namespace App\Command;

use App\Editor\EditorNames;
use App\Entity\CoreProposal;
use App\Entity\Feature;
use App\Entity\FeatureCoreLink;
use App\Enum\CoverageOrigin;
use App\Repository\FeatureRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Turns the features read in core PRs / issues outside the referential
 * (CoreProposal::extractedFeatures) into features of origin "requested",
 * linked to their item. Most are implemented by no module: they make the
 * "not implemented" list. Idempotent (ref r.<number>.<slug>).
 */
#[AsCommand(name: 'app:features:from-core', description: 'Crée les fonctionnalités « demandées » relevées dans les PR et tickets du cœur.')]
final class FeaturesFromCoreCommand extends Command
{
    public function __construct(
        private readonly FeatureRepository $features,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $created = 0;
        $links = 0;
        $items = $this->em->getRepository(CoreProposal::class)->createQueryBuilder('p')
            ->where('p.classifiedAt IS NOT NULL')->getQuery()->getResult();
        $known = [];
        foreach ($items as $item) {
            foreach ($item->getExtractedFeatures() as $label) {
                $ref = substr('r.'.$item->getNumber().'.'.str_replace('-', '_', EditorNames::slug($label)), 0, 191);
                if (isset($known[$ref])) {
                    continue;
                }
                $known[$ref] = true;
                $feature = $this->features->findOneByRef($ref);
                if (null === $feature) {
                    $feature = (new Feature($ref, mb_substr($label, 0, 255)))->setLabelEn(mb_substr($label, 0, 255))->setOrigin(Feature::ORIGIN_REQUESTED);
                    $this->em->persist($feature);
                    ++$created;
                    $link = (new FeatureCoreLink($feature, $item, CoverageOrigin::Llm))->setConfidence(0.8)->setEvidence('llm:extracted-from-core');
                    $this->em->persist($link);
                    ++$links;
                }
            }
            if (0 === $created % 500) {
                $this->em->flush();
            }
        }
        $this->em->flush();
        $io->success(sprintf('%d fonctionnalité(s) demandée(s) créée(s), %d lien(s) vers le cœur.', $created, $links));

        return Command::SUCCESS;
    }
}

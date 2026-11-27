<?php

namespace App\Command;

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

#[AsCommand(name: 'app:compute:similarity', description: 'Recalcule les modules similaires (texte : nom, catégorie, description, fonctionnalités).')]
final class ComputeSimilarityCommand extends Command
{
    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly TextSimilarity $similarity,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('top', null, InputOption::VALUE_REQUIRED, 'Nombre de modules similaires gardés par module', '8')
            ->addOption('min-score', null, InputOption::VALUE_REQUIRED, 'Score minimal (0–1)', '0.2');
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
        $result = $this->similarity->topSimilar($documents, (int) $input->getOption('top'), (float) $input->getOption('min-score'));

        $this->em->createQuery('DELETE FROM '.ModuleSimilarity::class.' s')->execute();
        $pairs = 0;
        foreach ($result as $key => $list) {
            foreach ($list as $item) {
                $this->em->persist(new ModuleSimilarity($byKey[$key], $byKey[$item['id']], $item['score'], $item['terms']));
                ++$pairs;
            }
        }
        $this->em->flush();
        $io->success(sprintf('%d module(s) comparés, %d avec des modules similaires, %d paire(s).', count($documents), count($result), $pairs));

        return Command::SUCCESS;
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

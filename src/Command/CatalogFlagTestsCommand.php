<?php

namespace App\Command;

use App\Catalog\TestModuleDetector;
use App\Entity\Module;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Flags the test and template modules (TestModuleDetector). A decision of an administrator
 * ("admin:test" / "admin:real", module page) is never overridden; an "auto:" flag that no
 * longer matches is removed.
 */
#[AsCommand(name: 'app:catalog:flag-tests', description: 'Repère les modules de test et les modèles (myModule, Test…).')]
final class CatalogFlagTestsCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly TestModuleDetector $detector)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Montrer sans enregistrer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dry = (bool) $input->getOption('dry-run');
        $rows = [];
        $changed = 0;
        // decisions of the administrators, kept by key (they survive the reloads of the catalogue)
        $decided = [];
        foreach ($this->em->getRepository(\App\Entity\StatusDecision::class)->findBy(['targetType' => 'module', 'field' => 'test']) as $d) {
            $decided[$d->getTargetKey()] = 'admin:'.$d->getValue();
        }
        foreach ($this->em->createQuery('SELECT m, s FROM '.Module::class.' m LEFT JOIN m.sources s WHERE m.core = false')->getResult() as $module) {
            /** @var Module $module */
            if (isset($decided[$module->getModuleKey()])) {
                $flag = $decided[$module->getModuleKey()];
            } elseif ($module->isTestDecided()) {
                continue;
            } else {
                $rule = $this->detector->detect($module);
                $flag = null === $rule ? null : 'auto:'.$rule;
            }
            if ($flag !== $module->getTestFlag()) {
                ++$changed;
                $rows[] = [$module->getModuleKey(), $module->getName(), $module->getTestFlag() ?? '—', $flag ?? '—', $module->getSources()->count()];
                if (!$dry) {
                    $module->setTestFlag($flag);
                }
            }
        }
        if (!$dry) {
            $this->em->flush();
        }
        $io->table(['Clé', 'Nom', 'Avant', 'Après', 'Sources'], $rows);
        $io->success(sprintf('%d module(s) changé(s)%s.', $changed, $dry ? ' (simulation)' : ''));

        return Command::SUCCESS;
    }
}

<?php

namespace App\Command;

use App\Catalog\ModuleCatalogUpdater;
use App\Entity\Module;
use App\Repository\ModuleRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Merges store-only modules (dolistore-<id>, dolibiz-<id>…) into the module catalogued from a
 * descriptor (local or GitHub) when their normalized names match one and only
 * one such module. Ambiguous groups are listed for a human, never merged.
 */
#[AsCommand(name: 'app:catalog:dedupe', description: 'Fusionne les fiches Dolistore avec le module de même nom connu par son descripteur.')]
final class CatalogDedupeCommand extends Command
{
    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly ModuleCatalogUpdater $updater,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Afficher sans fusionner');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        /** @var array<string, array{store: Module[], described: Module[]}> $groups */
        $groups = [];
        foreach ($this->modules->findBy(['core' => false]) as $module) {
            $storeOnly = $module->isStoreOnly();
            $names = array_unique(array_filter([
                ModuleCatalogUpdater::normalizeName($module->getName()),
                $storeOnly ? null : $module->getModuleKey(),
            ], static fn ($n) => null !== $n && strlen($n) >= 4));
            foreach ($names as $name) {
                $groups[$name][$storeOnly ? 'store' : 'described'][$module->getModuleKey()] = $module;
            }
        }

        $merged = 0;
        $ambiguous = [];
        $done = [];
        foreach ($groups as $name => $group) {
            $store = array_filter($group['store'] ?? [], static fn (Module $m) => !isset($done[$m->getModuleKey()]));
            $described = $group['described'] ?? [];
            if ([] === $store || [] === $described) {
                continue;
            }
            if (count($described) > 1 || count($store) > 1) {
                $ambiguous[] = [$name, implode(', ', array_keys($described)), implode(', ', array_keys($store))];
                continue;
            }
            $into = reset($described);
            $from = reset($store);
            $fromTypes = array_map(static fn ($s) => $s->getType(), $from->getSources()->toArray());
            if ([] !== array_filter($fromTypes, static fn ($t) => null !== $into->findSource($t))) {
                $ambiguous[] = [$name, $into->getModuleKey().' (déjà rattaché à une fiche)', $from->getModuleKey()];
                continue;
            }
            $io->writeln(sprintf('  %s ← %s « %s »', $into->getModuleKey(), $from->getModuleKey(), $from->getName()));
            if (!$input->getOption('dry-run')) {
                $this->updater->mergeInto($from, $into);
            }
            $done[$from->getModuleKey()] = true;
            ++$merged;
        }
        if (!$input->getOption('dry-run')) {
            $this->updater->flush();
        }

        if ([] !== $ambiguous) {
            $io->section('Cas ambigus — à trancher à la main');
            $io->table(['Nom normalisé', 'Modules (descripteur)', 'Fiches Dolistore'], $ambiguous);
        }
        $io->success(sprintf('%d fusion(s)%s.', $merged, $input->getOption('dry-run') ? ' (simulation)' : ''));

        return Command::SUCCESS;
    }
}

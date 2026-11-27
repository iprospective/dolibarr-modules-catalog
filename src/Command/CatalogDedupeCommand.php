<?php

namespace App\Command;

use App\Catalog\DuplicateFinder;
use App\Catalog\ModuleCatalogUpdater;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Merges the entries of a module catalogued twice when it is SURE (see DuplicateFinder); the
 * other suspected pairs are left to a human, on the admin page /admin/doublons (or in a CSV).
 */
#[AsCommand(name: 'app:catalog:dedupe', description: 'Rapproche les fiches d\'un même module (boutiques ↔ code, fiches par version) ; ne fusionne que les cas sûrs.')]
final class CatalogDedupeCommand extends Command
{
    public function __construct(
        private readonly DuplicateFinder $finder,
        private readonly ModuleCatalogUpdater $updater,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Afficher sans fusionner')
            ->addOption('candidates', null, InputOption::VALUE_REQUIRED, 'Écrire aussi les cas à trancher dans ce fichier CSV (sinon : page /admin/doublons)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dry = (bool) $input->getOption('dry-run');
        ['merges' => $merges, 'candidates' => $candidates] = $this->finder->find();

        foreach ($merges as $m) {
            $io->writeln(sprintf('  %s ← %s « %s » (%s)', $m['into']->getModuleKey(), $m['from']->getModuleKey(), $m['from']->getName(), $m['reason']));
        }
        if (!$dry) {
            $gone = [];
            foreach ($merges as $m) {
                // a listing merged into another one that is itself merged later: follow the chain
                $into = $m['into'];
                while (isset($gone[spl_object_id($into)])) {
                    $into = $gone[spl_object_id($into)];
                }
                $this->updater->mergeInto($m['from'], $into);
                $gone[spl_object_id($m['from'])] = $into;
            }
            $this->updater->flush();
        }

        $describe = static fn ($m) => sprintf('%s « %s » (%s)', $m->getModuleKey(), mb_strimwidth($m->getName(), 0, 60, '…'), $m->getEditorName() ?? '?');
        if ([] !== $candidates) {
            $io->section(sprintf('%d paire(s) à trancher à la main (non fusionnées) : page /admin/doublons', count($candidates)));
            if ($output->isVerbose()) {
                $io->table(['Fiche', 'Peut-être la même que', 'Pourquoi', 'Score'], array_map(static fn ($c) => [$describe($c['a']), $describe($c['b']), $c['reason'], $c['score']], $candidates));
            }
            if (null !== $file = $input->getOption('candidates')) {
                $fh = fopen($file, 'w');
                fputcsv($fh, ['fiche', 'candidat', 'raison', 'score'], ',', '"', '');
                foreach ($candidates as $c) {
                    fputcsv($fh, [$describe($c['a']), $describe($c['b']), $c['reason'], $c['score']], ',', '"', '');
                }
                fclose($fh);
                $io->writeln('Écrit dans '.$file);
            }
        }
        $io->success(sprintf('%d fusion(s)%s.', count($merges), $dry ? ' (simulation)' : ''));

        return Command::SUCCESS;
    }
}

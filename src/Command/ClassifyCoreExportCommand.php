<?php

namespace App\Command;

use App\Entity\CoreProposal;
use App\Repository\CoreProposalRepository;
use App\Repository\FeatureRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Exports core PRs / issues (title, labels, description) with the referential,
 * as JSON batches, to be mapped onto features outside the application
 * (app:classify:core-import).
 */
#[AsCommand(name: 'app:classify:core-export', description: 'Exporte les PR et tickets du cœur (titre, étiquettes, description) en lots JSON pour les relier aux fonctionnalités.')]
final class ClassifyCoreExportCommand extends Command
{
    public function __construct(
        private readonly CoreProposalRepository $items,
        private readonly FeatureRepository $features,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('dir', InputArgument::REQUIRED, 'Dossier de sortie')
            ->addOption('kind', null, InputOption::VALUE_REQUIRED, 'pr, issue ou all', 'all')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Toutes, pas seulement les nouveautés / demandes de fonctionnalité')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Éléments par lot', '150')
            ->addOption('body-chars', null, InputOption::VALUE_REQUIRED, 'Longueur maximale de la description exportée', '1500')
            ->addOption('reclassify', null, InputOption::VALUE_NONE, 'Inclure les éléments déjà reliés par un classement');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $referential = [];
        foreach ($this->features->search(null, false) as $feature) {
            $referential[$feature->getRef()] = trim(($feature->getLabelEn() ?? $feature->getLabelFr()).' — '.(string) $feature->getDescription(), ' —');
        }
        $qb = $this->items->createQueryBuilder('p')->orderBy('p.number', 'DESC');
        $kind = (string) $input->getOption('kind');
        if (in_array($kind, [CoreProposal::KIND_PR, CoreProposal::KIND_ISSUE], true)) {
            $qb->andWhere('p.kind = :kind')->setParameter('kind', $kind);
        }
        if (!$input->getOption('all')) {
            $qb->andWhere('p.featureLike = true');
        }
        if (!$input->getOption('reclassify')) {
            $qb->andWhere('p.classifiedAt IS NULL');
        }
        $chars = (int) $input->getOption('body-chars');
        $items = [];
        foreach ($qb->getQuery()->toIterable() as $p) {
            $body = (string) preg_replace(['/<!--.*?-->/s', '/\n{3,}/'], ['', "\n\n"], (string) $p->getBody());
            $items[] = [
                'number' => $p->getNumber(),
                'kind' => $p->getKind(),
                'text' => trim(sprintf("%s #%d: %s\nLabels: %s\n%s", 'pr' === $p->getKind() ? 'Pull request' : 'Issue', $p->getNumber(), $p->getTitle(), implode(', ', $p->getLabels()) ?: '-', mb_substr($body, 0, $chars))),
            ];
        }
        $dir = rtrim((string) $input->getArgument('dir'), '/');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($dir.'/referential.json', json_encode($referential, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $batches = array_chunk($items, max(1, (int) $input->getOption('batch-size')));
        foreach ($batches as $i => $batch) {
            file_put_contents(sprintf('%s/core-%03d.json', $dir, $i + 1), json_encode($batch, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $io->success(sprintf('%d élément(s) en %d lot(s) → %s', count($items), count($batches), $dir));

        return Command::SUCCESS;
    }
}

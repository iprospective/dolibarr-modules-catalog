<?php

namespace App\Command;

use App\Catalog\DomainTaxonomy;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Exports the features to file under a functional domain, in JSON batches for agents (consigne :
 * docs/agents/06-feature-domains.md, copied with the taxonomy into <dir>/INSTRUCTIONS.md).
 * Only representatives are exported (equivalence classes and features outside any class): the
 * members of a class receive the domain of their class at import.
 */
#[AsCommand(name: 'app:features:domain-export', description: 'Exporte les fonctionnalités à ranger par domaine (lots JSON pour agents).')]
final class FeaturesDomainExportCommand extends Command
{
    public function __construct(
        private readonly Connection $db,
        private readonly DomainTaxonomy $taxonomy,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('dir', InputArgument::REQUIRED, 'Dossier de sortie')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Fonctionnalités par lot', '600')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Inclure celles qui ont déjà un domaine');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dir = rtrim((string) $input->getArgument('dir'), '/');
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            throw new \RuntimeException("Impossible de créer $dir");
        }
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT f.ref, f.label_fr, f.label_en, f.description, f.origin, m.name AS module, m.category,
                   (SELECT string_agg(x.label_fr, ' | ') FROM (SELECT label_fr FROM feature WHERE canonical_id = f.id ORDER BY id LIMIT 3) x) AS members
            FROM feature f LEFT JOIN module m ON m.id = f.source_module_id
            WHERE f.canonical_id IS NULL AND (:all OR f.domain IS NULL)
            ORDER BY f.origin, f.id
            SQL, ['all' => (bool) $input->getOption('all')], ['all' => \Doctrine\DBAL\ParameterType::BOOLEAN]);

        $items = array_map(static function (array $r): array {
            $item = ['ref' => $r['ref'], 'fr' => $r['label_fr']];
            if (null !== $r['label_en'] && $r['label_en'] !== $r['label_fr']) {
                $item['en'] = $r['label_en'];
            }
            if ('requested' === $r['origin'] && null !== $r['description']) {
                $item['summary'] = mb_strimwidth(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['description']))), 0, 140, '…');
            }
            if (null !== $r['module']) {
                $item['module'] = $r['module'];
            }
            if (null !== $r['category']) {
                $item['category'] = $r['category'];
            }
            if (null !== $r['members']) {
                $item['members'] = $r['members'];
            }

            return $item;
        }, $rows);

        $batches = array_chunk($items, max(1, (int) $input->getOption('batch-size')));
        foreach ($batches as $i => $batch) {
            file_put_contents(sprintf('%s/features-%03d.json', $dir, $i + 1), json_encode($batch, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $consigne = (string) file_get_contents($this->projectDir.'/docs/agents/06-feature-domains.md');
        $consigne = substr($consigne, (int) strpos($consigne, '# Assigning'));
        file_put_contents($dir.'/INSTRUCTIONS.md', $consigne."\n".$this->taxonomy->asText()."\n");

        $io->success(sprintf('%d fonctionnalité(s) en %d lot(s) → %s (consigne : INSTRUCTIONS.md)', count($items), count($batches), $dir));

        return Command::SUCCESS;
    }
}

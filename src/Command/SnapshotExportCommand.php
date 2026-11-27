<?php

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

/**
 * Dated snapshot of the collected and derived data — only the data we use,
 * not the web pages: one gzipped JSON-lines file per dataset in
 * <dir>/<YYYY-MM-DD_HHMM>/ plus a manifest (date, code version, row counts).
 * It is the durable, readable cache of the crawls; the database can be
 * rebuilt from it (or restored from the pg_dump kept next to it).
 */
#[AsCommand(name: 'app:snapshot:export', description: 'Instantané daté des données collectées et dérivées (JSONL gzip + manifeste).')]
final class SnapshotExportCommand extends Command
{
    /** dataset => SQL (one JSON object per row) */
    private const DATASETS = [
        'modules' => 'SELECT m.*, e.slug AS editor_slug FROM module m LEFT JOIN editor e ON e.id = m.editor_id ORDER BY m.id',
        'module_sources' => 'SELECT s.id, m.module_key, s.type, s.reference, s.payload, s.fetched_at FROM module_source s JOIN module m ON m.id = s.module_id ORDER BY s.id',
        'module_releases' => 'SELECT r.id, m.module_key, r.version, r.dolibarr_min, r.dolibarr_max, r.php_min, r.released_at, r.seen_at FROM module_release r JOIN module m ON m.id = r.module_id ORDER BY r.id',
        'module_dependencies' => 'SELECT m.module_key, d.type, d.target_key, d.target_class_name FROM module_dependency d JOIN module m ON m.id = d.module_id ORDER BY d.id',
        'editors' => 'SELECT * FROM editor ORDER BY id',
        'features' => 'SELECT f.*, sm.module_key AS source_module_key, c.ref AS canonical_ref FROM feature f LEFT JOIN module sm ON sm.id = f.source_module_id LEFT JOIN feature c ON c.id = f.canonical_id ORDER BY f.id',
        'feature_links' => 'SELECT s.ref AS source_ref, t.ref AS target_ref, l.type, l.origin, l.confidence FROM feature_link l JOIN feature s ON s.id = l.source_id JOIN feature t ON t.id = l.target_id ORDER BY l.id',
        'coverages' => 'SELECT m.module_key, f.ref AS feature_ref, c.degree, c.origin, c.confidence, c.evidence, c.since, c.validated FROM coverage c JOIN module m ON m.id = c.module_id JOIN feature f ON f.id = c.feature_id ORDER BY c.id',
        'core_items' => 'SELECT * FROM core_proposal ORDER BY repository, number',
        'feature_core_links' => 'SELECT f.ref AS feature_ref, p.number, p.kind, l.origin, l.confidence, l.evidence, l.validated FROM feature_core_link l JOIN feature f ON f.id = l.feature_id JOIN core_proposal p ON p.id = l.item_id ORDER BY l.id',
        'people' => 'SELECT id, login, name FROM person ORDER BY id',
        'module_contributions' => 'SELECT p.login, p.name, m.module_key, c.commits, c.first_at, c.last_at FROM module_contribution c JOIN person p ON p.id = c.person_id JOIN module m ON m.id = c.module_id ORDER BY c.id',
        'module_similarities' => 'SELECT a.module_key, b.module_key AS similar_key, s.score, s.shared_terms FROM module_similarity s JOIN module a ON a.id = s.module_id JOIN module b ON b.id = s.similar_id ORDER BY s.id',
        'feature_similarities' => 'SELECT a.ref, b.ref AS similar_ref, s.score FROM feature_similarity s JOIN feature a ON a.id = s.feature_id JOIN feature b ON b.id = s.similar_id ORDER BY s.id',
    ];

    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('dir', InputArgument::REQUIRED, 'Dossier racine des instantanés (un sous-dossier daté est créé)')
            ->addOption('only', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Ne prendre que ces jeux de données');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $date = new \DateTimeImmutable();
        $dir = rtrim((string) $input->getArgument('dir'), '/').'/'.$date->format('Y-m-d_Hi');
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            $io->error('Impossible de créer '.$dir);

            return Command::FAILURE;
        }
        $only = $input->getOption('only');
        $counts = [];
        foreach (self::DATASETS as $name => $sql) {
            if ([] !== $only && !in_array($name, $only, true)) {
                continue;
            }
            $gz = gzopen($dir.'/'.$name.'.jsonl.gz', 'wb6');
            $n = 0;
            foreach ($this->db->executeQuery($sql)->iterateAssociative() as $row) {
                foreach ($row as $k => $v) {
                    if (is_string($v) && ('' !== $v) && ('[' === $v[0] || '{' === $v[0]) && null !== ($decoded = json_decode($v, true))) {
                        $row[$k] = $decoded; // JSON columns kept as JSON, not as strings
                    }
                }
                gzwrite($gz, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
                ++$n;
            }
            gzclose($gz);
            $counts[$name] = $n;
            $io->writeln(sprintf('  %-22s %8d', $name, $n));
        }
        $commit = new Process(['git', 'rev-parse', 'HEAD'], \dirname(__DIR__, 2));
        $commit->run();
        file_put_contents($dir.'/manifest.json', json_encode([
            'created_at' => $date->format(DATE_ATOM),
            'code_commit' => trim($commit->getOutput()) ?: null,
            'database' => $this->db->getDatabase(),
            'counts' => $counts,
            'format' => 'one JSON object per line, gzip; JSON columns decoded',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $io->success(sprintf('Instantané écrit : %s', $dir));

        return Command::SUCCESS;
    }
}

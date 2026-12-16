<?php

namespace App\Command;

use App\Quality\CoreApi\CoreCalls;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

/**
 * Where the core calls each hook, opens each context and starts each trigger (RM4205), read in the files
 * of its last release that mention them (git grep, then the parser) in a local clone of Dolibarr.
 */
#[AsCommand(name: 'app:core:calls-index', description: 'Indexe où le cœur appelle chaque hook, ouvre chaque contexte et déclenche chaque trigger (clone local de Dolibarr).')]
final class CoreCallsIndexCommand extends Command
{
    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('repository', null, InputOption::VALUE_REQUIRED, 'Clone local de Dolibarr (avec ses étiquettes)', '%kernel.project_dir%/../../repos/dolibarr.git')
            ->addOption('ref', null, InputOption::VALUE_REQUIRED, 'Version lue (par défaut la dernière publiée)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $repo = CoreIndexCommand::repository((string) $input->getOption('repository'));
        if (!is_dir($repo)) {
            $io->error('Clone de Dolibarr introuvable : '.$repo);

            return Command::FAILURE;
        }
        $releases = CoreIndexCommand::releases($repo, 3);
        array_pop($releases); // develop
        $ref = (string) ($input->getOption('ref') ?? end($releases));

        $grep = new Process(['git', '-C', $repo, 'grep', '-l', '-E', 'executeHooks\(|initHooks\(|call_trigger\(', $ref, '--', 'htdocs/*.php']);
        $grep->setTimeout(300);
        $grep->run();
        $paths = array_values(array_filter(array_map(static fn ($l) => substr($l, \strlen($ref) + 1), explode("\n", trim($grep->getOutput())))));
        $rows = [];
        foreach (array_chunk($paths, 200) as $chunk) {
            foreach (self::read($repo, $ref, $chunk) as $path => $code) {
                $file = substr($path, \strlen('htdocs/'));
                foreach (CoreCalls::parse($code) as $c) {
                    $k = $c['kind']."\0".$c['name']."\0".$file."\0".$c['function'];
                    if (isset($rows[$k])) {
                        ++$rows[$k][5];
                        continue;
                    }
                    $rows[$k] = [$c['kind'], $c['name'], mb_substr($file, 0, 255), mb_substr($c['function'], 0, 160), $c['line'], 1, json_encode($c['contexts']), $ref];
                }
            }
        }
        $this->db->beginTransaction();
        $this->db->executeStatement('DELETE FROM core_call');
        foreach (array_chunk(array_values($rows), 300) as $chunk) {
            $this->db->executeStatement('INSERT INTO core_call (kind, name, file, function, line, count, contexts, version) VALUES '.implode(', ', array_fill(0, \count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?)')), array_merge(...$chunk));
        }
        $this->db->commit();
        $by = array_count_values(array_column($rows, 0));
        $io->success(sprintf('%s : %d fichiers lus — %d appels de hooks, %d ouvertures de contextes, %d déclenchements de triggers.', $ref, \count($paths), $by['hook'] ?? 0, $by['context'] ?? 0, $by['trigger'] ?? 0));

        return Command::SUCCESS;
    }

    /** @return array<string, string> path => content, by git cat-file --batch */
    private static function read(string $repo, string $ref, array $paths): array
    {
        $cat = new Process(['git', '-C', $repo, 'cat-file', '--batch']);
        $cat->setInput(implode("\n", array_map(static fn ($p) => $ref.':'.$p, $paths))."\n");
        $cat->setTimeout(120);
        $cat->mustRun();
        $out = $cat->getOutput();
        $files = [];
        $pos = 0;
        foreach ($paths as $p) {
            $eol = strpos($out, "\n", $pos);
            if (false === $eol) {
                break;
            }
            $header = explode(' ', substr($out, $pos, $eol - $pos));
            if ('blob' !== ($header[1] ?? '')) {
                $pos = $eol + 1;
                continue;
            }
            $size = (int) $header[2];
            $files[$p] = substr($out, $eol + 1, $size);
            $pos = $eol + 1 + $size + 1;
        }

        return $files;
    }
}

<?php

namespace App\Command;

use App\Entity\CoreSymbol;
use App\Quality\CoreApi\PhpSymbols;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

/**
 * The API of the core of Dolibarr, version by version (RM4122): for the last release of each major
 * version (and develop, as the next one), every function, class, method and file of htdocs/, read
 * with a parser from the tags of a local clone of Dolibarr — never executed. Replaces core_symbol.
 */
#[AsCommand(name: 'app:core:index', description: 'API du cœur de Dolibarr par version majeure (fonctions, classes, méthodes, fichiers), pour la compatibilité calculée des modules.')]
final class CoreIndexCommand extends Command
{
    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('repository', null, InputOption::VALUE_REQUIRED, 'Clone local de Dolibarr (avec ses étiquettes)', '%kernel.project_dir%/../../repos/dolibarr.git')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Première version majeure indexée', '8')
            ->addOption('develop', null, InputOption::VALUE_REQUIRED, 'Branche de développement (la version suivante)', 'develop');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $repo = self::repository((string) $input->getOption('repository'));
        if (!is_dir($repo)) {
            $io->error('Clone de Dolibarr introuvable : '.$repo);

            return Command::FAILURE;
        }
        $releases = self::releases($repo, (int) $input->getOption('from'), (string) $input->getOption('develop'));

        /** @var array<string, array<string, array<int, string>>> $all kind => name => major => detail */
        $all = [];
        foreach ($releases as $major => $ref) {
            $t = microtime(true);
            $symbols = new PhpSymbols();
            $files = 0;
            $tmp = sys_get_temp_dir().'/dmc-core-'.$major.'-'.bin2hex(random_bytes(4));
            mkdir($tmp);
            try {
                $tar = Process::fromShellCommandline('git -C "$REPO" archive "$REF" htdocs | tar -x -C "$TMP"', null, ['REPO' => $repo, 'REF' => $ref, 'TMP' => $tmp]);
                $tar->setTimeout(600);
                $tar->mustRun();
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp.'/htdocs', \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $file) {
                    if (!$file->isFile() || 'php' !== strtolower($file->getExtension())) {
                        continue;
                    }
                    $rel = substr($file->getPathname(), \strlen($tmp.'/htdocs/'));
                    $all[CoreSymbol::FILE][strtolower($rel)][$major] = '';
                    PhpSymbols::parse((string) file_get_contents($file->getPathname()), $symbols);
                    ++$files;
                }
            } finally {
                (new Process(['rm', '-rf', '--', $tmp]))->run();
            }
            foreach ($symbols->functions as $name => [$req, $total]) {
                $all[CoreSymbol::FUNCTION][$name][$major] = $req.','.$total;
            }
            // « parent|trait,trait »: where its inherited methods come from
            foreach ($symbols->classes as $name => $parent) {
                $all[CoreSymbol::KLASS][$name][$major] = $parent.(isset($symbols->traits[$name]) ? '|'.implode(',', $symbols->traits[$name]) : '');
            }
            foreach ($symbols->methods as $name => [$req, $total, $ret]) {
                $all[CoreSymbol::METHOD][$name][$major] = $req.','.$total.','.($ret ? 1 : 0);
            }
            $io->writeln(sprintf('%2d (%s) : %d fichiers, %d fonctions, %d classes, %d méthodes — %.0f s', $major, $ref, $files, \count($symbols->functions), \count($symbols->classes), \count($symbols->methods), microtime(true) - $t));
        }

        $this->db->beginTransaction();
        $this->db->executeStatement('DELETE FROM core_symbol');
        $n = 0;
        foreach ($all as $kind => $names) {
            foreach (array_chunk($names, 500, true) as $chunk) {
                $values = $params = [];
                foreach ($chunk as $name => $byMajor) {
                    $values[] = '(?, ?, ?, ?)';
                    array_push($params, $kind, mb_substr((string) $name, 0, 300), json_encode(array_keys($byMajor)), json_encode(array_map('strval', $byMajor), JSON_FORCE_OBJECT));
                }
                $this->db->executeStatement('INSERT INTO core_symbol (kind, name, versions, detail) VALUES '.implode(', ', $values).' ON CONFLICT (kind, name) DO NOTHING', $params);
                $n += \count($chunk);
            }
        }
        $this->db->commit();
        $io->success(sprintf('%d symboles du cœur indexés, versions %d à %d (develop).', $n, min(array_keys($releases)), max(array_keys($releases))));

        return Command::SUCCESS;
    }

    /**
     * The last release of each major version from $from, and the development branch as the next one.
     *
     * @return array<int, string> major => tag (or branch)
     */
    public static function releases(string $repo, int $from, string $develop = 'develop'): array
    {
        $p = new Process(['git', '-C', $repo, 'tag', '-l']);
        $p->mustRun();
        $releases = [];
        foreach (explode("\n", trim($p->getOutput())) as $tag) {
            if (preg_match('/^(\d+)\.0\.(\d+)$/', $tag, $m) && (int) $m[1] >= $from) {
                if (!isset($releases[(int) $m[1]]) || version_compare($tag, $releases[(int) $m[1]], '>')) {
                    $releases[(int) $m[1]] = $tag;
                }
            }
        }
        ksort($releases);
        if ([] !== $releases) {
            $releases[max(array_keys($releases)) + 1] = $develop;
        }

        return $releases;
    }

    /** The path of the clone given as option, %kernel.project_dir% resolved. */
    public static function repository(string $option): string
    {
        return str_starts_with($option, '%kernel.project_dir%') ? \dirname(__DIR__, 2).substr($option, \strlen('%kernel.project_dir%')) : $option;
    }

    private function git(string $repo, array $args): string
    {
        $p = new Process(['git', '-C', $repo, ...$args]);
        $p->mustRun();

        return $p->getOutput();
    }
}

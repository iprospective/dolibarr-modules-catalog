<?php

namespace App\Command;

use App\Dolibarr\DescriptorParser;
use App\Entity\Module;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

/**
 * The modules of the core and their dependencies, version by version (RM4204): the descriptors
 * (htdocs/core/modules/mod*.class.php) read with the parser at the last release of each major version
 * of a local clone of Dolibarr, and develop as the next one — never executed. « Required by » is turned
 * into « depends on » from the other side, so that each version has one list of arrows.
 */
#[AsCommand(name: 'app:core:modules-index', description: 'Indexe les modules du cœur et leurs dépendances, version par version (clone local de Dolibarr).')]
final class CoreModulesIndexCommand extends Command
{
    public function __construct(private readonly Connection $db, private readonly DescriptorParser $parser)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('repository', null, InputOption::VALUE_REQUIRED, 'Clone local de Dolibarr (avec ses étiquettes)', '%kernel.project_dir%/../../repos/dolibarr.git')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Première version majeure indexée', '4')
            ->addOption('develop', null, InputOption::VALUE_REQUIRED, 'Branche de développement (la version suivante)', 'develop');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $repo = CoreIndexCommand::repository((string) $input->getOption('repository'));
        if (!is_dir($repo)) {
            $io->error('Clone de Dolibarr introuvable : '.$repo);

            return Command::FAILURE;
        }
        $rows = [];
        foreach (CoreIndexCommand::releases($repo, (int) $input->getOption('from'), (string) $input->getOption('develop')) as $major => $ref) {
            $modules = self::versionModules($this->parser, self::descriptors($repo, $ref));
            foreach ($modules as $key => $m) {
                $rows[] = [$major, $key, $m['name'], $m['family'], json_encode($m['depends']), json_encode($m['conflicts'])];
            }
            $io->writeln(sprintf('%2d (%s) : %d modules, %d dépendances', $major, $ref, \count($modules), array_sum(array_map(static fn ($m) => \count($m['depends']), $modules))));
        }
        if ([] === $rows) {
            $io->error('Aucune version trouvée.');

            return Command::FAILURE;
        }
        $this->db->beginTransaction();
        $this->db->executeStatement('DELETE FROM core_module_version');
        foreach (array_chunk($rows, 300) as $chunk) {
            $this->db->executeStatement('INSERT INTO core_module_version (major, module_key, name, family, depends, conflicts) VALUES '.implode(', ', array_fill(0, \count($chunk), '(?, ?, ?, ?, ?, ?)')), array_merge(...$chunk));
        }
        $this->db->commit();
        $io->success(sprintf('%d lignes (module × version) indexées.', \count($rows)));

        return Command::SUCCESS;
    }

    /**
     * The modules of one version from their descriptors, « required by » turned into « depends on ».
     *
     * @param array<string, string> $files path => PHP code
     *
     * @return array<string, array{name: string, family: ?string, depends: list<string>, conflicts: list<string>}>
     */
    public static function versionModules(DescriptorParser $parser, array $files): array
    {
        $modules = $requiredBy = [];
        foreach ($files as $code) {
            $d = $parser->parseCode($code);
            if (null === $d) {
                continue;
            }
            $key = Module::keyFromClassName($d->className);
            $keys = static fn (array $classes) => array_values(array_unique(array_filter(array_map(static fn ($c) => Module::keyFromClassName((string) $c), $classes), static fn ($k) => '' !== $k && $k !== $key)));
            $modules[$key] = ['name' => $d->name, 'family' => $d->family, 'depends' => $keys($d->depends), 'conflicts' => $keys($d->conflictWith)];
            foreach ($keys($d->requiredBy) as $other) {
                $requiredBy[$other][] = $key;
            }
        }
        foreach ($requiredBy as $other => $targets) {
            if (isset($modules[$other])) {
                $modules[$other]['depends'] = array_values(array_unique([...$modules[$other]['depends'], ...$targets]));
            }
        }
        // only arrows between modules of this version
        foreach ($modules as $key => $m) {
            $modules[$key]['depends'] = array_values(array_filter($m['depends'], static fn ($k) => isset($modules[$k])));
            $modules[$key]['conflicts'] = array_values(array_filter($m['conflicts'], static fn ($k) => isset($modules[$k])));
        }
        ksort($modules);

        return $modules;
    }

    /** @return array<string, string> the descriptors of the core at $ref, path => code */
    private static function descriptors(string $repo, string $ref): array
    {
        $ls = new Process(['git', '-C', $repo, 'ls-tree', '--name-only', $ref, 'htdocs/core/modules/']);
        $ls->mustRun();
        $paths = array_values(array_filter(explode("\n", trim($ls->getOutput())), static fn ($p) => (bool) preg_match('#/mod[A-Za-z0-9_]+\.class\.php$#', $p)));
        if ([] === $paths) {
            return [];
        }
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

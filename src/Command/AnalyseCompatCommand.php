<?php

namespace App\Command;

use App\Code\CodeMirror;
use App\Docs\DocsFetcher;
use App\Entity\Module;
use App\Entity\ModuleCodeAudit;
use App\Entity\ModuleCoreCompat;
use App\Quality\Audit\CodeAudit;
use App\Quality\Audit\OsvClient;
use App\Quality\Audit\PackageCheck;
use Symfony\Component\Process\Process;
use App\Entity\SourceCode;
use App\Quality\CoreApi\CoreCompatibility;
use App\Quality\CoreApi\PhpSymbols;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The compatibility of each module computed from its code (RM4122): all the PHP files of the
 * directory of the module in its own repository (the most recently updated one; not its libraries, nor
 * its tests), read in the mirror with a parser, confronted with the API of the core (app:core:index);
 * the same files audited (RM4123: App\Quality\Audit\CodeAudit).
 */
#[AsCommand(name: 'app:analyse:compat', description: 'Compatibilité Dolibarr calculée et audit du code des modules (après app:core:index et app:collect:code).')]
final class AnalyseCompatCommand extends Command
{
    private const MAX_BYTES = 30_000_000;

    /** @var array<string, string> blob of a PHP file of the core (any indexed version) => its path */
    private array $coreBlobs = [];
    /** @var array<string, true> the keys of the language files of the core */
    private array $coreKeys = [];

    public function __construct(private readonly EntityManagerInterface $em, private readonly CodeMirror $mirror, private readonly CoreCompatibility $compat, private readonly OsvClient $osv)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('core-repository', null, InputOption::VALUE_REQUIRED, 'Clone local de Dolibarr (copies de fichiers du cœur, clés de traduction)', \dirname(__DIR__, 2).'/../../repos/dolibarr.git')
            ->addOption('no-osv', null, InputOption::VALUE_NONE, 'Ne pas interroger la base de vulnérabilités OSV')
            ->addOption('module', null, InputOption::VALUE_REQUIRED, 'Un seul module (clé)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de modules');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $majors = $this->compat->majors();
        if ([] === $majors) {
            $io->error('Index du cœur vide : lancer app:core:index.');

            return Command::FAILURE;
        }
        // the code of each module: its own repository updated last
        $best = [];
        foreach ($this->em->getRepository(SourceCode::class)->findAll() as $c) {
            $s = $c->getSource();
            if ($s->isFork() || null === $c->getCommit() || $s->getModule()->isCore()) {
                continue;
            }
            $id = $s->getModule()->getId();
            if (!isset($best[$id]) || $c->getCommittedAt() > $best[$id]->getCommittedAt()) {
                $best[$id] = $c;
            }
        }
        if (null !== ($key = $input->getOption('module'))) {
            $best = array_filter($best, static fn ($c) => $c->getSource()->getModule()->getModuleKey() === $key);
        }
        if (null !== $input->getOption('limit')) {
            $best = \array_slice($best, 0, (int) $input->getOption('limit'), true);
        }
        $this->loadCore((string) $input->getOption('core-repository'), $majors);
        $osv = !$input->getOption('no-osv');
        [$existing, $existingAudit] = $this->existing();
        $stats = ['modules' => 0, 'avec bornes' => 0, 'sans version commune' => 0, 'illisibles' => 0];
        $io->progressStart(\count($best));
        $n = 0;
        foreach ($best as $id => $code) {
            $io->progressAdvance();
            $url = $code->getRepository();
            $prefix = '' === $code->getPath() ? '' : $code->getPath().'/';
            try {
                $all = $this->mirror->files($url, $code->getPath());
                $files = array_filter($all, static fn ($f) => str_ends_with(strtolower($f['path']), '.php')
                    && !preg_match(DocsFetcher::FOREIGN_DIR, '/'.substr($f['path'], \strlen($prefix))));
                $symbols = new PhpSymbols();
                $audit = new CodeAudit();
                $bytes = 0;
                $read = 0;
                foreach (array_chunk(array_values($files), 200) as $chunk) {
                    foreach ($this->mirror->read($url, array_column($chunk, 'path'), 2_000_000) as $path => $content) {
                        if (($bytes += \strlen($content)) > self::MAX_BYTES) {
                            break 2;
                        }
                        PhpSymbols::parse($content, $symbols);
                        $audit->file(substr((string) $path, \strlen($prefix)), $content);
                        ++$read;
                    }
                }
            } catch (\Throwable) {
                ++$stats['illisibles'];
                continue;
            }
            try {
                $package = $this->package($url, $code->getPath(), $all, $audit, $osv);
            } catch (\Throwable) {
                $package = [];
            }
            $audit->finish();
            $a = $existingAudit[$id] ?? null;
            if (null === $a) {
                $a = new ModuleCodeAudit($this->em->getReference(Module::class, $id));
                $this->em->persist($a);
            }
            $a->record($audit->scores(), $audit->checks, $audit->findings, $audit->publicPages, $audit->files, $audit->errors, $url, $code->getPath(), $code->getCommit(), $audit->php, $package);
            $result = $this->compat->compute($symbols);
            $row = $existing[$id] ?? null;
            if (null === $row) {
                $row = new ModuleCoreCompat($this->em->getReference(Module::class, $id));
                $this->em->persist($row);
            }
            $row->record($result, min($majors), max($majors), $read, $symbols->errors, $url.('' !== $code->getPath() ? '#'.$code->getPath() : ''), $code->getCommit());
            ++$stats['modules'];
            ++$stats[null !== $result['min'] ? 'avec bornes' : 'sans version commune'];
            if (0 === ++$n % 50) {
                $this->em->flush();
                $this->em->clear();
                [$existing, $existingAudit] = $this->existing();
            }
        }
        $this->em->flush();
        $io->progressFinish();
        $io->definitionList(...array_map(static fn ($k, $v) => [ucfirst($k) => $v], array_keys($stats), $stats));
        $io->success(sprintf('Compatibilité calculée (versions indexées %d à %d).', min($majors), max($majors)));

        return Command::SUCCESS;
    }

    /**
     * Beyond its PHP (RM4135): its languages and translations, its SQL tables, the libraries it ships and
     * their known vulnerabilities, the files of the core it copied as they are, its tests and continuous
     * integration, its activity read in its history.
     *
     * @param list<array{path: string, oid: string, size: int}> $all every file of the directory of the module
     *
     * @return array<string, mixed>
     */
    private function package(string $url, string $path, array $all, CodeAudit $audit, bool $osv): array
    {
        $prefix = '' === $path ? '' : $path.'/';
        $rel = static fn (string $p) => substr($p, \strlen($prefix));
        $paths = array_map(static fn ($f) => $f['path'], $all);
        $out = [];

        // languages and translations
        $langFiles = array_values(array_filter($paths, static fn ($p) => (bool) preg_match('#(^|/)langs/([a-z]{2}_[A-Z]{2})/[^/]+\.lang$#', $p)));
        $out['languages'] = array_values(array_unique(array_map(static fn ($p) => preg_replace('#^.*langs/([a-z]{2}_[A-Z]{2})/.*$#', '$1', $p), $langFiles)));
        sort($out['languages']);
        $keys = [];
        foreach ($this->mirror->read($url, \array_slice(array_values(array_filter($langFiles, static fn ($p) => (bool) preg_match('#/(en_US|fr_FR)/#', $p))), 0, 60), 1_000_000) as $content) {
            foreach (PackageCheck::langKeys($content) as $k) {
                $keys[$k] = true;
            }
        }
        $missing = [];
        foreach ($audit->transKeys as $key => $where) {
            if (!preg_match('/^[A-Za-z][A-Za-z0-9_.]*$/', $key)) {
                continue; // a sentence given as is, not a key
            }
            $found = isset($keys[$key]) || isset($this->coreKeys[$key]);
            if (!$found) {
                $missing[] = $key;
            }
            $audit->external('translations', $found, $where['file'], $where['line'], sprintf('« %s » n\'a de traduction ni dans les fichiers de langue du module ni dans le cœur', $key));
        }
        $out['missing_translations'] = \count($missing);

        // SQL tables
        $sql = array_values(array_filter($paths, static fn ($p) => (bool) preg_match('#(^|/)sql/[^/]+\.sql$#i', $p)));
        $bad = [];
        foreach ($this->mirror->read($url, \array_slice($sql, 0, 80), 2_000_000) as $p => $content) {
            foreach (PackageCheck::tablesWithoutPrefix($content) as $t) {
                $bad[] = $t['table'];
                $audit->external('sql_prefix', false, $rel((string) $p), $t['line'], sprintf('table %s créée sans le préfixe llx_ : elle ignore le préfixe choisi à l\'installation', $t['table']));
            }
        }
        if ([] !== $sql && [] === $bad) {
            $audit->external('sql_prefix', true);
        }

        // libraries shipped, and their known vulnerabilities
        $lock = null;
        $lockPath = null;
        foreach ($paths as $p) {
            if (str_ends_with($p, 'composer.lock')) {
                $lockPath = $p;
                $lock = $this->mirror->read($url, [$p], 3_000_000)[$p] ?? null;
                break;
            }
        }
        $libs = PackageCheck::libraries(array_map($rel, $paths), $lock, null !== $lockPath ? $rel($lockPath) : 'composer.lock');
        $out['libraries'] = [];
        if ([] !== $libs) {
            $vulns = $osv ? $this->osv->vulnerabilities($libs) : [];
            foreach ($libs as $l) {
                $v = $vulns[$l['ecosystem'].':'.$l['name'].'@'.$l['version']] ?? [];
                $out['libraries'][] = $l + ['vulnerabilities' => array_column($v, 'id')];
                if ($osv) {
                    $audit->external('vulnerable_libs', [] === $v, $l['file'], 1, sprintf('%s %s : %d vulnérabilité(s) connue(s) (%s)', $l['name'], $l['version'], \count($v), implode(', ', \array_slice(array_column($v, 'id'), 0, 5))));
                }
            }
        }

        // files of the core copied as they are
        $copies = [];
        foreach ($all as $f) {
            if ($f['size'] >= 300 && isset($this->coreBlobs[$f['oid']])) {
                $copies[] = $rel($f['path']);
                $audit->external('core_copies', false, $rel($f['path']), 1, 'copie telle quelle de htdocs/'.$this->coreBlobs[$f['oid']].' : elle ne suivra pas les corrections du cœur');
            }
        }
        if ([] === $copies && [] !== $all) {
            $audit->external('core_copies', true);
        }
        $out['core_copies'] = \count($copies);

        // tests, continuous integration (at the top of the repository), activity
        // the tests the ModuleBuilder generates, left as they are, are not tests of the module
        $testFiles = array_values(array_filter($paths, static fn ($p) => (bool) preg_match('#(^|/)tests?/.*\.php$#i', $p)));
        $kinds = [];
        foreach ($this->mirror->read($url, \array_slice($testFiles, 0, 40), 1_000_000) as $content) {
            $kinds[] = PackageCheck::testKind($content);
        }
        $out['tests'] = \in_array('real', $kinds, true);
        $out['tests_skeleton'] = !$out['tests'] && \in_array('skeleton', $kinds, true);
        $out['ci'] = array_values(array_unique(array_filter(array_map(static fn ($p) => preg_match('#^(\.github/workflows/|\.gitlab-ci\.yml$|\.travis\.yml$|\.circleci/|Jenkinsfile$)#', $p, $m) ? rtrim($m[1], '/') : null, $this->mirror->paths($url)))));
        $now = time();
        $log = $this->mirror->log($url, $path);
        $in = static fn (int $days) => array_filter($log, static fn ($c) => $c[0] > $now - $days * 86400);
        $out['history'] = [
            'commits' => \count($log),
            'commits_12m' => \count($in(365)),
            'commits_24m' => \count($in(730)),
            'fixes_24m' => \count(array_filter($in(730), static fn ($c) => (bool) preg_match('/\b(fix|fixe[sd]|bug|hotfix|correct|corrige|correction|patch)\b/i', $c[1]))),
            'last' => isset($log[0]) ? date('Y-m-d', $log[0][0]) : null,
            'first' => [] !== $log ? date('Y-m-d', end($log)[0]) : null,
        ];

        return $out;
    }

    /** The blobs of the PHP files of the core, every indexed version, and the keys of its language files. */
    private function loadCore(string $repo, array $majors): void
    {
        if (!is_dir($repo)) {
            return;
        }
        $refs = [];
        $tags = explode("\n", trim((new Process(['git', '-C', $repo, 'tag', '-l']))->mustRun()->getOutput()));
        foreach ($tags as $t) {
            if (preg_match('/^(\d+)\.0\.\d+$/', $t, $m) && \in_array((int) $m[1], $majors, true) && (!isset($refs[$m[1]]) || version_compare($t, $refs[$m[1]], '>'))) {
                $refs[$m[1]] = $t;
            }
        }
        $refs[] = 'develop';
        foreach ($refs as $ref) {
            $p = new Process(['git', '-C', $repo, 'ls-tree', '-r', '-l', $ref, 'htdocs']);
            $p->setTimeout(300);
            $p->run();
            foreach (explode("\n", $p->getOutput()) as $line) {
                if (preg_match('#^\d+ blob ([0-9a-f]+)\s+(\d+)\thtdocs/(.+\.php)$#', $line, $m) && (int) $m[2] >= 300) {
                    $this->coreBlobs[$m[1]] = $m[3];
                }
            }
        }
        $p = new Process(['git', '-C', $repo, 'grep', '-h', '-E', '^[A-Za-z][A-Za-z0-9_.]*=', 'develop', '--', 'htdocs/langs/en_US/']);
        $p->setTimeout(300);
        $p->run();
        foreach (explode("\n", $p->getOutput()) as $line) {
            if (preg_match('/^([^=]+)=/', $line, $m)) {
                $this->coreKeys[trim($m[1])] = true;
            }
        }
    }

    /** @return array{array<int, ModuleCoreCompat>, array<int, ModuleCodeAudit>} by module id */
    private function existing(): array
    {
        $out = [[], []];
        foreach ([ModuleCoreCompat::class, ModuleCodeAudit::class] as $i => $class) {
            foreach ($this->em->getRepository($class)->findAll() as $r) {
                $out[$i][$r->getModule()->getId()] = $r;
            }
        }

        return $out;
    }
}

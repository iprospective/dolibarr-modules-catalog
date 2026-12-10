<?php

namespace App\Command;

use App\Code\CodeMirror;
use App\Docs\DocsFetcher;
use App\Entity\Module;
use App\Entity\ModuleCodeAudit;
use App\Entity\ModuleCoreCompat;
use App\Quality\Audit\CodeAudit;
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

    public function __construct(private readonly EntityManagerInterface $em, private readonly CodeMirror $mirror, private readonly CoreCompatibility $compat)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('module', null, InputOption::VALUE_REQUIRED, 'Un seul module (clé)')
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
        [$existing, $existingAudit] = $this->existing();
        $stats = ['modules' => 0, 'avec bornes' => 0, 'sans version commune' => 0, 'illisibles' => 0];
        $io->progressStart(\count($best));
        $n = 0;
        foreach ($best as $id => $code) {
            $io->progressAdvance();
            $url = $code->getRepository();
            $prefix = '' === $code->getPath() ? '' : $code->getPath().'/';
            try {
                $files = array_filter($this->mirror->files($url, $code->getPath()), static fn ($f) => str_ends_with(strtolower($f['path']), '.php')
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
            $audit->finish();
            $a = $existingAudit[$id] ?? null;
            if (null === $a) {
                $a = new ModuleCodeAudit($this->em->getReference(Module::class, $id));
                $this->em->persist($a);
            }
            $a->record($audit->scores(), $audit->checks, $audit->findings, $audit->publicPages, $audit->files, $audit->errors, $url, $code->getPath(), $code->getCommit());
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

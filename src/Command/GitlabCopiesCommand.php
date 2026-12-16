<?php

namespace App\Command;

use App\Code\CodeMirror;
use App\Code\GitlabCopies;
use App\Entity\RepositoryCopy;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The private copies, in our GitLab, of the repositories of the modules and of the forks that bring
 * something (ahead of their origin, or diverged) — RM4162. Each one is imported by GitLab itself from
 * GitHub (no copy here), a few at a time; a fork is then tied to the copy of its origin when GitLab
 * allows it. Run again: what is done is kept, what failed is tried again with --retry.
 */
#[AsCommand(name: 'app:code:gitlab-copies', description: 'Copies privées des dépôts des modules tiers et de leurs forks dans GitLab (import par GitLab).')]
final class GitlabCopiesCommand extends Command
{
    public function __construct(private readonly Connection $db, private readonly EntityManagerInterface $em, private readonly GitlabCopies $gitlab, private readonly CodeMirror $mirror)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('kind', null, InputOption::VALUE_REQUIRED, 'modules, forks ou all', 'all')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de nouvelles copies')
            ->addOption('concurrency', null, InputOption::VALUE_REQUIRED, 'Imports en cours à la fois', '3')
            ->addOption('retry', null, InputOption::VALUE_NONE, 'Retenter les copies en échec')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Montrer ce qui serait copié, sans rien créer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$this->gitlab->configured()) {
            $io->error('GITLAB_URL, GITLAB_THIRDPARTY_GROUP et GITLAB_THIRDPARTY_TOKEN sont à poser dans .env.local.');

            return Command::FAILURE;
        }
        $kind = (string) $input->getOption('kind');
        // the repositories: of the modules (not forks), and the forks ahead of their origin or diverged
        $wanted = [];
        if ('forks' !== $kind) {
            foreach ($this->db->fetchFirstColumn("SELECT DISTINCT c.repository FROM source_code c JOIN module_source s ON s.id = c.source_id WHERE c.commit IS NOT NULL AND c.ahead IS NULL AND c.repository LIKE 'https://github.com/%'") as $url) {
                $wanted[$url] = RepositoryCopy::MODULE;
            }
        }
        if ('modules' !== $kind) {
            foreach ($this->db->fetchFirstColumn("SELECT DISTINCT c.repository FROM source_code c WHERE c.commit IS NOT NULL AND c.ahead > 0 AND c.repository LIKE 'https://github.com/%'") as $url) {
                $wanted[$url] ??= RepositoryCopy::FORK;
            }
        }
        $copies = [];
        foreach ($this->em->getRepository(RepositoryCopy::class)->findAll() as $c) {
            $copies[$c->getUrl()] = $c;
        }
        // the modules first: a fork is tied to the copy of its origin
        uasort($wanted, static fn ($a, $b) => strcmp($b, $a));
        $todo = [];
        foreach ($wanted as $url => $k) {
            $c = $copies[$url] ?? null;
            if (null === $c || 'new' === $c->getStatus() || ($input->getOption('retry') && 'failed' === $c->getStatus()) || 'importing' === $c->getStatus()) {
                $todo[$url] = $k;
            }
        }
        if (null !== $input->getOption('limit')) {
            $todo = \array_slice($todo, 0, (int) $input->getOption('limit'), true);
        }
        $io->writeln(sprintf('%d dépôt(s) voulu(s) (%d de modules, %d forks) ; %d à copier.', \count($wanted), \count(array_filter($wanted, static fn ($k) => RepositoryCopy::MODULE === $k)), \count(array_filter($wanted, static fn ($k) => RepositoryCopy::FORK === $k)), \count($todo)));
        if ($input->getOption('dry-run')) {
            foreach (\array_slice($todo, 0, 20, true) as $url => $k) {
                [$owner, $repo] = self::ownerRepo($url);
                $io->writeln(sprintf('  %s → %s', $url, $this->gitlab->path($k, $owner, $repo)));
            }

            return Command::SUCCESS;
        }

        $stats = ['copiés' => 0, 'existants' => 0, 'échecs' => 0, 'forks reliés' => 0];
        $running = []; // url => [copy, started at]
        $queue = $todo;
        $max = max(1, (int) $input->getOption('concurrency'));
        $io->progressStart(\count($todo));
        while ([] !== $queue || [] !== $running) {
            while (\count($running) < $max && [] !== $queue) {
                $url = array_key_first($queue);
                $k = array_shift($queue);
                [$owner, $repo] = self::ownerRepo($url);
                $path = $this->gitlab->path($k, $owner, $repo);
                $copy = $copies[$url] ?? null;
                if (null === $copy) {
                    $copy = new RepositoryCopy($url, $k, $path);
                    $this->em->persist($copy);
                    $copies[$url] = $copy;
                }
                try {
                    $id = $copy->getGitlabId() ?? $this->gitlab->project($path);
                    if (null !== $id && 'importing' !== $copy->getStatus() && 'failed' !== $copy->getStatus()) {
                        $copy->state('done', $id); // already there
                        ++$stats['existants'];
                        $io->progressAdvance();
                        continue;
                    }
                    $id ??= $this->gitlab->import($path, $url.'.git', sprintf('Copie privée de %s, tenue par le catalogue des modules Dolibarr. Dépôt d\'origine : %s — en lecture seule.', $url, $url));
                    $copy->state('importing', $id);
                    $running[$url] = $copy;
                } catch (\Throwable $e) {
                    $copy->state('failed', null, $e->getMessage());
                    ++$stats['échecs'];
                    $io->progressAdvance();
                }
                $this->em->flush();
            }
            if ([] === $running) {
                continue;
            }
            sleep(3);
            foreach ($running as $url => $copy) {
                [$status, $error] = $this->gitlab->importStatus((int) $copy->getGitlabId());
                if ('finished' === $status) {
                    $copy->state('done');
                    ++$stats['copiés'];
                    if (RepositoryCopy::FORK === $copy->getKind() && null !== ($origin = $this->mirror->familyOf($url)) && 'done' === ($copies[$origin] ?? null)?->getStatus()
                        && $this->gitlab->markFork((int) $copy->getGitlabId(), (int) $copies[$origin]->getGitlabId())) {
                        ++$stats['forks reliés'];
                    }
                } elseif ('failed' === $status) {
                    $copy->state('failed', null, $error ?? 'import en échec');
                    ++$stats['échecs'];
                } else {
                    continue;
                }
                unset($running[$url]);
                $io->progressAdvance();
                $this->em->flush();
            }
        }
        $this->em->flush();
        $io->progressFinish();
        $io->definitionList(...array_map(static fn ($k, $v) => [ucfirst($k) => $v], array_keys($stats), $stats));

        return Command::SUCCESS;
    }

    /** @return array{string, string} the owner and the repository of a GitHub URL */
    private static function ownerRepo(string $url): array
    {
        preg_match('#github\.com/([^/]+)/([^/]+?)(?:\.git)?/?$#', $url, $m);

        return [$m[1] ?? 'x', $m[2] ?? 'x'];
    }
}

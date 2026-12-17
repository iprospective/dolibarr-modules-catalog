<?php

namespace App\Command;

use App\Entity\Module;
use App\Enum\SourceType;
use App\Security\GitSecretScanner;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Looks for credentials leaked in the public GitHub repositories of the catalogued modules
 * (whole history), to warn their publishers. See docs/SECURITY-SCAN.md.
 *
 * Output, in <output>/<run>/ (directory 0700, files 0600 — keep it OUT of git and of the
 * published application):
 *   findings.jsonl  one line per secret: repository, editor, file, line, commit, masked value
 *   scanned.jsonl   one line per repository read (or failed): lets an interrupted run resume
 *   report.md       the list per editor, ready to prepare the messages
 *   editors.csv     one line per editor to contact
 * No secret is ever written in clear, nor tried against any service.
 */
#[AsCommand(name: 'app:security:scan-secrets', description: 'Cherche des secrets (clés, mots de passe) publiés dans les dépôts GitHub des modules')]
final class SecurityScanSecretsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly GitSecretScanner $scanner = new GitSecretScanner(),
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('output', InputArgument::REQUIRED, 'Dossier des résultats (hors dépôt git), ex. /zfs/workspaces/dolibarr/data/doli-modules-catalog/security')
            ->addOption('run', null, InputOption::VALUE_REQUIRED, 'Nom du passage à reprendre (sous-dossier existant) ; défaut : nouveau, daté')
            ->addOption('url', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Dépôt(s) à lire au lieu de ceux du catalogue (URL de clone)')
            ->addOption('only', null, InputOption::VALUE_REQUIRED, 'Ne lire que les dépôts dont l\'URL contient ce texte (ex. owner/repo)')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de dépôts')
            ->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Délai maximal par dépôt (secondes)', '600')
            ->addOption('baseline', null, InputOption::VALUE_REQUIRED, 'Fichier d\'empreintes à écarter : valeurs livrées par Dolibarr lui-même (clé de démo, exemples…), présentes dans toutes ses copies')
            ->addOption('report-only', null, InputOption::VALUE_NONE, 'Ne rien lire : refaire report.md et editors.csv depuis findings.jsonl du passage (--run)')
            ->addOption('make-baseline', null, InputOption::VALUE_REQUIRED, 'Écrire dans ce fichier les empreintes trouvées (passer --url sur le dépôt officiel Dolibarr)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $run = $input->getOption('run') ?? gmdate('Y-m-d_Hi');
        if (!preg_match('/^[A-Za-z0-9_.\-]+$/', $run)) {
            throw new \InvalidArgumentException('Nom de passage invalide.');
        }
        $dir = rtrim((string) $input->getArgument('output'), '/').'/'.$run;
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            throw new \RuntimeException("Impossible de créer $dir");
        }
        chmod($dir, 0700);
        umask(0077);

        if ($input->getOption('report-only')) {
            [$secrets, $editors] = $this->report($dir);
            $io->success(sprintf('Rapport refait : %s/report.md (%d secret(s), %d éditeur(s)).', $dir, $secrets, $editors));

            return Command::SUCCESS;
        }
        $repos = $this->repositories($input->getOption('url'));
        if (null !== $only = $input->getOption('only')) {
            $repos = array_filter($repos, static fn (string $url) => str_contains($url, $only), ARRAY_FILTER_USE_KEY);
        }
        $done = [];
        foreach ($this->readJsonl($dir.'/scanned.jsonl') as $row) {
            $done[$row['repository']] = true;
        }
        $todo = array_diff_key($repos, $done);
        if (null !== $input->getOption('limit')) {
            $todo = array_slice($todo, 0, (int) $input->getOption('limit'), true);
        }
        $io->writeln(sprintf('Passage %s : %d dépôt(s), %d déjà lus, %d à lire.', $run, count($repos), count($done), count($todo)));

        $timeout = max(30, (int) $input->getOption('timeout'));
        $baseline = [];
        if (null !== $file = $input->getOption('baseline')) {
            $baseline = array_flip(array_filter(array_map('trim', file($file, FILE_IGNORE_NEW_LINES) ?: [])));
            $io->writeln(sprintf('Référence : %d empreinte(s) de valeurs livrées par Dolibarr, écartées.', count($baseline)));
        }
        $made = [];
        $io->progressStart(count($todo));
        foreach ($todo as $url => $context) {
            $io->progressAdvance();
            $started = microtime(true);
            try {
                $findings = $this->scanner->scan($url, $timeout);
                $status = 'ok';
                $error = null;
            } catch (\Throwable $e) {
                $findings = [];
                $status = 'error';
                $error = mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 300);
            }
            $made = [...$made, ...array_column($findings, 'fingerprint')];
            $skipped = 0;
            $findings = array_values(array_filter($findings, static function (array $f) use ($baseline, &$skipped): bool {
                if (isset($baseline[$f['fingerprint']])) {
                    ++$skipped;

                    return false;
                }

                return true;
            }));
            foreach ($findings as $f) {
                $this->append($dir.'/findings.jsonl', ['repository' => $url, 'web' => self::webUrl($url)] + $context + $f + [
                    'link' => self::webUrl($url).'/blob/'.$f['commit'].'/'.$f['path'].'#L'.$f['line'],
                ]);
            }
            $this->append($dir.'/scanned.jsonl', ['repository' => $url, 'status' => $status, 'error' => $error, 'findings' => count($findings), 'baseline' => $skipped, 'seconds' => round(microtime(true) - $started, 1), 'at' => gmdate('c')]);
        }
        $io->progressFinish();
        if (null !== $file = $input->getOption('make-baseline')) {
            $made = array_values(array_unique([...$made, ...(is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [])]));
            sort($made);
            file_put_contents($file, implode("\n", $made)."\n");
            $io->writeln(sprintf('Référence écrite : %s (%d empreinte(s), aucune valeur en clair).', $file, count($made)));
        }

        [$secrets, $editors] = $this->report($dir);
        $errors = count(array_filter($this->readJsonl($dir.'/scanned.jsonl'), static fn ($r) => 'error' === $r['status']));
        $io->definitionList(
            ['Dossier' => $dir],
            ['Secrets trouvés' => $secrets],
            ['Éditeurs à prévenir' => $editors],
            ['Dépôts illisibles' => $errors],
        );
        $io->success('Rapport : '.$dir.'/report.md — à relire avant tout envoi (faux positifs possibles, niveau « medium »).');

        return Command::SUCCESS;
    }

    /** @return array<string, array{modules: list<string>, editor: ?string, editorWebsite: ?string}> clone URL => context */
    private function repositories(array $urls): array
    {
        $repos = [];
        if ([] !== $urls) {
            foreach ($urls as $url) {
                $repos[$url] = ['modules' => [], 'editor' => null, 'editorWebsite' => null];
            }

            return $repos;
        }
        $modules = $this->em->createQuery('SELECT m, s, e FROM '.Module::class.' m JOIN m.sources s LEFT JOIN m.editor e WHERE m.core = false AND s.type = :t')
            ->setParameter('t', SourceType::Github)->getResult();
        foreach ($modules as $module) {
            foreach ($module->getSources() as $source) {
                if (SourceType::Github !== $source->getType()) {
                    continue;
                }
                $url = explode('#', $source->getReference(), 2)[0];
                if (!preg_match('#^https://github\.com/[\w.\-]+/[\w.\-]+$#', $url)) {
                    continue;
                }
                $url .= '.git';
                $repos[$url] ??= ['modules' => [], 'editor' => $module->getEditor()?->getName(), 'editorWebsite' => $module->getEditor()?->getWebsite()];
                $repos[$url]['modules'][] = $module->getName();
                $repos[$url]['editor'] ??= $module->getEditor()?->getName();
            }
        }
        ksort($repos);

        return $repos;
    }

    /** Builds report.md and editors.csv from findings.jsonl. @return array{int, int} */
    private function report(string $dir): array
    {
        $byEditor = [];
        foreach ($this->readJsonl($dir.'/findings.jsonl') as $f) {
            $owner = explode('/', (string) parse_url($f['web'], PHP_URL_PATH))[1] ?? '?';
            $byEditor[$f['editor'] ?? ('GitHub : '.$owner)][] = $f;
        }
        uasort($byEditor, static fn ($a, $b) => count($b) <=> count($a));

        $md = ["# Secrets publiés dans les dépôts de modules — passage ".basename($dir), '',
            'Liste à relire avant tout envoi : les règles « high » sont des formats précis (clé AWS, Stripe live, clé privée, conf.php…),',
            'les « medium » peuvent être des faux positifs (valeurs d\'exemple). Aucune valeur n\'est conservée en clair ni n\'a été essayée.',
            'Un secret retiré dans un commit ultérieur reste lisible dans l\'historique : il doit être **révoqué/changé**, pas seulement effacé.', ''];
        $csv = fopen($dir.'/editors.csv', 'w');
        fputcsv($csv, ['editeur', 'site', 'depots', 'secrets', 'dont_high', 'encore_en_ligne', 'premier_ajout', 'dernier_ajout', 'regles'], ',', '"', '');
        foreach ($byEditor as $editor => $rows) {
            $repos = array_values(array_unique(array_column($rows, 'web')));
            $high = count(array_filter($rows, static fn ($r) => 'high' === $r['confidence']));
            $live = count(array_filter($rows, static fn ($r) => $r['inHead']));
            $md[] = '## '.$editor.' — '.count($rows).' secret(s)'.($high ? ", dont $high sûr(s)" : '').($live ? ", $live encore dans la version courante" : '');
            if ($rows[0]['editorWebsite'] ?? null) {
                $md[] = 'Site : '.$rows[0]['editorWebsite'];
            }
            $md[] = '';
            // one line per secret: the full URL of the line in the commit that added it, the masked value, the dates
            usort($rows, static fn ($a, $b) => [$b['inHead'], 'high' === $b['confidence'], $b['date']] <=> [$a['inHead'], 'high' === $a['confidence'], $a['date']]);
            foreach ($rows as $r) {
                array_push($md, ...self::block($r));
            }
            $md[] = '';
            $dates = array_map(static fn ($r) => substr((string) $r['date'], 0, 10), $rows);
            fputcsv($csv, [$editor, $rows[0]['editorWebsite'] ?? '', implode(' ', $repos), count($rows), $high, $live, min($dates), max($dates), implode(' ', array_unique(array_column($rows, 'rule')))], ',', '"', '');
        }
        fclose($csv);
        file_put_contents($dir.'/report.md', implode("\n", $md)."\n");

        return [array_sum(array_map('count', $byEditor)), count($byEditor)];
    }

    /**
     * Several lines per secret, one per URL:
     *   - `high` Mot de passe … — `Dino…3#` (13 car.) — **encore en ligne**
     *     - https://github.com/o/r/blob/<commit>/conf/conf.php#L20 — ajouté le 2022-03-01 (auteur 2022-02-28)
     *     - retiré le 2023-01-05 — https://github.com/o/r/commit/<commit>
     *
     * @return list<string>
     */
    public static function block(array $r): array
    {
        $day = static fn (?string $iso) => null === $iso || '' === $iso ? '?' : substr($iso, 0, 10);
        $state = $r['inHead'] ? '**encore en ligne**' : 'retiré de la version actuelle, toujours lisible dans l\'historique';
        $lines = [sprintf('- `%s` %s — `%s` (%d car.) — %s — %s', $r['confidence'], $r['label'], $r['masked'], $r['length'], $state, self::exposure($r))];
        $locations = $r['locations'] ?? [['path' => $r['path'], 'line' => $r['line'], 'commit' => $r['commit'], 'date' => $r['date'], 'authorDate' => $r['authorDate'] ?? null]];
        foreach ($locations as $l) {
            $author = isset($l['authorDate']) && '' !== $l['authorDate'] && $day($l['authorDate']) !== $day($l['date']) ? ' (auteur '.$day($l['authorDate']).')' : '';
            $lines[] = sprintf('  - %s/blob/%s/%s#L%d — ajouté le %s%s', $r['web'], $l['commit'], $l['path'], $l['line'], $day($l['date']), $author);
        }
        if (($r['occurrences'] ?? 1) > count($locations)) {
            $lines[] = sprintf('  - … et %d autre(s) ajout(s)', $r['occurrences'] - count($locations));
        }
        if (!$r['inHead'] && null !== ($r['removedCommit'] ?? null)) {
            $lines[] = sprintf('  - retiré le %s — %s/commit/%s', $day($r['removedDate']), $r['web'], $r['removedCommit']);
        }

        return $lines;
    }

    /**
     * How long the secret has been readable by anyone (RM3952): from the first commit that published it to
     * the commit that removed it, or to today when it is still online — to help the editor judge whether it
     * must be changed (removed from the code, it stays in the history all the same).
     */
    public static function exposure(array $r, ?\DateTimeImmutable $today = null): string
    {
        $first = null;
        foreach ($r['locations'] ?? [['date' => $r['date'] ?? null]] as $l) {
            if (!empty($l['date']) && (null === $first || $l['date'] < $first)) {
                $first = $l['date'];
            }
        }
        if (null === $first) {
            return 'date d\'exposition inconnue';
        }
        $from = new \DateTimeImmutable($first);
        $removed = !$r['inHead'] && !empty($r['removedDate']) ? new \DateTimeImmutable($r['removedDate']) : null;
        $to = $removed ?? $today ?? new \DateTimeImmutable();
        $days = max(0, (int) $from->diff($to)->days);
        $span = $days >= 730 ? sprintf('%d ans', intdiv($days, 365)) : ($days >= 60 ? sprintf('%d mois', intdiv($days, 30)) : sprintf('%d jour%s', $days, $days > 1 ? 's' : ''));

        return null !== $removed
            ? sprintf('exposé du %s au %s (%s)', $from->format('Y-m-d'), $removed->format('Y-m-d'), $span)
            : sprintf('exposé depuis le %s (%s)', $from->format('Y-m-d'), $span);
    }

    private static function webUrl(string $cloneUrl): string
    {
        return preg_replace('/\.git$/', '', $cloneUrl);
    }

    private function append(string $file, array $row): void
    {
        // never a silently empty line: invalid UTF-8 (a path, an excerpt) is substituted, any other error throws
        file_put_contents($file, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    }

    /** @return list<array<string, mixed>> */
    private function readJsonl(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }

        return array_values(array_filter(array_map(static fn (string $l) => json_decode($l, true), file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES))));
    }
}

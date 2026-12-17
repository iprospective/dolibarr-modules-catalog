<?php

namespace App\Command;

use App\Entity\Feature;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The names of classes of features written by agents from their members (RM4010):
 * [{ref, label_fr, label_en, description}]. Only grouped features (the classes) are renamed: a feature
 * extracted from a module or of the referential keeps its own wording.
 */
#[AsCommand(name: 'app:features:labels-import', description: 'Importe les libellés des classes de fonctionnalités rédigés par les agents.')]
final class FeaturesLabelsImportCommand extends Command
{
    public function __construct(private readonly Connection $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('files', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Fichiers JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $n = $skipped = 0;
        foreach ($input->getArgument('files') as $file) {
            $rows = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (!\is_array($rows) || !array_is_list($rows)) {
                $io->warning('Fichier rejeté : '.$file);
                continue;
            }
            foreach ($rows as $r) {
                $fr = trim((string) ($r['label_fr'] ?? ''));
                $en = trim((string) ($r['label_en'] ?? ''));
                if ('' === $fr || mb_strlen($fr) > 120 || mb_strlen($en) > 120) {
                    ++$skipped;
                    continue;
                }
                $desc = trim((string) ($r['description'] ?? ''));
                $n += $this->db->executeStatement('UPDATE feature SET label_fr = ?, label_en = COALESCE(NULLIF(?, \'\'), label_en), description = COALESCE(NULLIF(?, \'\'), description) WHERE ref = ? AND origin = ?',
                    [$fr, $en, $desc, (string) ($r['ref'] ?? ''), Feature::ORIGIN_GROUPED]);
            }
        }
        $io->success(sprintf('%d classe(s) renommée(s), %d entrée(s) écartée(s).', $n, $skipped));

        return Command::SUCCESS;
    }
}

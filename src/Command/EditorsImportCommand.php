<?php

namespace App\Command;

use App\Editor\EditorNames;
use App\Entity\Editor;
use App\Repository\EditorRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Imports editor presentations extracted outside the application. Format: a
 * JSON array of {"slug", "website"?, "country"?, "summary"?, "specialties"?: [],
 * "languages"?: []}. Only these business fields are accepted — any e-mail
 * address or phone number found in a text is refused. Values are stored with
 * origin "llm" and never overwrite a human value.
 */
#[AsCommand(name: 'app:editors:import', description: 'Importe les fiches éditeurs extraites hors application (lots JSON).')]
final class EditorsImportCommand extends Command
{
    private const EMAIL_OR_PHONE = '/[\w.+-]+@[\w-]+\.[\w.]+|(?:\+|00)\d[\d .-]{7,}|\b0\d(?:[ .-]?\d{2}){4}\b/u';

    public function __construct(
        private readonly EditorRepository $editors,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('files', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Fichiers JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $stats = ['editors' => 0, 'fields' => 0, 'unknown' => 0, 'refused' => 0, 'invalid_files' => 0];
        foreach ($input->getArgument('files') as $file) {
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (!is_array($data) || !array_is_list($data)) {
                ++$stats['invalid_files'];
                continue;
            }
            foreach ($data as $entry) {
                $editor = is_array($entry) && is_string($entry['slug'] ?? null) ? $this->editors->findOneBySlug($entry['slug']) : null;
                if (null === $editor) {
                    ++$stats['unknown'];
                    continue;
                }
                ++$stats['editors'];
                $fields = [
                    'website' => $this->website($entry['website'] ?? null),
                    'country' => $this->text($entry['country'] ?? null, 64),
                    'summary' => $this->text($entry['summary'] ?? null, 600),
                    'specialties' => $this->list($entry['specialties'] ?? null, 6, 60),
                    'languages' => $this->list($entry['languages'] ?? null, 6, 30),
                ];
                foreach ($fields as $field => $value) {
                    if (false === $value) {
                        ++$stats['refused'];
                        continue;
                    }
                    $stats['fields'] += $editor->propose($field, $value, Editor::ORIGIN_LLM) ? 1 : 0;
                }
            }
            $this->em->flush();
        }
        $io->definitionList(
            ['Éditeurs enrichis' => $stats['editors']],
            ['Champs écrits' => $stats['fields']],
            ['Éditeurs inconnus' => $stats['unknown']],
            ['Valeurs refusées (e-mail, téléphone, format)' => $stats['refused']],
            ['Fichiers rejetés' => $stats['invalid_files']],
        );
        $io->success('Import terminé — champs marqués « extrait », à vérifier.');

        return Command::SUCCESS;
    }

    /** @return string|null|false false = refused */
    private function text(mixed $value, int $max): string|null|false
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (!is_string($value) || preg_match(self::EMAIL_OR_PHONE, $value)) {
            return false;
        }

        return mb_substr(trim($value), 0, $max);
    }

    /** @return list<string>|null|false */
    private function list(mixed $value, int $maxItems, int $maxLength): array|null|false
    {
        if (null === $value || [] === $value) {
            return null;
        }
        if (!is_array($value)) {
            return false;
        }
        $out = [];
        foreach (array_slice($value, 0, $maxItems) as $item) {
            $item = $this->text($item, $maxLength);
            if (false === $item) {
                return false;
            }
            if (null !== $item) {
                $out[] = $item;
            }
        }

        return $out;
    }

    private function website(mixed $value): string|null|false
    {
        if (null === $value || '' === $value) {
            return null;
        }
        $host = is_string($value) ? EditorNames::host($value) : null;

        return null === $host ? false : 'https://'.$host;
    }
}

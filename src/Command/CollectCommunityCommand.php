<?php

namespace App\Command;

use App\Community\ModuleIdParser;
use App\Community\PartnerParser;
use App\Editor\EditorNames;
use App\Entity\Editor;
use App\Entity\ModuleIdRange;
use App\Entity\Partner;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Collects the community pages of Dolibarr (RM3942): the official Preferred Partners
 * (dolibarr.org/partners) and the module numbers reserved on the wiki. Both lists are replaced
 * as a whole, and linked to the editors of the catalogue by website, else by name.
 */
#[AsCommand(name: 'app:collect:community', description: 'Partenaires privilégiés Dolibarr et numéros de modules réservés (wiki).')]
final class CollectCommunityCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly HttpClientInterface $http,
        private readonly PartnerParser $partners,
        private readonly ModuleIdParser $ids,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('partners-file', null, InputOption::VALUE_REQUIRED, 'Lire la page des partenaires depuis un fichier (sinon : '.PartnerParser::URL.')')
            ->addOption('ids-file', null, InputOption::VALUE_REQUIRED, 'Lire le wikitexte des numéros depuis un fichier (sinon : le wiki)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $partners = $this->partners->parse($this->read($input->getOption('partners-file'), PartnerParser::URL));
        $ranges = $this->ids->parse($this->read($input->getOption('ids-file'), ModuleIdParser::RAW_URL));
        if ([] === $partners || [] === $ranges) {
            // a page that changed its layout must not empty the lists
            $io->error(sprintf('Lecture incomplète (%d partenaire(s), %d plage(s)) : rien n\'est remplacé.', \count($partners), \count($ranges)));

            return Command::FAILURE;
        }

        $this->em->createQuery('DELETE FROM '.Partner::class)->execute();
        $this->em->createQuery('DELETE FROM '.ModuleIdRange::class)->execute();
        $this->em->createQuery('UPDATE '.Editor::class.' e SET e.preferredPartner = false')->execute();
        $this->em->clear(); // the bulk update bypassed the loaded editors
        [$byHost, $byKey] = $this->editorIndex();

        $linkedPartners = 0;
        foreach ($partners as $p) {
            $partner = new Partner($p['name'], $p['country'], $p['website'], $p['page'], $p['services']);
            $names = [$p['name']];
            if (preg_match('/^(.*?)\s*\((.+)\)\s*$/u', $p['name'], $m)) {
                $names = [$m[2], $m[1], $p['name']];
            }
            $editor = $this->match($p['website'], $names, $byHost, $byKey);
            if (null !== $editor) {
                $partner->setEditor($editor);
                $editor->setPreferredPartner(true);
                ++$linkedPartners;
            }
            $this->em->persist($partner);
        }
        $linkedRanges = 0;
        foreach ($ranges as $r) {
            $range = new ModuleIdRange($r['start'], $r['end'], $r['owner'], $r['url'], $r['country'], $r['free'], $r['raw']);
            if (!$r['free'] && null !== ($editor = $this->match($r['url'], [$r['owner'], (string) preg_replace('/\s*[(\/].*$/u', '', $r['owner'])], $byHost, $byKey))) {
                $range->setEditor($editor);
                ++$linkedRanges;
            }
            $this->em->persist($range);
        }
        $this->em->flush();

        $io->table(['Liste', 'Lus', 'Rattachés à un éditeur du catalogue'], [
            ['Partenaires privilégiés', \count($partners), $linkedPartners],
            ['Plages de numéros réservées', \count(array_filter($ranges, static fn ($r) => !$r['free'])), $linkedRanges],
            ['Plages libres', \count(array_filter($ranges, static fn ($r) => $r['free'])), '—'],
        ]);
        $io->success('Partenaires et numéros réservés à jour.');

        return Command::SUCCESS;
    }

    private function read(?string $file, string $url): string
    {
        if (null !== $file) {
            return (string) file_get_contents($file);
        }

        return $this->http->request('GET', $url, ['headers' => ['User-Agent' => 'Mozilla/5.0 (compatible; catalogue-modules-dolibarr)'], 'timeout' => 60])->getContent();
    }

    /** @return array{array<string, Editor>, array<string, Editor>} editors by website host, by name key (names and aliases) */
    private function editorIndex(): array
    {
        $byHost = [];
        $byKey = [];
        foreach ($this->em->getRepository(Editor::class)->findAll() as $e) {
            if (null !== $h = EditorNames::host($e->getWebsite())) {
                $byHost[$h] ??= $e;
            }
            foreach ([$e->getName(), ...$e->getAliases()] as $n) {
                if (null !== $k = EditorNames::key($n)) {
                    $byKey[$k] ??= $e;
                }
            }
        }

        return [$byHost, $byKey];
    }

    /** @param list<string> $names */
    private function match(?string $url, array $names, array $byHost, array $byKey): ?Editor
    {
        if (null !== ($h = EditorNames::host($url)) && isset($byHost[$h])) {
            return $byHost[$h];
        }
        foreach ($names as $n) {
            if (null !== ($k = EditorNames::key($n)) && \strlen($k) >= 3 && isset($byKey[$k])) {
                return $byKey[$k];
            }
        }

        return null;
    }
}

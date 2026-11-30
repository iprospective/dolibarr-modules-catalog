<?php

namespace App\Command;

use App\Entity\Editor;
use App\Entity\Module;
use App\Entity\Person;
use App\Enum\SourceType;
use App\Media\ImageFinder;
use App\Media\MediaStore;
use App\Twig\DocsExtension;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Images of the catalogue (RM3958), kept in the media store: logos of the editors (their website:
 * the logo of the page or its icons; their GitHub account), avatars of the contributors (GitHub),
 * screenshots of the modules (images of their README; gallery of their Dolistore page, read from
 * the pages already in cache, the images themselves at the pace of the Dolistore: 2 s apart).
 * What is already there is kept unless --force.
 */
#[AsCommand(name: 'app:collect:media', description: 'Logos des éditeurs, avatars des contributeurs, captures d\'écran des modules (magasin d\'images).')]
final class CollectMediaCommand extends Command
{
    private float $lastDolistore = 0;
    private bool $retry = false;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MediaStore $store,
        private readonly ImageFinder $finder,
        #[Autowire('%kernel.project_dir%/var/collect/dolistore')] private readonly string $dolistoreCache,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('only', null, InputOption::VALUE_REQUIRED, 'editors | people | screenshots (tout par défaut)')
            ->addOption('no-dolistore', null, InputOption::VALUE_NONE, 'Captures : README seulement (pas les images du Dolistore, lentes)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Rechercher même ce qui a déjà une image')
            ->addOption('retry', null, InputOption::VALUE_NONE, 'Logos : chercher de nouveau ceux qui n\'avaient pas été trouvés')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Au plus N objets par sorte (essai)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $only = $input->getOption('only');
        $force = (bool) $input->getOption('force');
        $this->retry = (bool) $input->getOption('retry');
        $limit = null !== $input->getOption('limit') ? (int) $input->getOption('limit') : null;
        $rows = [];
        if (null === $only || 'editors' === $only) {
            $rows[] = ['Logos d\'éditeurs', ...$this->editors($io, $force, $limit)];
        }
        if (null === $only || 'people' === $only) {
            $rows[] = ['Avatars de contributeurs', ...$this->people($io, $force, $limit)];
        }
        if (null === $only || 'screenshots' === $only) {
            $rows[] = ['Modules avec captures', ...$this->screenshots($io, $force, $limit, !$input->getOption('no-dolistore'))];
        }
        $io->table(['', 'trouvés', 'sans image', 'déjà là'], $rows);
        $io->success('Magasin d\'images : '.$this->store->dir());

        return Command::SUCCESS;
    }

    /** @return array{int, int, int} found, none, kept */
    private function editors(SymfonyStyle $io, bool $force, ?int $limit): array
    {
        [$found, $none, $kept] = [0, 0, 0];
        $qb = $this->em->getRepository(Editor::class)->createQueryBuilder('e')->orderBy('e.id');
        $editors = $qb->getQuery()->getResult();
        $io->section(sprintf('Logos : %d éditeurs', \count($editors)));
        $io->progressStart(\count($editors));
        $n = 0;
        foreach ($editors as $editor) {
            $io->progressAdvance();
            $retry = $this->retry && null === $editor->getLogo();
            if ((null !== $editor->getLogo() || null !== $editor->getLogoSource()) && !$force && !$retry) { // found, or searched in vain
                ++$kept;
                continue;
            }
            if (null !== $limit && $n++ >= $limit) {
                break;
            }
            $site = null !== $editor->getWebsite() ? $this->finder->siteLogos($editor->getWebsite()) : ['logo' => null, 'more' => [], 'icons' => []];
            // the logo of the site, then the GitHub account, then the icons of the site
            $candidates = [];
            if (null !== $site['logo']) {
                $candidates[] = [$site['logo'], 16];
            }
            foreach (\array_slice($site['icons'], 0, 1) as $icon) {
                if (preg_match('/apple-touch|\.svg/i', $icon)) {
                    $candidates[] = [$icon, 48];
                }
            }
            foreach ($site['more'] as $url) {
                $candidates[] = [$url, 48];
            }
            foreach ($editor->getGithubOwners() as $owner) {
                $candidates[] = ['https://github.com/'.rawurlencode($owner).'.png?size=256', 48];
            }
            // no site nor account of its own: the account that publishes its modules (forks aside), when
            // it publishes them all
            if (null === $editor->getWebsite() && [] === $editor->getGithubOwners() && null !== ($owner = $this->publisher((int) $editor->getId()))) {
                $candidates[] = ['https://github.com/'.rawurlencode($owner).'.png?size=256', 48];
            }
            foreach ($site['icons'] as $icon) {
                $candidates[] = [$icon, 32];
            }
            $done = false;
            foreach ($candidates as [$url, $minSide]) {
                $image = $this->store->download($url);
                $stored = null !== $image ? $this->store->store($image['bytes'], $image['type'], 400, 160, $minSide, true) : null;
                if (null !== $stored) {
                    $editor->setLogo($stored['file'], $url);
                    $done = true;
                    break;
                }
            }
            if (!$done) {
                $editor->setLogo(null, 'none:'.date('Y-m-d')); // searched: not again without --force
            }
            $done ? ++$found : ++$none;
            if (0 === ($found + $none) % 25) {
                $this->em->flush();
            }
        }
        $this->em->flush();
        $io->progressFinish();

        return [$found, $none, $kept];
    }

    /** @return array{int, int, int} */
    /** The GitHub account that publishes all the modules of an editor (forks aside), if there is one. */
    private function publisher(int $editor): ?string
    {
        $owners = $this->em->getConnection()->fetchAllKeyValue("SELECT LOWER(s.payload->>'owner'), COUNT(DISTINCT s.module_id) FROM module_source s JOIN module m ON m.id = s.module_id
            WHERE m.editor_id = ? AND s.type = 'github' AND s.payload->>'owner' IS NOT NULL AND COALESCE(s.payload->>'fork', '') NOT IN ('1', 'true') GROUP BY 1", [$editor]);

        return 1 === \count($owners) ? (string) array_key_first($owners) : null;
    }

    private function people(SymfonyStyle $io, bool $force, ?int $limit): array
    {
        [$found, $none, $kept] = [0, 0, 0];
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT id FROM person WHERE login IS NOT NULL'.($force ? '' : ' AND avatar IS NULL').' ORDER BY id');
        $kept = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM person WHERE login IS NOT NULL AND avatar IS NOT NULL') * ($force ? 0 : 1);
        if (null !== $limit) {
            $ids = \array_slice($ids, 0, $limit);
        }
        $io->section(sprintf('Avatars : %d contributeurs', \count($ids)));
        $io->progressStart(\count($ids));
        foreach (array_chunk($ids, 100) as $chunk) {
            foreach ($this->em->getRepository(Person::class)->findBy(['id' => $chunk]) as $person) {
                $io->progressAdvance();
                $image = $this->store->download('https://avatars.githubusercontent.com/'.rawurlencode($person->getLogin()).'?s=96');
                $stored = null !== $image ? $this->store->store($image['bytes'], $image['type'], 96, 96) : null;
                if (null !== $stored) {
                    $person->setAvatar($stored['file']);
                    ++$found;
                } else {
                    ++$none;
                }
            }
            $this->em->flush();
            $this->em->clear();
        }
        $io->progressFinish();

        return [$found, $none, $kept];
    }

    /** @return array{int, int, int} */
    private function screenshots(SymfonyStyle $io, bool $force, ?int $limit, bool $dolistore): array
    {
        [$found, $none, $kept] = [0, 0, 0];
        $conn = $this->em->getConnection();
        $ids = $conn->fetchFirstColumn("SELECT m.id FROM module m WHERE NOT m.core AND NOT m.fork_only AND (m.readme ~ '(!\\[|<img)' OR EXISTS (SELECT 1 FROM module_source s WHERE s.module_id = m.id AND s.type = 'dolistore'))".($force ? '' : ' AND m.screenshots IS NULL').' ORDER BY m.id');
        if (null !== $limit) {
            $ids = \array_slice($ids, 0, $limit);
        }
        $io->section(sprintf('Captures : %d modules', \count($ids)));
        $io->progressStart(\count($ids));
        foreach (array_chunk($ids, 50) as $chunk) {
            foreach ($this->em->getRepository(Module::class)->findBy(['id' => $chunk]) as $module) {
                $io->progressAdvance();
                $shots = [];
                foreach ($this->candidates($module, $dolistore) as [$url, $title, $source, $slow]) {
                    if ($slow) {
                        $this->politeDolistore();
                    }
                    $image = $this->store->download($url);
                    if (null === $image) {
                        continue;
                    }
                    $full = $this->store->store($image['bytes'], $image['type'], 1600, 1200, 200);
                    $thumb = null !== $full ? $this->store->store($image['bytes'], $image['type'], 360, 240, 1) : null;
                    if (null !== $full && null !== $thumb && !\in_array($full['file'], array_column($shots, 'file'), true)) {
                        $shots[] = ['file' => $full['file'], 'thumb' => $thumb['file'], 'title' => $title, 'source' => $source, 'url' => $url];
                    }
                    if (\count($shots) >= 6) {
                        break;
                    }
                }
                $module->setScreenshots($shots ?: []);
                $shots ? ++$found : ++$none;
            }
            $this->em->flush();
            $this->em->clear();
        }
        $io->progressFinish();

        return [$found, $none, $kept];
    }

    /** @return list<array{string, string, string, bool}> [url, title, source, slow] */
    private function candidates(Module $module, bool $dolistore): array
    {
        $out = [];
        $docs = $module->getDocs();
        if (null !== $module->getReadme() && null !== ($docs['repo'] ?? null)) {
            $base = DocsExtension::bases($docs['repo'], (string) ($docs['commit'] ?? 'HEAD'), \dirname((string) ($docs['readme_path'] ?? 'README.md')))['raw'];
            foreach (ImageFinder::readmeImages($module->getReadme(), $base) as $url) {
                $out[] = [$url, $module->getName(), 'README', false];
            }
        }
        if ($dolistore) {
            foreach ($module->getSources() as $source) {
                if (SourceType::Dolistore !== $source->getType() || !preg_match('/[?&]id=(\d+)/', $source->getReference(), $m)) {
                    continue;
                }
                $page = $this->dolistoreCache.'/product-id-'.$m[1].'-l-en.html';
                if (is_file($page)) {
                    foreach (ImageFinder::dolistoreImages((string) file_get_contents($page)) as $url) {
                        $out[] = [$url, $module->getName(), 'Dolistore', true];
                    }
                }
            }
        }

        return $out;
    }

    /** The Dolistore asks for 2 s between two requests (robots.txt). */
    private function politeDolistore(): void
    {
        $wait = $this->lastDolistore + 2.0 - microtime(true);
        if ($wait > 0) {
            usleep((int) ($wait * 1_000_000));
        }
        $this->lastDolistore = microtime(true);
    }
}

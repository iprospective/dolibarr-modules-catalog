<?php

namespace App\Command;

use App\Catalog\ModuleCatalogUpdater;
use App\Dolistore\DolistoreApi;
use App\Dolistore\DolistoreClient;
use App\Dolistore\DolistoreParser;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Crawls the public pages of the Dolistore: category listings (discovery +
 * category of each product), then every product page. Respects robots.txt
 * (Crawl-delay) and keeps pages in var/collect/dolistore, so an interrupted
 * run resumes without re-fetching what it already has.
 *
 * --api (RM3983): every product read from the API of the Dolistore instead (a few minutes instead of
 * hours): version, compatibility min/max, price, editor, dates. Neither categories nor PHP version:
 * the pages remain the source of those, and what the API does not give is kept.
 */
#[AsCommand(name: 'app:collect:dolistore', description: 'Collecte les produits du Dolistore (pages publiques, délai robots.txt respecté).')]
final class CollectDolistoreCommand extends Command
{
    private const PER_PAGE = 60;

    public function __construct(
        private readonly DolistoreClient $client,
        private readonly DolistoreParser $parser,
        private readonly ModuleCatalogUpdater $updater,
        private readonly DolistoreApi $api,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Nombre maximal de fiches produit à traiter')
            ->addOption('ids', null, InputOption::VALUE_REQUIRED, 'Ne traiter que ces ids produit (séparés par des virgules)')
            ->addOption('listing-max-age', null, InputOption::VALUE_REQUIRED, 'Âge maximal (heures) des listes en cache (défaut : configuration)')
            ->addOption('product-max-age', null, InputOption::VALUE_REQUIRED, 'Âge maximal (jours) des fiches en cache (défaut : configuration)')
            ->addOption('listing-only', null, InputOption::VALUE_NONE, 'Découvrir les produits sans lire leurs fiches')
            ->addOption('api', null, InputOption::VALUE_NONE, 'Lire tous les produits par l\'API du Dolistore (clé DOLISTORE_API_KEY) au lieu des pages');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if ($input->getOption('api')) {
            return $this->fromApi($io, null !== $input->getOption('limit') ? (int) $input->getOption('limit') : null);
        }
        $listingMaxAge = (int) ($input->getOption('listing-max-age') ?? \App\Account\AppSettings::value('dolistore_listing_hours')) * 3600;
        $productMaxAge = (int) ($input->getOption('product-max-age') ?? \App\Account\AppSettings::value('dolistore_product_days')) * 86400;
        $io->note(sprintf('Délai entre deux requêtes : %.1f s (robots.txt).', $this->client->crawlDelay()));

        // 1. categories
        $home = $this->client->get('index.php', ['l' => 'en'], $listingMaxAge);
        $categories = null === $home ? [] : $this->parser->parseCategories($home);
        if ([] === $categories) {
            $io->error('Aucune catégorie trouvée sur la page d\'accueil du Dolistore.');

            return Command::FAILURE;
        }

        // 2. listings: product id => [category id => total of the category]
        $productCategories = [];
        $totals = [];
        foreach ($categories as $catId => $catName) {
            $page = 1;
            do {
                $html = $this->client->get('index.php', ['cat' => $catId, 'n' => self::PER_PAGE, 'p' => $page, 'l' => 'en'], $listingMaxAge);
                $listing = null === $html ? ['ids' => [], 'total' => 0] : $this->parser->parseListing($html);
                $totals[$catId] = $listing['total'] ?? count($listing['ids']);
                foreach ($listing['ids'] as $id) {
                    $productCategories[$id][$catId] = true;
                }
                ++$page;
            } while ([] !== $listing['ids'] && ($page - 1) * self::PER_PAGE < $totals[$catId]);
            if ($output->isVerbose()) {
                $io->writeln(sprintf('  %s : %d produit(s)', $catName, $totals[$catId]));
            }
        }
        $io->writeln(sprintf('%d catégories, %d produits distincts.', count($categories), count($productCategories)));
        if ($input->getOption('listing-only')) {
            return Command::SUCCESS;
        }

        // 3. product pages
        $ids = array_keys($productCategories);
        sort($ids);
        if (null !== $input->getOption('ids')) {
            $ids = array_map('intval', explode(',', (string) $input->getOption('ids')));
        }
        if (null !== $input->getOption('limit')) {
            $ids = array_slice($ids, 0, (int) $input->getOption('limit'));
        }

        $stats = ['created' => 0, 'matched' => 0, 'updated' => 0, 'gone' => 0, 'unparsable' => 0];
        $io->progressStart(count($ids));
        foreach ($ids as $n => $id) {
            $io->progressAdvance();
            $html = $this->client->get('product.php', ['id' => $id, 'l' => 'en'], $productMaxAge);
            if (null === $html) {
                ++$stats['gone'];
                continue;
            }
            $product = $this->parser->parseProduct($html, $id);
            if (null === $product) {
                ++$stats['unparsable'];
                continue;
            }
            // most specific category first (the one with the fewest products)
            $cats = array_keys($productCategories[$id] ?? []);
            usort($cats, static fn (int $a, int $b) => ($totals[$a] ?? PHP_INT_MAX) <=> ($totals[$b] ?? PHP_INT_MAX));
            $result = $this->updater->upsertStoreProduct(
                $product,
                array_map(static fn (int $c) => $categories[$c], $cats),
                $this->client->url('product.php', ['id' => $id]),
            );
            ++$stats[$result['created'] ? 'created' : ($result['matched'] ? 'matched' : 'updated')];
            if (0 === ($n + 1) % 20) {
                $this->updater->flush();
            }
        }
        $this->updater->flush();
        $io->progressFinish();

        $io->definitionList(
            ['Fiches traitées' => count($ids)],
            ['Modules créés (Dolistore seul)' => $stats['created']],
            ['Rattachés à un module déjà catalogué' => $stats['matched']],
            ['Mis à jour' => $stats['updated']],
            ['Disparus (404)' => $stats['gone']],
            ['Illisibles' => $stats['unparsable']],
        );
        $io->success('Collecte Dolistore terminée.');

        return Command::SUCCESS;
    }

    private function fromApi(SymfonyStyle $io, ?int $limit): int
    {
        if (!$this->api->available()) {
            $io->error('Clé de l\'API du Dolistore absente (DOLISTORE_API_KEY dans .env.local).');

            return Command::FAILURE;
        }
        $stats = ['created' => 0, 'matched' => 0, 'updated' => 0];
        $n = 0;
        foreach ($this->api->products($limit) as $raw) {
            $product = DolistoreApi::toProduct($raw, $this->parser);
            $result = $this->updater->upsertStoreProduct($product, [], $this->client->url('product.php', ['id' => $product['id']]), partial: true);
            ++$stats[$result['created'] ? 'created' : ($result['matched'] ? 'matched' : 'updated')];
            if (0 === ++$n % 20) {
                $this->updater->flush();
                $io->write('.');
            }
        }
        $this->updater->flush();
        $io->newLine();
        $io->definitionList(
            ['Produits lus (API)' => $n],
            ['Modules créés (Dolistore seul)' => $stats['created']],
            ['Rattachés à un module déjà catalogué' => $stats['matched']],
            ['Mis à jour' => $stats['updated']],
        );
        $io->success('Collecte Dolistore par l\'API terminée. Lancer app:quality:compute pour les notes.');

        return Command::SUCCESS;
    }
}

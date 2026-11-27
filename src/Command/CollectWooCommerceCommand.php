<?php

namespace App\Command;

use App\Catalog\ModuleCatalogUpdater;
use App\Enum\SourceType;
use App\Marketplace\WooCommerceParser;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Collects a Dolibarr module shop built on WooCommerce (dolibiz.com…) through
 * its public Store API: structured JSON, no HTML scraping, a few requests.
 * Raw answers are kept in var/collect/<site>/ (data is kept, re-imports offline).
 */
#[AsCommand(name: 'app:collect:woocommerce', description: 'Collecte une boutique de modules Dolibarr sous WooCommerce (API publique Store).')]
final class CollectWooCommerceCommand extends Command
{
    public const SITES = [
        'dolibiz' => ['url' => 'https://www.dolibiz.com', 'author' => 'Dolibiz'],
    ];
    private const USER_AGENT = 'doli-modules-catalog/0.1 (catalogue of Dolibarr modules; polite crawler)';

    /** @var callable(float): void */
    private $sleeper;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly WooCommerceParser $parser,
        private readonly ModuleCatalogUpdater $updater,
        #[Autowire('%kernel.project_dir%/var/collect')]
        private readonly string $cacheDir,
        ?callable $sleeper = null,
    ) {
        parent::__construct();
        $this->sleeper = $sleeper ?? static fn (float $s) => usleep((int) ($s * 1_000_000));
    }

    protected function configure(): void
    {
        $this
            ->addOption('site', null, InputOption::VALUE_REQUIRED, 'Site connu ('.implode(', ', array_keys(self::SITES)).')', 'dolibiz')
            ->addOption('url', null, InputOption::VALUE_REQUIRED, 'URL d\'une autre boutique WooCommerce (avec --site <nom>)')
            ->addOption('author', null, InputOption::VALUE_REQUIRED, 'Éditeur par défaut des produits')
            ->addOption('delay', null, InputOption::VALUE_REQUIRED, 'Secondes entre deux requêtes', '2')
            ->addOption('offline', null, InputOption::VALUE_NONE, 'Réimporter depuis les réponses gardées, sans réseau');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $site = (string) $input->getOption('site');
        if (!preg_match('/^[a-z0-9]+$/', $site)) {
            $io->error('Nom de site invalide (minuscules et chiffres).');

            return Command::INVALID;
        }
        $url = rtrim((string) ($input->getOption('url') ?? self::SITES[$site]['url'] ?? ''), '/');
        $author = (string) ($input->getOption('author') ?? self::SITES[$site]['author'] ?? $site);
        if ('' === $url) {
            $io->error('Site inconnu : donner --url.');

            return Command::INVALID;
        }
        $dir = $this->cacheDir.'/'.$site;
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $products = [];
        $page = 1;
        do {
            $file = sprintf('%s/products-p%03d.json', $dir, $page);
            if ($input->getOption('offline')) {
                if (!is_file($file)) {
                    break;
                }
                $batch = json_decode((string) file_get_contents($file), true) ?: [];
                $pages = $page + (is_file(sprintf('%s/products-p%03d.json', $dir, $page + 1)) ? 1 : 0);
            } else {
                if ($page > 1) {
                    ($this->sleeper)((float) $input->getOption('delay'));
                }
                $response = $this->httpClient->request('GET', $url.'/wp-json/wc/store/v1/products', [
                    'query' => ['per_page' => 100, 'page' => $page, 'orderby' => 'id', 'order' => 'asc'],
                    'headers' => ['User-Agent' => self::USER_AGENT, 'Accept' => 'application/json'],
                    'timeout' => 30,
                ]);
                if (200 !== $response->getStatusCode()) {
                    $io->error(sprintf('%s a répondu HTTP %d : est-ce bien une boutique WooCommerce avec l\'API Store ?', $url, $response->getStatusCode()));

                    return Command::FAILURE;
                }
                $batch = $response->toArray();
                $pages = (int) ($response->getHeaders()['x-wp-totalpages'][0] ?? 1);
                file_put_contents($file, json_encode($batch, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            array_push($products, ...$batch);
            ++$page;
        } while ($page <= $pages && [] !== $batch);

        $stats = ['created' => 0, 'matched' => 0, 'updated' => 0];
        foreach ($products as $raw) {
            $product = $this->parser->parseProduct($raw, $author);
            $result = $this->updater->upsertStoreProduct(
                $product + ['site' => $site],
                $product['categories'],
                (string) ($raw['permalink'] ?? $url.'/?p='.$product['id']),
                SourceType::Marketplace,
                $site,
            );
            ++$stats[$result['created'] ? 'created' : ($result['matched'] ? 'matched' : 'updated')];
        }
        $this->updater->flush();

        $io->definitionList(
            ['Boutique' => $url],
            ['Produits' => count($products)],
            ['Modules créés' => $stats['created']],
            ['Rattachés à un module déjà catalogué' => $stats['matched']],
            ['Mis à jour' => $stats['updated']],
        );
        $io->success(sprintf('Collecte %s terminée (réponses gardées dans var/collect/%s).', $site, $site));

        return Command::SUCCESS;
    }
}

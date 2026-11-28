<?php

namespace App\Tests\Forge;

use App\Entity\Module;
use App\Forge\ArchiveDescriptorReader;
use App\Forge\ForgeClient;
use App\Github\RepositoryFetcher;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ForgesTest extends DatabaseTestCase
{
    private const FIXTURES = __DIR__.'/../fixtures/workspace/custom';

    private static function json(mixed $data, array $headers = []): MockResponse
    {
        return new MockResponse(json_encode($data), ['response_headers' => ['content-type' => 'application/json'] + $headers]);
    }

    private function client(): ForgeClient
    {
        return new ForgeClient(new MockHttpClient(static function (string $method, string $url) {
            $q = [];
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

            return match (true) {
                // GitLab: the same project found by a query and by a topic is listed once
                str_starts_with($url, 'https://framagit.org/api/v4/projects') => self::json(isset($q['search']) || 'dolibarr' === ($q['topic'] ?? null) ? [[
                    'path_with_namespace' => 'doli/modules/acmestock', 'web_url' => 'https://framagit.org/doli/modules/acmestock',
                    'http_url_to_repo' => 'https://framagit.org/doli/modules/acmestock.git', 'star_count' => 3, 'forks_count' => 1,
                    'last_activity_at' => '2026-10-01T10:00:00Z', 'namespace' => ['full_path' => 'doli/modules'],
                ]] : []),
                // Gitea: a fork
                str_starts_with($url, 'https://codeberg.org/api/v1/repos/search') => self::json(['data' => 'dolibarr' === ($q['q'] ?? null) && !isset($q['topic']) ? [[
                    'full_name' => 'fan/acmestock', 'html_url' => 'https://codeberg.org/fan/acmestock', 'clone_url' => 'https://codeberg.org/fan/acmestock.git',
                    'fork' => true, 'parent' => ['full_name' => 'doli/acmestock'], 'owner' => ['login' => 'fan'],
                ]] : []]),
                // Gogs: an old version ignores "page" (50 results, always the same), owner.username
                str_starts_with($url, 'https://gogs.acme.example/api/v1/repos/search') => self::json(['ok' => true, 'data' => array_map(static fn ($i) => [
                    'full_name' => 'acme/mod'.$i, 'html_url' => 'https://gogs.acme.example/acme/mod'.$i, 'clone_url' => 'https://gogs.acme.example/acme/mod'.$i.'.git',
                    'owner' => ['username' => 'acme'], 'stars_count' => 1,
                ], range(1, 50))]),
                // Packagist: GitHub repositories are left to app:collect:github
                str_starts_with($url, 'https://packagist.org/search.json') => self::json(['results' => [
                    ['name' => 'acme/onhub', 'repository' => 'https://github.com/acme/onhub'],
                    ['name' => 'acme/base', 'repository' => 'https://git.acme.example/acme/acmebase', 'favers' => 2],
                ]]),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }), static fn () => null);
    }

    public function testProjectsOfEachKindOfForge(): void
    {
        $client = $this->client();
        $gitlab = iterator_to_array($client->projects('framagit', ['type' => 'gitlab', 'name' => 'Framagit', 'url' => 'https://framagit.org'], ['dolibarr', 'doli'], ['dolibarr']), false);
        self::assertCount(1, $gitlab, 'deduplicated');
        self::assertSame('doli/modules', $gitlab[0]->payload()['owner']);
        $gitea = iterator_to_array($client->projects('codeberg', ['type' => 'gitea', 'name' => 'Codeberg', 'url' => 'https://codeberg.org'], ['dolibarr'], []), false);
        self::assertTrue($gitea[0]->payload()['fork']);
        self::assertSame('doli/acmestock', $gitea[0]->payload()['fork_parent']);
        $gogs = iterator_to_array($client->projects('acme-gogs', ['type' => 'gogs', 'name' => 'Gogs Acme', 'url' => 'https://gogs.acme.example'], ['dolibarr'], []), false);
        self::assertCount(50, $gogs, 'the same page served again ends the search');
        self::assertSame('acme', $gogs[0]->payload()['owner']);
        $packagist = iterator_to_array($client->projects('packagist', ['type' => 'packagist', 'name' => 'Packagist', 'url' => 'https://packagist.org'], ['dolibarr'], []), false);
        self::assertSame(['https://git.acme.example/acme/acmebase.git'], array_map(static fn ($p) => $p->cloneUrl, $packagist));
        self::assertSame('git.acme.example', $packagist[0]->forgeName);
    }

    public function testAZipIsReadWithoutExtractingAndCoreCopiesAreSkipped(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::OVERWRITE);
        $zip->addFromString('acmestock/core/modules/modAcmeStock.class.php', '<?php class modAcmeStock {}');
        $zip->addFromString('acmestock/docs/features.yml', 'features: []');
        $zip->addFromString('dolibarr/htdocs/main.inc.php', '<?php');
        $zip->addFromString('dolibarr/htdocs/core/modules/modProduct.class.php', '<?php');
        $zip->close();
        $found = (new ArchiveDescriptorReader(new MockHttpClient()))->read($file);
        unlink($file);
        self::assertSame(['acmestock/core/modules/modAcmeStock.class.php'], array_column($found, 'path'));
        self::assertSame('features: []', $found[0]['manifest']);
    }

    public function testTheCommandCataloguesForgeSourcesAndForksNeverRewriteTheModule(): void
    {
        static::createClient();
        $this->resetSchema();
        static::getContainer()->set(ForgeClient::class, $this->client());
        static::getContainer()->set(RepositoryFetcher::class, new class(self::FIXTURES) implements RepositoryFetcher {
            public function __construct(private string $dir) {}

            public function fetchDescriptors(string $cloneUrl): array
            {
                $module = str_contains($cloneUrl, 'acmebase') ? 'acmebase/core/modules/modAcmeBase.class.php' : 'acmestock/core/modules/modAcmeStock.class.php';

                return [['path' => 'core/modules/'.basename($module), 'descriptor' => (string) file_get_contents($this->dir.'/'.$module), 'manifest' => null]];
            }
        });
        $config = sys_get_temp_dir().'/forges-'.bin2hex(random_bytes(3)).'.yaml';
        file_put_contents($config, "queries: [dolibarr]\ntopics: []\nforges:\n  framagit: { type: gitlab, name: Framagit, url: 'https://framagit.org' }\n  codeberg: { type: gitea, name: Codeberg, url: 'https://codeberg.org' }\n  packagist: { type: packagist, name: Packagist, url: 'https://packagist.org' }\n");
        $tester = new CommandTester((new Application(self::$kernel))->find('app:collect:forges'));
        $tester->execute(['--config' => $config]);
        unlink($config);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('doli/modules/acmestock → modAcmeStock (nouveau)', $tester->getDisplay());

        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $stock = $em->getRepository(Module::class)->findOneBy(['moduleKey' => 'acmestock']);
        $labels = array_map(static fn ($s) => $s->getLabel(), $stock->getSources()->toArray());
        sort($labels);
        self::assertSame(['Codeberg · fan/acmestock (fork)', 'Framagit · doli/modules/acmestock'], $labels);
        self::assertFalse($stock->isForkOnly());
        self::assertSame('https://framagit.org/doli/modules/acmestock', $stock->getSources()->filter(static fn ($s) => !$s->isFork())->first()->getPublicUrl());
        self::assertNotNull($em->getRepository(Module::class)->findOneBy(['moduleKey' => 'acmebase']), 'found through Packagist');
    }

    public function testSourcesAreMergedTheMostRecentIsAuthoritativeAndEmptyNeverErases(): void
    {
        static::createClient();
        $this->resetSchema();
        $parser = static::getContainer()->get(\App\Dolibarr\DescriptorParser::class);
        $updater = static::getContainer()->get(\App\Catalog\ModuleCatalogUpdater::class);
        $descriptor = static fn (string $version, string $description, string $editor) => $parser->parseCode(sprintf(
            '<?php class modAcmeMerge extends DolibarrModules { function __construct($db) { $this->numero = 500100; $this->version = "%s"; $this->description = "%s"; $this->editor_name = "%s"; } }',
            $version, $description, $editor));
        $updater->upsertDescriptor($descriptor('2.0', 'Version complète du module', 'Acme'), \App\Enum\SourceType::Github, 'https://github.com/acme/merge#core/modules/modAcmeMerge.class.php');
        $updater->flush();
        // an older copy on another forge: only fills what is missing
        $updater->upsertDescriptor($descriptor('1.0', 'Ancienne description', ''), \App\Enum\SourceType::Forge, 'https://framagit.org/acme/merge#core/modules/modAcmeMerge.class.php', false, ['forge_name' => 'Framagit']);
        $updater->flush();
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $m = $em->getRepository(Module::class)->findOneBy(['moduleKey' => 'acmemerge']);
        self::assertSame('Version complète du module', $m->getDescription());
        self::assertSame('Acme', $m->getEditorName());
        self::assertSame('2.0', $m->getLatestRelease()->getVersion());
        self::assertCount(2, $m->getSources(), 'each source is kept with what it says');
        // a newer one: authoritative, but its empty editor does not erase the known one
        $updater->upsertDescriptor($descriptor('3.0', 'Nouvelle version', ''), \App\Enum\SourceType::Forge, 'https://framagit.org/acme/merge#core/modules/modAcmeMerge.class.php', false, ['forge_name' => 'Framagit']);
        $updater->flush();
        $em->clear();
        $m = $em->getRepository(Module::class)->findOneBy(['moduleKey' => 'acmemerge']);
        self::assertSame('Nouvelle version', $m->getDescription());
        self::assertSame('Acme', $m->getEditorName());
    }
}

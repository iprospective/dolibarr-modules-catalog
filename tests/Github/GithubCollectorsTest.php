<?php

namespace App\Tests\Github;

use App\Entity\CoreProposal;
use App\Github\GithubClient;
use App\Github\RepositoryFetcher;
use App\Repository\CoreProposalRepository;
use App\Repository\ModuleRepository;
use App\Enum\SourceType;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class GithubCollectorsTest extends DatabaseTestCase
{
    private const FIXTURES = __DIR__.'/../fixtures/workspace/custom';

    /** @var string[] */
    private array $queries = [];

    private function githubClient(callable $answer): GithubClient
    {
        return new GithubClient(new MockHttpClient(function (string $method, string $url) use ($answer) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            $this->queries[] = $q['q'] ?? $url;

            return $answer($url, $q);
        }), null, static fn () => null);
    }

    private function exec(string $command, array $args = []): string
    {
        $tester = new CommandTester((new Application(self::$kernel))->find($command));
        $tester->execute($args);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }

    public function testGithubCollectorReadsDescriptorsAndSkipsForksAndCoreCopies(): void
    {
        self::bootKernel();
        $this->resetSchema();
        // a core module, so that a patched copy of it found on GitHub is ignored
        $this->exec('app:collect:descriptors', ['paths' => [__DIR__.'/../fixtures/workspace/htdocs']]);

        $repo = static fn (string $name, array $extra = []) => $extra + [
            'full_name' => 'acme/'.$name, 'name' => $name, 'html_url' => 'https://github.example/acme/'.$name,
            'clone_url' => 'https://github.example/acme/'.$name.'.git', 'fork' => false, 'archived' => false,
            'size' => 100, 'stargazers_count' => 7, 'pushed_at' => '2026-01-01T00:00:00Z',
            'license' => ['spdx_id' => 'GPL-3.0'], 'owner' => ['login' => 'acme'], 'description' => 'Stock with lots for Dolibarr', 'topics' => ['dolibarr-module'],
        ];
        $items = [
            $repo('acmestock'),
            $repo('acmestock-fork', ['fork' => true]),
            $repo('dolibarr'),
            $repo('huge', ['size' => 900 * 1024]),
            $repo('patchedcore'),
        ];
        static::getContainer()->set(GithubClient::class, $this->githubClient(
            static fn () => new MockResponse(json_encode(['total_count' => count($items), 'items' => $items])),
        ));
        static::getContainer()->set(RepositoryFetcher::class, new class(self::FIXTURES) implements RepositoryFetcher {
            public function __construct(private string $dir) {}

            public function fetchDescriptors(string $cloneUrl): array
            {
                return match (true) {
                    str_ends_with($cloneUrl, '/acmestock.git') => [[
                        'path' => 'core/modules/modAcmeStock.class.php',
                        'descriptor' => (string) file_get_contents($this->dir.'/acmestock/core/modules/modAcmeStock.class.php'),
                        'manifest' => (string) file_get_contents($this->dir.'/acmestock/docs/features.yml'),
                    ]],
                    str_ends_with($cloneUrl, '/patchedcore.git') => [[
                        'path' => 'core/modules/modProduct.class.php',
                        'descriptor' => '<?php class modProduct extends DolibarrModules { function __construct($db) { $this->version = "1"; } }',
                        'manifest' => null,
                    ]],
                    default => throw new \RuntimeException('should not be fetched: '.$cloneUrl),
                };
            }
        });

        $display = $this->exec('app:collect:github', ['--query' => ['topic:dolibarr-module']]);
        self::assertStringContainsString('2 dépôt(s) retenu(s) ; écartés : 1 fork(s), 1 trop gros, 1 copie(s) de Dolibarr', $display);
        self::assertMatchesRegularExpression('/Modules créés\s+1/', $display);
        self::assertMatchesRegularExpression('/Copies de modules du cœur ignorées\s+1/', $display);
        self::assertMatchesRegularExpression('/Fonctionnalités importées \(features.yml\)\s+3/', $display);

        $modules = static::getContainer()->get(ModuleRepository::class);
        static::getContainer()->get('doctrine')->getManager()->clear();
        $stock = $modules->findOneByKey('acmestock');
        self::assertSame('https://github.example/acme/acmestock', $stock->getUrl());
        self::assertSame('GPL-3.0', $stock->getLicense());
        self::assertSame('Stock with lots for Dolibarr', $stock->getDescription(), 'repo description replaces an untranslatable descriptor description');
        $source = $stock->findSource(SourceType::Github);
        self::assertSame(7, $source->getPayload()['stars']);
        self::assertCount(3, $stock->getCoverages());

        $product = $modules->findOneByKey('product');
        self::assertTrue($product->isCore());
        self::assertNull($product->findSource(SourceType::Github), 'core module untouched by the patched copy');
    }

    public function testCorePrsAreSlicedUnderTheSearchLimitAndClassified(): void
    {
        self::bootKernel();
        $this->resetSchema();
        $pr = static fn (int $n, string $title, ?string $closed = '2024-02-01T00:00:00Z', array $labels = []) => [
            'number' => $n, 'title' => $title, 'user' => ['login' => 'dev'.$n], 'labels' => array_map(static fn ($l) => ['name' => $l], $labels),
            'comments' => 2, 'created_at' => '2024-01-01T00:00:00Z', 'closed_at' => $closed, 'html_url' => 'https://github.example/pr/'.$n,
        ];
        static::getContainer()->set(GithubClient::class, $this->githubClient(function (string $url, array $q) use ($pr) {
            $query = $q['q'];
            $open = str_contains($query, 'is:open');
            // the whole period is "too big" (1500) → must be split; halves fit
            $wholePeriod = str_contains($query, 'created:2020-01-01..2024-12-31');
            if ('1' === ($q['per_page'] ?? '')) {
                return new MockResponse(json_encode(['total_count' => $open ? 1 : ($wholePeriod ? 1500 : 2), 'items' => []]));
            }
            $items = $open
                ? [$pr(1, 'NEW Add a kanban view on projects', null)]
                : (str_contains($query, 'created:2020-01-01')
                    ? [$pr(2, 'FIX wrong VAT rounding'), $pr(3, 'Add multi-currency on expense reports')]
                    : [$pr(4, 'Qual: clean code', '2024-03-01T00:00:00Z', ['Feature request']), $pr(2, 'FIX wrong VAT rounding')]);

            return new MockResponse(json_encode(['total_count' => count($items), 'items' => $items]));
        }));

        $display = $this->exec('app:collect:core-prs', ['--since' => '2020-01-01', '--until' => '2024-12-31']);
        self::assertMatchesRegularExpression('/Total \(pr\)\s+4/', $display);
        self::assertMatchesRegularExpression('/dont nouvelles fonctionnalités \/ demandes\s+3/', $display);

        $searches = array_filter($this->queries, static fn ($q) => str_contains($q, 'is:unmerged'));
        self::assertContains('repo:Dolibarr/dolibarr is:pr is:closed is:unmerged created:2020-01-01..2022-07-02', $searches, 'period split in two halves');

        $repo = static::getContainer()->get(CoreProposalRepository::class);
        $open = $repo->findOneBy(['number' => 1]);
        self::assertSame(CoreProposal::STATE_OPEN, $open->getState());
        self::assertTrue($open->isFeatureLike());
        self::assertFalse($repo->findOneBy(['number' => 2])->isFeatureLike());
        self::assertTrue($repo->findOneBy(['number' => 4])->isFeatureLike(), 'feature label');
        self::assertSame(['Feature request'], $repo->findOneBy(['number' => 4])->getLabels());

        // replay: no duplicate
        $this->exec('app:collect:core-prs', ['--since' => '2020-01-01', '--until' => '2024-12-31']);
        self::assertSame(4, $repo->count([]));
    }

    public function testFeatureTitleHeuristic(): void
    {
        self::assertTrue(CoreProposal::isFeatureTitle('NEW: lot tracking on receptions'));
        self::assertTrue(CoreProposal::isFeatureTitle('[New] option to hide prices'));
        self::assertTrue(CoreProposal::isFeatureTitle('Feature: webhooks'));
        self::assertFalse(CoreProposal::isFeatureTitle('FIX #123 wrong total'));
        self::assertFalse(CoreProposal::isFeatureTitle('Qual: phpstan'));
        self::assertFalse(CoreProposal::isFeatureTitle('Renewal of contracts'), '"new" must be a leading word');
    }

    public function testGithubClientWaitsForTheRateLimitReset(): void
    {
        $calls = 0;
        $sleeps = [];
        $http = new MockHttpClient(function () use (&$calls) {
            ++$calls;
            if (1 === $calls) {
                return new MockResponse('{"message":"rate limit"}', ['http_code' => 403, 'response_headers' => ['x-ratelimit-remaining: 0', 'x-ratelimit-reset: '.(time() + 30)]]);
            }

            return new MockResponse(json_encode(['total_count' => 1, 'items' => [['id' => 1]]]));
        });
        $client = new GithubClient($http, 'secret-token', function (float $s) use (&$sleeps) { $sleeps[] = $s; });

        self::assertSame(1, $client->totalCount('repositories', 'x'));
        self::assertSame(2, $calls);
        self::assertCount(1, $sleeps);
        self::assertGreaterThan(25, $sleeps[0]);
        self::assertLessThanOrEqual(31, $sleeps[0]);
    }

    public function testRefsAreExtractedFromTitleAndBody(): void
    {
        self::assertSame([42773, 1200], CoreProposal::extractRefs('NEW #42773 Duplicates (see https://github.com/Dolibarr/dolibarr/issues/1200, and #42775 itself)', 42775));
        self::assertSame([], CoreProposal::extractRefs('Version 18.0.2 is #1 in color #fff and issue#12'), 'short numbers and anchors ignored');
        self::assertSame([3456], CoreProposal::extractRefs('Fix https://github.com/Dolibarr/dolibarr/pull/3456'));
    }

    public function testIssuesAreCollectedWithBodyRefsAndReactions(): void
    {
        self::bootKernel();
        $this->resetSchema();
        static::getContainer()->set(GithubClient::class, $this->githubClient(function (string $url, array $q) {
            $issue = str_contains($q['q'], 'is:issue');
            self::assertTrue($issue, 'issues are searched with is:issue');
            if ('1' === ($q['per_page'] ?? '')) {
                return new MockResponse(json_encode(['total_count' => 1, 'items' => []]));
            }
            $open = str_contains($q['q'], 'is:open');

            return new MockResponse(json_encode(['total_count' => 1, 'items' => [[
                'number' => $open ? 500 : 501, 'title' => 'Feature request: lot expiry alerts', 'user' => ['login' => 'u'],
                'labels' => [['name' => 'Feature request']], 'comments' => 1, 'created_at' => '2024-01-01T00:00:00Z',
                'closed_at' => $open ? null : '2024-02-01T00:00:00Z', 'html_url' => 'https://github.example/i/500',
                'body' => "We need:\n- expiry dates on lots\n- alerts\nSee #499", 'reactions' => ['+1' => 7],
            ]]]));
        }));
        $tester = new CommandTester((new Application(self::$kernel))->find('app:collect:core-prs'));
        $tester->execute(['--kind' => 'issue', '--since' => '2024-01-01', '--until' => '2024-12-31']);
        $tester->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/Total \(issue\)\s+2/', $tester->getDisplay());

        $item = static::getContainer()->get(CoreProposalRepository::class)->findOneBy(['number' => 500]);
        self::assertTrue($item->isIssue());
        self::assertSame(CoreProposal::STATE_OPEN, $item->getState());
        self::assertSame([499], $item->getRefs());
        self::assertSame(7, $item->getThumbsUp());
        self::assertStringContainsString('expiry dates on lots', $item->getBody());
        self::assertTrue($item->isFeatureLike(), 'Feature request label');
        self::assertSame(CoreProposal::STATE_CLOSED, static::getContainer()->get(CoreProposalRepository::class)->findOneBy(['number' => 501])->getState());
    }

    public function testAnOrganisationRefusingClassicTokensIsReadAnonymously(): void
    {
        $seen = [];
        $client = new GithubClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$seen) {
            $auth = (bool) preg_grep('/^authorization:/i', $options['headers'] ?? []);
            $seen[] = $auth;

            return $auth
                ? new MockResponse('{"message":"`Dolibarr` forbids access via a personal access token (classic)."}', ['http_code' => 403])
                : new MockResponse(json_encode([['full_name' => 'someone/fork']]));
        }), 'ghp_'.'fake', static fn () => null);
        self::assertSame([['full_name' => 'someone/fork']], iterator_to_array($client->forks('Dolibarr/dolibarr-community-modules'), false));
        self::assertSame([true, false], $seen, 'one try with the token, then anonymously');
    }

    public function testAShortPageInTheMiddleDoesNotStopTheSearch(): void
    {
        // observed on GitHub: 720 results, page 3 holds 99 items, pages 4 to 8 follow
        $sizes = [1 => 100, 2 => 100, 3 => 99, 4 => 100, 5 => 100, 6 => 100, 7 => 100, 8 => 20];
        $client = $this->githubClient(static function (string $url, array $q) use ($sizes) {
            $page = (int) $q['page'];
            $items = [];
            for ($i = 0; $i < ($sizes[$page] ?? 0); ++$i) {
                $items[] = ['full_name' => "o/p{$page}-{$i}"];
            }

            return new MockResponse(json_encode(['total_count' => 720, 'items' => $items]));
        });
        self::assertCount(719, iterator_to_array($client->search('repositories', 'dolibarr module'), false));
    }

    public function testSearchIsSplitByDateBeyondTheThousandResultsLimit(): void
    {
        // 2 600 repositories over 2020: one query would return only the first 1000
        $all = [];
        for ($i = 0; $i < 2600; ++$i) {
            $all[] = ['full_name' => 'o/r'.$i, 'created' => (new \DateTimeImmutable('2020-01-01'))->modify('+'.($i % 366).' days')->format('Y-m-d')];
        }
        $client = $this->githubClient(static function (string $url, array $q) use ($all) {
            preg_match('/created:(\S+)\.\.(\S+)/', $q['q'], $m);
            $in = array_values(array_filter($all, static fn ($r) => $r['created'] >= $m[1] && $r['created'] <= $m[2]));
            $page = (int) ($q['page'] ?? 1);
            $per = (int) $q['per_page'];
            $visible = array_slice($in, 0, 1000); // the API never goes beyond 1000

            return new MockResponse(json_encode(['total_count' => count($in), 'items' => array_slice($visible, ($page - 1) * $per, $per)]));
        });
        $truncated = [];
        $names = [];
        foreach ($client->searchComplete('repositories', 'dolibarr in:name', new \DateTimeImmutable('2020-01-01'), new \DateTimeImmutable('2020-12-31'), $truncated) as $repo) {
            $names[$repo['full_name']] = true;
        }
        self::assertCount(2600, $names, 'every repository, not the first 1000');
        self::assertSame([], $truncated);
    }

    public function testForksWithOwnCommitsAreTaggedSourcesAndNeverRewriteTheModule(): void
    {
        self::bootKernel();
        $this->resetSchema();
        $acme = (string) file_get_contents(self::FIXTURES.'/acmestock/core/modules/modAcmeStock.class.php');
        $base = static fn (string $full, array $extra = []) => $extra + [
            'full_name' => $full, 'name' => explode('/', $full)[1], 'html_url' => 'https://github.example/'.$full,
            'clone_url' => 'https://github.example/'.$full.'.git', 'fork' => false, 'archived' => false, 'size' => 100,
            'stargazers_count' => 0, 'created_at' => '2024-01-01T00:00:00Z', 'pushed_at' => '2025-06-01T00:00:00Z',
            'license' => null, 'owner' => ['login' => explode('/', $full)[0]], 'description' => null, 'topics' => [],
        ];
        $forks = [
            $base('coop/acmestock', ['fork' => true]),                                                 // own commits
            $base('copier/acmestock', ['fork' => true, 'pushed_at' => '2024-01-01T00:10:00Z']),         // a mere copy
            $base('other/acmestock-plus', ['fork' => true]),                                           // class renamed
        ];
        static::getContainer()->set(GithubClient::class, $this->githubClient(static function (string $url) use ($base, $forks) {
            if (str_contains($url, '/repos/acme/acmestock/forks')) {
                return new MockResponse(json_encode($forks));
            }
            if (str_contains($url, '/users/acme/repos')) {
                return new MockResponse(json_encode([$base('acme/acmestock'), $base('acme/einvoicing')]));  // no "dolibarr" in its name
            }

            return new MockResponse(json_encode(['total_count' => 1, 'items' => [$base('acme/acmestock')]]));
        }));
        static::getContainer()->set(RepositoryFetcher::class, new class($acme) implements RepositoryFetcher {
            public array $fetched = [];

            public function __construct(private string $acme) {}

            public function fetchDescriptors(string $cloneUrl): array
            {
                $this->fetched[] = $cloneUrl;
                $item = static fn (string $code) => [['path' => 'core/modules/x.class.php', 'descriptor' => $code, 'manifest' => null]];

                return match (true) {
                    str_ends_with($cloneUrl, 'acme/acmestock.git') => $item($this->acme),
                    str_ends_with($cloneUrl, 'acme/einvoicing.git') => $item('<?php class modEInvoicing extends DolibarrModules { function __construct($db) { $this->numero = 450000; $this->editor_name = "Acme"; $this->version = "1.0"; } }'),
                    // the fork changed the description and the publisher: it must not overwrite the original
                    str_ends_with($cloneUrl, 'coop/acmestock.git') => $item(str_replace('class modAcmeStock', 'class modAcmeStock', preg_replace('/\$this->editor_name\s*=\s*[^;]+;/', '$this->editor_name = "Coop";', $this->acme))),
                    str_ends_with($cloneUrl, 'other/acmestock-plus.git') => $item('<?php class modAcmeStockPlus extends DolibarrModules { function __construct($db) { $this->editor_name = "Acme"; $this->version = "2.0"; } }'),
                    default => throw new \RuntimeException('should not be fetched: '.$cloneUrl),
                };
            }
        });

        $display = $this->exec('app:collect:github', ['--query' => ['topic:dolibarr-module'], '--owners' => true, '--forks' => true]);
        self::assertStringContainsString('1 dépôt(s) de plus chez ces comptes', $display);
        self::assertStringContainsString('2 fork(s) avec des commits propres', $display);

        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $modules = static::getContainer()->get(ModuleRepository::class);
        self::assertNotNull($modules->findOneByKey('einvoicing'), 'found through the account of a publisher');

        $stock = $modules->findOneByKey('acmestock');
        self::assertNotSame('Coop', $stock->getEditorName(), 'a fork never rewrites the module');
        self::assertFalse($stock->isForkOnly());
        $forkSources = array_values(array_filter($stock->getSources()->toArray(), static fn ($s) => $s->isFork()));
        self::assertCount(1, $forkSources);
        self::assertSame('acme/acmestock', $forkSources[0]->getForkParent());
        self::assertStringContainsString('(fork)', $forkSources[0]->getLabel());

        $plus = $modules->findOneByKey('acmestockplus');
        self::assertTrue($plus->isForkOnly(), 'known only through a fork: listed, not counted for the editor');
    }
}

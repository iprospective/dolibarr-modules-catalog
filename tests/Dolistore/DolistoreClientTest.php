<?php

namespace App\Tests\Dolistore;

use App\Dolistore\DolistoreClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class DolistoreClientTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir().'/dolistore-test-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->cacheDir);
    }

    public function testHonoursRobotsCrawlDelayBetweenRequestsAndCaches(): void
    {
        $fixtures = new FixtureHttpClient();
        $sleeps = [];
        $client = new DolistoreClient($fixtures->client(), $this->cacheDir, 2.0, function (float $s) use (&$sleeps) { $sleeps[] = $s; });

        self::assertSame(3.0, $client->crawlDelay(), 'robots.txt Crawl-delay (3) wins over the minimum (2)');
        $first = $client->get('product.php', ['id' => 101, 'l' => 'en'], 3600);
        $client->get('product.php', ['id' => 102, 'l' => 'en'], 3600);
        $again = $client->get('product.php', ['id' => 101, 'l' => 'en'], 3600);

        self::assertSame($first, $again);
        self::assertCount(3, $fixtures->requests, 'robots + 2 products; the 3rd call is served from the cache');
        self::assertNotEmpty($sleeps);
        foreach ($sleeps as $s) {
            self::assertLessThanOrEqual(3.0, $s);
        }
        self::assertGreaterThan(2.5, max($sleeps), 'waits up to the crawl delay between two requests');
    }

    public function testNotFoundIsCachedAsNull(): void
    {
        $fixtures = new FixtureHttpClient();
        $client = new DolistoreClient($fixtures->client(), $this->cacheDir, 0.0, static fn () => null);

        self::assertNull($client->get('product.php', ['id' => 5555], 3600));
        self::assertNull($client->get('product.php', ['id' => 5555], 3600));
        self::assertSame(2, count($fixtures->requests), 'robots + one fetch only');
    }

    public function testRetriesServerErrorsThenFails(): void
    {
        $fixtures = new FixtureHttpClient();
        $fixtures->statusOverrides = ['product.php' => 503];
        $client = new DolistoreClient($fixtures->client(), $this->cacheDir, 0.0, static fn () => null);

        try {
            $client->get('product.php', ['id' => 101], 3600);
            self::fail('expected an exception');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('503', $e->getMessage());
        }
        self::assertCount(4, $fixtures->requests, 'robots + 3 attempts');
        self::assertFileDoesNotExist($this->cacheDir.'/product-id-101.html', 'errors are not cached');
    }
}

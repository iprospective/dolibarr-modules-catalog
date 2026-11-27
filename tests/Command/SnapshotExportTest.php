<?php

namespace App\Tests\Command;

use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class SnapshotExportTest extends DatabaseTestCase
{
    public function testWritesDatedJsonlAndManifest(): void
    {
        self::bootKernel();
        $this->resetSchema();
        $app = new Application(self::$kernel);
        (new CommandTester($app->find('app:collect:descriptors')))->execute(['paths' => [__DIR__.'/../fixtures/workspace/custom']]);

        $root = sys_get_temp_dir().'/snap-'.bin2hex(random_bytes(4));
        try {
            $tester = new CommandTester($app->find('app:snapshot:export'));
            $tester->execute(['dir' => $root]);
            $tester->assertCommandIsSuccessful();

            $dirs = glob($root.'/*', GLOB_ONLYDIR);
            self::assertCount(1, $dirs);
            self::assertMatchesRegularExpression('#/\d{4}-\d{2}-\d{2}_\d{4}$#', $dirs[0], 'dated directory');
            $manifest = json_decode((string) file_get_contents($dirs[0].'/manifest.json'), true);
            self::assertSame(2, $manifest['counts']['modules']);
            self::assertSame(3, $manifest['counts']['features']);
            self::assertArrayHasKey('code_commit', $manifest);

            $lines = gzfile($dirs[0].'/module_sources.jsonl.gz');
            self::assertCount(2, $lines);
            $row = json_decode($lines[0], true);
            self::assertIsArray($row['payload'], 'JSON columns are exported as JSON, not as strings');
            self::assertArrayHasKey('module_key', $row);
        } finally {
            (new Filesystem())->remove($root);
        }
    }
}

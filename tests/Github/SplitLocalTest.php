<?php

namespace App\Tests\Github;

use App\Github\GitHistoryReader;
use PHPUnit\Framework\TestCase;

/** A local checkout that holds several modules: the history is read from its top, under the module. */
final class SplitLocalTest extends TestCase
{
    public function testDirectoryInsideRepository(): void
    {
        $top = sys_get_temp_dir().'/dmc-split-'.bin2hex(random_bytes(4));
        mkdir($top.'/htdocs/awstats', 0777, true);
        exec('git -C '.escapeshellarg($top).' init -q 2>&1');
        try {
            [$root, $path] = GitHistoryReader::splitLocal($top.'/htdocs/awstats');
            self::assertSame(realpath($top), realpath($root));
            self::assertSame('htdocs/awstats', $path);
            self::assertSame('', GitHistoryReader::splitLocal($top)[1]);
        } finally {
            exec('rm -rf '.escapeshellarg($top));
        }
    }

    public function testOutsideGit(): void
    {
        $dir = sys_get_temp_dir().'/dmc-nogit-'.bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            self::assertSame([$dir, ''], GitHistoryReader::splitLocal($dir));
        } finally {
            rmdir($dir);
        }
    }
}

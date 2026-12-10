<?php

namespace App\Tests\Code;

use App\Code\CodeMirror;
use PHPUnit\Framework\TestCase;

/** Where the mirror of a repository lives (RM4065, RM4067): one place per forge and path, never outside. */
final class CodeMirrorTest extends TestCase
{
    public function testDirectoryOfARepository(): void
    {
        $m = new CodeMirror('/data/code');
        self::assertSame('/data/code/github.com/dolicloud/dolimods.git', $m->dir('https://github.com/DoliCloud/DoliMods'));
        self::assertSame('/data/code/github.com/dolicloud/dolimods.git', $m->dir('https://github.com/DoliCloud/DoliMods.git'));
        self::assertSame('/data/code/gitlab.com/group/sub/proj.git', $m->dir('https://gitlab.com/group/sub/proj.git'));
        foreach (['https://github.com/../etc', 'https://github.com/a/..', 'https://github.com/a/./b', 'file:///etc/passwd', 'git@github.com:a/b.git', 'https://github.com/a', 'http://github.com/a/b'] as $bad) {
            self::assertNull($m->dir($bad), $bad);
        }
    }

    public function testForksLiveInTheMirrorOfTheirFamily(): void
    {
        $dir = sys_get_temp_dir().'/dmc-fam-'.bin2hex(random_bytes(4));
        try {
            $m = new CodeMirror($dir);
            $m->setFamilies([
                'https://github.com/Fork/Subtotal' => 'https://github.com/Origin/Subtotal',
                'https://github.com/x/dolibarr' => 'https://github.com/Dolibarr/dolibarr', // too big: its own mirror
            ]);
            self::assertSame($dir.'/github.com/origin/subtotal.git', $m->dir('https://github.com/fork/subtotal'));
            self::assertSame('refs/forks/fork/subtotal', $m->ref('https://github.com/Fork/Subtotal.git'));
            self::assertSame('HEAD', $m->ref('https://github.com/Origin/Subtotal'));
            self::assertSame($dir.'/github.com/fork/subtotal.git', $m->ownDir('https://github.com/Fork/Subtotal'));
            self::assertSame($dir.'/github.com/x/dolibarr.git', $m->dir('https://github.com/x/dolibarr'));
            // read back from forks.json by another instance
            self::assertSame('https://github.com/Origin/Subtotal', (new CodeMirror($dir))->familyOf('https://github.com/fork/subtotal'));
        } finally {
            exec('rm -rf '.escapeshellarg($dir));
        }
    }
}

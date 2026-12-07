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
}

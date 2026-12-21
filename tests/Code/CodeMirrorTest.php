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

    public function testTagsAreNotedWithTheBranchesWithoutFetchingThem(): void
    {
        $dir = sys_get_temp_dir().'/dmc-tags-'.bin2hex(random_bytes(4));
        $run = static function (string $cwd, string ...$args): void {
            $p = new \Symfony\Component\Process\Process(['git', ...$args], $cwd, ['GIT_AUTHOR_NAME' => 'T', 'GIT_AUTHOR_EMAIL' => 't@example.org', 'GIT_COMMITTER_NAME' => 'T', 'GIT_COMMITTER_EMAIL' => 't@example.org']);
            $p->mustRun();
        };
        try {
            mkdir($dir.'/src', 0777, true);
            $run($dir.'/src', 'init', '-q', '-b', 'main');
            file_put_contents($dir.'/src/a.txt', 'a');
            $run($dir.'/src', 'add', '.');
            $run($dir.'/src', 'commit', '-q', '-m', 'one');
            $run($dir.'/src', 'tag', 'v1.0');
            $run($dir.'/src', 'tag', '-a', 'v1.1', '-m', 'annotated');
            mkdir($dir.'/code/github.com/acme', 0777, true);
            $run($dir, 'clone', '-q', '--bare', '--no-tags', $dir.'/src', $dir.'/code/github.com/acme/mod.git');
            $commit = trim((string) file_get_contents($dir.'/src/.git/refs/heads/main'));

            $m = new CodeMirror($dir.'/code');
            self::assertSame([], $m->tags('https://github.com/acme/mod'), 'the mirror itself keeps no tag');
            self::assertTrue($m->noteRefs('https://github.com/acme/mod'));
            self::assertSame(['v1.0' => $commit, 'v1.1' => $commit], $m->tags('https://github.com/acme/mod'), 'an annotated tag is noted with its commit');
            self::assertSame(['main'], $m->branches('https://github.com/acme/mod'));
        } finally {
            (new \Symfony\Component\Filesystem\Filesystem())->remove($dir);
        }
    }
}

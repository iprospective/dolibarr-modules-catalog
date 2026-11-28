<?php

namespace App\Tests\Docs;

use App\Classification\CoverageWriter;
use App\Docs\DocsApplier;
use App\Docs\DocsFetcher;
use App\Docs\RawStore;
use App\Twig\DocsExtension;
use PHPUnit\Framework\TestCase;

/** RM3947: README and changelog of the modules, the raw store, their display. */
final class DocsTest extends TestCase
{
    public function testTheDocumentationFilesAreRecognised(): void
    {
        foreach (['README.md', 'readme', 'README-fr.md', 'readme_en.txt', 'ChangeLog', 'CHANGELOG.md', 'HISTORY.rst', 'NEWS'] as $name) {
            self::assertMatchesRegularExpression(DocsFetcher::DOC_FILE, $name);
        }
        foreach (['readme.php', 'mymodule.md', 'changelog.php', 'README.md.bak'] as $name) {
            self::assertDoesNotMatchRegularExpression(DocsFetcher::DOC_FILE, $name);
        }
    }

    public function testTheBestReadmeOfTheFolderOfTheModule(): void
    {
        $paths = ['README.md', 'mymod/README-fr.md', 'mymod/README.md', 'mymod/ChangeLog.md', 'other/README.md'];
        self::assertSame('mymod/README.md', DocsApplier::best($paths, 'mymod', 'readme', false), 'no language suffix first');
        self::assertSame('mymod/ChangeLog.md', DocsApplier::best($paths, 'mymod', 'changelog', false));
        self::assertNull(DocsApplier::best($paths, 'third', 'readme', false), 'the README of a collection is not the module\'s');
        self::assertSame('README.md', DocsApplier::best($paths, 'third', 'readme', true), 'a repository with one module: its root README');
        self::assertSame('README-fr.md', DocsApplier::best(['README-fr.md', 'README-es.md'], '', 'readme', true), 'French before the other languages');
    }

    public function testTheRawStoreKeepsTheFilesAndTheCommit(): void
    {
        $root = sys_get_temp_dir().'/dmc-raw-test-'.bin2hex(random_bytes(4));
        $store = new RawStore($root, '/unused');
        $url = 'https://github.com/acme/my-module';
        self::assertNull($store->meta($url));
        $store->save($url, str_repeat('a', 40), ['README.md' => '# Hello', 'sub/../ChangeLog' => 'v1']);
        self::assertSame(str_repeat('a', 40), $store->meta($url)['commit']);
        self::assertSame('# Hello', $store->read($url, 'README.md'));
        self::assertStringStartsWith($root.'/git/github.com/acme/my-module', $store->repoDir($url));
        self::assertStringNotContainsString('..', implode(' ', glob($store->repoDir($url).'/files/*/*') ?: []), 'no path outside the store');
        (new \Symfony\Component\Filesystem\Filesystem())->remove($root);
    }

    public function testTheReadmeIsReducedToItsWordsForTheExtraction(): void
    {
        $text = CoverageWriter::plainText("# Title\n![build](https://ci/badge.svg) Manages [lots](doc.md) and <b>expiry</b>\n```php\necho 1;\n```\nSee https://x.example");
        self::assertStringContainsString('Manages lots and expiry', $text);
        self::assertStringNotContainsString('echo', $text);
        self::assertStringNotContainsString('badge', $text);
        self::assertStringNotContainsString('https', $text);
    }

    public function testTheReadmeIsShownWithoutHtmlNorImagesAndWithLinksToTheRepository(): void
    {
        $html = (new DocsExtension())->render("# Doc\n<script>alert(1)</script>\n[Guide](docs/guide.md) [js](javascript:alert(1))\n![shot](img/a.png)", ['repo' => 'https://github.com/acme/m', 'commit' => 'abc', 'readme_path' => 'mymod/README.md'], 'readme');
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringNotContainsString('<img', $html, 'images are links: nothing loaded from elsewhere');
        self::assertStringContainsString('href="https://github.com/acme/m/blob/abc/mymod/docs/guide.md"', $html);
        self::assertStringContainsString('href="https://raw.githubusercontent.com/acme/m/abc/mymod/img/a.png"', $html);
        self::assertStringContainsString('<pre class="doc-plain">', (new DocsExtension())->render('v1 <b>', ['readme_path' => 'README.txt']));
    }
}

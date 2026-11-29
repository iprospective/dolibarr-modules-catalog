<?php

namespace App\Tests\Media;

use App\Docs\RawStore;
use App\Media\ImageFinder;
use App\Media\MediaStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** RM3958: where the logos and screenshots are found, how they are kept. */
final class MediaTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/dmc-media-test-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new \Symfony\Component\Filesystem\Filesystem())->remove($this->root);
    }

    public function testTheImagesOfAReadmeWithoutBadges(): void
    {
        $md = "![build](https://img.shields.io/badge/x.svg) ![Écran](img/screen.png)\n<img src=\"docs/list.jpg\">\n![](https://github.com/acme/m/blob/main/shot.png)\n![logo](img/logo.png)";
        self::assertSame([
            'https://raw.githubusercontent.com/acme/m/abc/mymod/img/screen.png',
            'https://raw.githubusercontent.com/acme/m/abc/mymod/docs/list.jpg',
            'https://raw.githubusercontent.com/acme/m/main/shot.png',
        ], ImageFinder::readmeImages($md, 'https://raw.githubusercontent.com/acme/m/abc/mymod/'));
    }

    public function testTheGalleryOfADolistorePage(): void
    {
        $html = '<img id="bigpic" src="/wrapper.php?hashp=AAA" /> <a href="/wrapper.php?hashp=AAA"><img id="thumb_1"></a><a href="/wrapper.php?hashp=BBB"><img class="x" id="thumb_2"></a>';
        self::assertSame(['https://www.dolistore.com/wrapper.php?hashp=AAA', 'https://www.dolistore.com/wrapper.php?hashp=BBB'], ImageFinder::dolistoreImages($html));
    }

    public function testTheLogoOfAWebsite(): void
    {
        $page = '<html><head><link rel="icon" href="/fav-16.png" sizes="16x16"><link rel="apple-touch-icon" href="/touch.png"></head><body><header><img class="partners" src="/p.png"><img class="site-logo" src="img/logo.svg"></header></body></html>';
        $finder = new ImageFinder(new MockHttpClient([new MockResponse($page, ['url' => 'https://acme.example/fr/'])]));
        $found = $finder->siteLogos('acme.example');
        self::assertSame('https://acme.example/fr/img/logo.svg', $found['logo']);
        self::assertSame(['https://acme.example/touch.png', 'https://acme.example/fav-16.png', 'https://acme.example/favicon.ico'], $found['icons']);
    }

    public function testRasterImagesAreReEncodedAndSvgWithScriptsRefused(): void
    {
        $store = new MediaStore(new RawStore($this->root, '/unused'), new MockHttpClient());
        $img = imagecreatetruecolor(800, 400);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        $kept = $store->store($png, 'image/png', 400, 160);
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}\.webp$/', $kept['file']);
        self::assertSame([320, 160], [$kept['width'], $kept['height']], 'resized within 400 × 160');
        self::assertNotNull($store->path($kept['file']));
        self::assertNull($store->store($png, 'image/png', 400, 160, 500), 'too small');

        self::assertNotNull($store->store('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><path d="M0 0h10"/></svg>', 'image/svg+xml', 1, 1));
        self::assertNull($store->store('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'image/svg+xml', 1, 1));
        self::assertNull($store->store('<svg onload="alert(1)"></svg>', 'image/svg+xml', 1, 1));
        self::assertNull($store->store('<svg><image href="https://tracker.example/x.png"/></svg>', 'image/svg+xml', 1, 1));
        self::assertNull($store->path('../../etc/passwd'));

        // a white logo on a transparent background is refused when asked (logos)
        $white = imagecreatetruecolor(200, 80);
        imagesavealpha($white, true);
        imagefill($white, 0, 0, imagecolorallocatealpha($white, 0, 0, 0, 127));
        imagefilledrectangle($white, 20, 20, 180, 60, imagecolorallocate($white, 255, 255, 255));
        ob_start();
        imagepng($white);
        $whitePng = (string) ob_get_clean();
        self::assertNull($store->store($whitePng, 'image/png', 400, 160, 1, true));
        self::assertNotNull($store->store($whitePng, 'image/png', 400, 160, 1, false));
    }

    public function testOnlyImagesAreDownloaded(): void
    {
        $store = new MediaStore(new RawStore($this->root, '/unused'), new MockHttpClient([
            new MockResponse('<html>not an image</html>', ['response_headers' => ['content-type' => 'image/png']]),
        ]));
        self::assertNull($store->download('https://x.example/a.png'), 'the content decides, not the declared type');
        self::assertNull($store->download('file:///etc/passwd'));
    }
}

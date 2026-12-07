<?php

namespace App\Media;

use App\Docs\RawStore;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The images of the catalogue (RM3958): logos of the editors, avatars of the contributors,
 * screenshots of the modules. Downloaded once and kept here (RAW_DIR/media), so that a visitor's
 * browser never calls a third party. Raster images are re-encoded by GD (resized, WebP: nothing of
 * the original file is served); an SVG is kept only without script, event handler nor external
 * reference. File name = hash of the content: served with a long cache (MediaController).
 */
final class MediaStore
{
    public const USER_AGENT = 'DolibarrModulesCatalog/1.0 (+https://dolibarr-modules.iprospective.fr/sources)';
    private const MAX_BYTES = 6_000_000;

    public function __construct(private readonly RawStore $raw, private readonly HttpClientInterface $http, private readonly ?\App\Code\CodeMirror $mirror = null)
    {
    }

    public function dir(): string
    {
        return $this->raw->root().'/media';
    }

    public function path(string $file): ?string
    {
        if (!preg_match('/^[0-9a-f]{40}\.(webp|svg)$/', $file)) {
            return null;
        }
        $path = $this->dir().'/'.substr($file, 0, 2).'/'.$file;

        return is_file($path) ? $path : null;
    }

    /** @return array{bytes: string, type: string}|null an image downloaded from $url, null if not an image */
    public function download(string $url, array $headers = []): ?array
    {
        if (!preg_match('#^https?://#i', $url)) {
            return null;
        }
        if (null !== ($image = $this->fromMirror($url))) {
            return $image;
        }
        try {
            $response = $this->http->request('GET', $url, ['timeout' => 20, 'max_redirects' => 5, 'headers' => ['User-Agent' => self::USER_AGENT, 'Accept' => 'image/*'] + $headers]);
            if (200 !== $response->getStatusCode()) {
                return null;
            }
            $declared = strtolower((string) ($response->getHeaders(false)['content-type'][0] ?? ''));
            $length = (int) ($response->getHeaders(false)['content-length'][0] ?? 0);
            if ($length > self::MAX_BYTES) {
                return null;
            }
            $bytes = $response->getContent(false);
        } catch (TransportException|\Symfony\Contracts\HttpClient\Exception\ExceptionInterface) {
            return null;
        }
        if ('' === $bytes || \strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: $declared;
        if (str_contains($type, 'svg') || (str_contains($declared, 'svg') && str_contains(substr($bytes, 0, 500), '<svg'))) {
            $type = 'image/svg+xml';
        }

        return str_starts_with($type, 'image/') ? ['bytes' => $bytes, 'type' => $type] : null;
    }

    /**
     * An image of a repository (raw.githubusercontent.com/<owner>/<repo>/<branch>/<path>) read in its local
     * mirror (RM4067) when it is there at the last commit: nothing asked to GitHub.
     *
     * @return array{bytes: string, type: string}|null
     */
    private function fromMirror(string $url): ?array
    {
        if (null === $this->mirror || !preg_match('#^https://raw\.githubusercontent\.com/([^/]+)/([^/]+)/[^/]+/(.+)$#', $url, $m)) {
            return null;
        }
        $repo = 'https://github.com/'.$m[1].'/'.$m[2];
        $path = rawurldecode($m[3]);
        if (!$this->mirror->has($repo) || str_contains('/'.$path.'/', '/../')) {
            return null;
        }
        try {
            $bytes = $this->mirror->read($repo, [$path], self::MAX_BYTES)[$path] ?? null;
        } catch (\Throwable) {
            return null;
        }
        if (null === $bytes || '' === $bytes) {
            return null;
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
        if (str_ends_with(strtolower($path), '.svg') && str_contains(substr($bytes, 0, 500), '<svg')) {
            $type = 'image/svg+xml';
        }

        return str_starts_with($type, 'image/') ? ['bytes' => $bytes, 'type' => $type] : null;
    }

    /**
     * Keeps an image, resized to fit $maxW × $maxH.
     *
     * @return array{file: string, width: int, height: int}|null null when it is not a usable image
     *                                                            (or smaller than $minSide)
     */
    public function store(string $bytes, string $type, int $maxW, int $maxH, int $minSide = 1, bool $refuseLight = false): ?array
    {
        if ('image/svg+xml' === $type) {
            return $this->storeSvg($bytes);
        }
        if ('image/x-icon' === $type || 'image/vnd.microsoft.icon' === $type) {
            $bytes = self::icoToPng($bytes) ?? '';
        }
        $src = '' !== $bytes ? @imagecreatefromstring($bytes) : false;
        if (false === $src) {
            return null;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        if (min($w, $h) < $minSide) {
            return null;
        }
        $ratio = min(1, $maxW / $w, $maxH / $h);
        $nw = max(1, (int) round($w * $ratio));
        $nh = max(1, (int) round($h * $ratio));
        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        if ($refuseLight && self::lightOnTransparent($dst)) {
            return null; // a white logo made for a dark header: invisible on our pages
        }
        ob_start();
        imagewebp($dst, null, 82);
        $out = (string) ob_get_clean();

        return '' === $out ? null : ['file' => $this->write($out, 'webp'), 'width' => $nw, 'height' => $nh];
    }

    /** Mostly transparent, and what is drawn is nearly white? */
    private static function lightOnTransparent(\GdImage $img): bool
    {
        [$w, $h] = [imagesx($img), imagesy($img)];
        $seen = $transparent = 0;
        $lum = 0.0;
        for ($y = 0; $y < $h; $y += max(1, intdiv($h, 30))) {
            for ($x = 0; $x < $w; $x += max(1, intdiv($w, 60))) {
                $c = imagecolorat($img, $x, $y);
                ++$seen;
                if ((($c >> 24) & 0x7F) > 100) {
                    ++$transparent;
                    continue;
                }
                $lum += (0.299 * (($c >> 16) & 0xFF) + 0.587 * (($c >> 8) & 0xFF) + 0.114 * ($c & 0xFF)) / 255;
            }
        }
        $drawn = $seen - $transparent;

        return $transparent > 0.1 * $seen && $drawn > 0 && $lum / $drawn > 0.85;
    }

    private function storeSvg(string $svg): ?array
    {
        $head = ltrim(substr($svg, 0, 2000));
        if (!preg_match('/^(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE svg[^>]*>\s*)?<svg\b/is', $head)
            || preg_match('/<script|<foreignObject|\bon[a-z]+\s*=|javascript:|<!ENTITY|xlink:href\s*=\s*["\'](?!#)|href\s*=\s*["\'](?!#)/i', $svg)) {
            return null; // anything active or external: not kept
        }
        $w = $h = 0;
        if (preg_match('/viewBox\s*=\s*["\']\s*[-\d.]+[\s,]+[-\d.]+[\s,]+([\d.]+)[\s,]+([\d.]+)/i', $svg, $m)) {
            [$w, $h] = [(int) round((float) $m[1]), (int) round((float) $m[2])];
        }

        return ['file' => $this->write($svg, 'svg'), 'width' => $w, 'height' => $h];
    }

    private function write(string $bytes, string $ext): string
    {
        $file = sha1($bytes).'.'.$ext;
        $dir = $this->dir().'/'.substr($file, 0, 2);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        if (!is_file($dir.'/'.$file)) {
            file_put_contents($dir.'/'.$file.'.tmp', $bytes);
            rename($dir.'/'.$file.'.tmp', $dir.'/'.$file);
        }

        return $file;
    }

    /** The biggest PNG or BMP image of an .ico file, as a PNG (GD reads no .ico). */
    private static function icoToPng(string $ico): ?string
    {
        if (\strlen($ico) < 6 || 0 !== unpack('v', substr($ico, 0, 2))[1] || 1 !== unpack('v', substr($ico, 2, 2))[1]) {
            return null;
        }
        $count = unpack('v', substr($ico, 4, 2))[1];
        $best = null;
        for ($i = 0; $i < $count; ++$i) {
            $e = substr($ico, 6 + 16 * $i, 16);
            if (16 !== \strlen($e)) {
                break;
            }
            $d = unpack('Cw/Ch/Cc/Cr/vp/vb/Vsize/Voffset', $e);
            $side = (0 === $d['w'] ? 256 : $d['w']);
            if (null === $best || $side > $best['side']) {
                $best = ['side' => $side, 'size' => $d['size'], 'offset' => $d['offset']];
            }
        }
        if (null === $best) {
            return null;
        }
        $data = substr($ico, $best['offset'], $best['size']);

        return str_starts_with($data, "\x89PNG") ? $data : null; // BMP entries: not worth it for a favicon
    }
}

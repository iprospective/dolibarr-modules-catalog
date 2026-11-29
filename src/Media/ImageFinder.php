<?php

namespace App\Media;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Where the images are (RM3958): the candidate URLs of a logo on a website, of the images of a
 * README, of the gallery of a Dolistore page. Pure parsing, the downloads are MediaStore's.
 */
final class ImageFinder
{
    /** badges, build status, counters: not screenshots */
    private const NOT_A_SCREENSHOT = '#(shields\.io|badge|travis-ci|codecov|coveralls|gitter|circleci|github\.com/[^/]+/[^/]+/(actions|workflows)|/workflows/|buymeacoffee|paypal|ko-fi|liberapay|opencollective|license|logo|icon|favicon|\.gif$|stars|forks|downloads)#i';

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    /**
     * Logo candidates of a website: an image named or classed "logo" near the top of the page, and
     * the icons, best first (touch icon, declared icons largest first, /favicon.ico).
     *
     * @return array{logo: ?string, icons: list<string>}
     */
    public function siteLogos(string $site): array
    {
        $site = preg_match('#^https?://#i', $site) ? $site : 'https://'.$site;
        try {
            $response = $this->http->request('GET', $site, ['timeout' => 15, 'max_redirects' => 5, 'headers' => ['User-Agent' => MediaStore::USER_AGENT, 'Accept' => 'text/html']]);
            $html = substr($response->getContent(false), 0, 600_000);
            $base = $response->getInfo('url') ?: $site;
        } catch (\Throwable) {
            return ['logo' => null, 'icons' => []];
        }
        $logo = null;
        // 1. <img> of the logo in the first part of the page (header)
        if (preg_match_all('/<img\b[^>]*>/i', substr($html, 0, 120_000), $imgs)) {
            foreach ($imgs[0] as $img) {
                if (preg_match('/(class|id|alt|src)\s*=\s*["\'][^"\']*logo/i', $img) && preg_match('/\ssrc\s*=\s*["\']([^"\']+)["\']/i', $img, $m)
                    && !preg_match('/^data:|partner|client|footer|payment/i', $m[1])) {
                    $logo = self::absolute($m[1], $base);
                    break;
                }
            }
        }
        // 2. touch icon, 3. icons (largest first)
        $icons = [];
        if (preg_match_all('/<link\b[^>]*>/i', $html, $links)) {
            foreach ($links[0] as $link) {
                if (!preg_match('/\srel\s*=\s*["\']([^"\']*)["\']/i', $link, $rel) || !preg_match('/\shref\s*=\s*["\']([^"\']+)["\']/i', $link, $href)) {
                    continue;
                }
                $rel = strtolower($rel[1]);
                if (str_contains($rel, 'apple-touch-icon')) {
                    $icons[] = [1000, self::absolute($href[1], $base)];
                } elseif (preg_match('/\bicon\b/', $rel)) {
                    $size = preg_match('/sizes\s*=\s*["\'](\d+)x/i', $link, $s) ? (int) $s[1] : (str_ends_with(strtolower(strtok($href[1], '?')), '.svg') ? 512 : 16);
                    $icons[] = [$size, self::absolute($href[1], $base)];
                }
            }
        }
        usort($icons, static fn ($a, $b) => $b[0] <=> $a[0]);
        $out = array_column($icons, 1);
        $out[] = self::absolute('/favicon.ico', $base);

        return ['logo' => $logo, 'icons' => array_values(array_unique(array_filter($out)))];
    }

    /**
     * The images of a README (Markdown or HTML), as absolute URLs: no badge nor icon.
     *
     * @param string $rawBase the URL its relative images are read from (raw files of the repository)
     *
     * @return list<string>
     */
    public static function readmeImages(string $markdown, string $rawBase, int $max = 4): array
    {
        $found = []; // offset => url: in the order of the document
        foreach (['/!\[[^\]]*\]\(\s*<?([^)\s>]+)>?(?:\s+"[^"]*")?\s*\)/', '/<img\b[^>]*\ssrc\s*=\s*["\']([^"\']+)["\']/i'] as $pattern) {
            if (preg_match_all($pattern, $markdown, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[1] as [$url, $offset]) {
                    $found[$offset] = $url;
                }
            }
        }
        ksort($found);
        $urls = array_values($found);
        $out = [];
        foreach ($urls as $url) {
            $url = html_entity_decode(trim($url));
            if ('' === $url || str_starts_with($url, 'data:') || preg_match(self::NOT_A_SCREENSHOT, $url)) {
                continue;
            }
            $abs = self::absolute($url, $rawBase);
            // an image of a GitHub page (blob) is served raw
            $abs = preg_replace('#^https://github\.com/([^/]+)/([^/]+)/blob/#', 'https://raw.githubusercontent.com/$1/$2/', $abs);
            $out[$abs] = true;
            if (\count($out) >= $max) {
                break;
            }
        }

        return array_keys($out);
    }

    /**
     * The gallery of a Dolistore product page (cached HTML): its full-size images, in order.
     *
     * @return list<string>
     */
    public static function dolistoreImages(string $html, int $max = 3): array
    {
        $out = [];
        if (preg_match('/<img[^>]*id="bigpic"[^>]*src="([^"]+)"/i', $html, $m)) {
            $out[] = $m[1];
        }
        if (preg_match_all('/<a[^>]*href="(\/wrapper\.php\?hashp=[A-Za-z0-9]+)"[^>]*>\s*<img[^>]*id="thumb_/i', $html, $m)) {
            $out = array_merge($out, $m[1]);
        }
        $out = array_values(array_unique(array_map(static fn ($u) => self::absolute(html_entity_decode($u), 'https://www.dolistore.com/'), $out)));

        return \array_slice($out, 0, $max);
    }

    public static function absolute(string $url, string $base): string
    {
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        if (str_starts_with($url, '//')) {
            return 'https:'.$url;
        }
        $p = parse_url($base);
        $root = ($p['scheme'] ?? 'https').'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '');
        if (str_starts_with($url, '/')) {
            return $root.$url;
        }
        $dir = $p['path'] ?? '/';
        $dir = str_ends_with($dir, '/') ? $dir : \dirname($dir).'/';
        $path = $dir.$url;
        // resolve ./ and ../
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ('..' === $seg) {
                array_pop($parts);
            } elseif ('.' !== $seg) {
                $parts[] = $seg;
            }
        }

        return $root.implode('/', $parts);
    }
}

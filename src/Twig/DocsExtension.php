<?php

namespace App\Twig;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use League\CommonMark\Node\Inline\Text;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * README and changelog of a module (RM3947) shown on its page: Markdown rendered without any HTML of
 * the file (stripped) nor unsafe links; relative links point to the file in its repository; images
 * become links (nothing is loaded from elsewhere). Other formats (txt, rst) stay plain text.
 */
final class DocsExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [new TwigFilter('module_doc', $this->render(...), ['is_safe' => ['html']])];
    }

    /** @param 'readme'|'changelog' $kind */
    public function render(?string $text, ?array $docs, string $kind = 'readme'): string
    {
        if (null === $text || '' === $text) {
            return '';
        }
        $path = $docs[$kind.'_path'] ?? '';
        if (!preg_match('/\.(md|markdown)$/i', (string) $path)) {
            return '<pre class="doc-plain">'.htmlspecialchars($text, ENT_QUOTES).'</pre>';
        }
        $base = self::bases((string) ($docs['repo'] ?? ''), (string) ($docs['commit'] ?? 'HEAD'), \dirname((string) $path));
        $converter = new GithubFlavoredMarkdownConverter(['html_input' => 'strip', 'allow_unsafe_links' => false, 'max_nesting_level' => 30]);
        $converter->getEnvironment()->addEventListener(DocumentParsedEvent::class, static function (DocumentParsedEvent $event) use ($base) {
            $walker = $event->getDocument()->walker();
            $images = [];
            while ($e = $walker->next()) {
                $node = $e->getNode();
                if (!$e->isEntering()) {
                    continue;
                }
                if ($node instanceof Image) {
                    $images[] = $node;
                } elseif ($node instanceof Link) {
                    $node->setUrl(self::absolute($node->getUrl(), $base['blob']));
                }
            }
            foreach ($images as $image) {
                $alt = trim(implode('', array_map(static fn ($c) => $c instanceof Text ? $c->getLiteral() : '', iterator_to_array($image->children()))));
                $link = new Link(self::absolute($image->getUrl(), $base['raw']), '🖼 '.('' !== $alt ? $alt : 'image'));
                $image->replaceWith($link);
            }
        });

        return (string) $converter->convert($text);
    }

    /** @return array{blob: string, raw: string} the URLs a relative link of the file is resolved against */
    private static function bases(string $repo, string $commit, string $dir): array
    {
        $dir = '.' === $dir || '' === $dir ? '' : trim($dir, '/').'/';
        $host = (string) parse_url($repo, PHP_URL_HOST);
        if ('github.com' === $host) {
            $path = trim((string) parse_url($repo, PHP_URL_PATH), '/');

            return ['blob' => "$repo/blob/$commit/$dir", 'raw' => "https://raw.githubusercontent.com/$path/$commit/$dir"];
        }
        if (preg_match('/gitlab|framagit|inligit/', $host)) {
            return ['blob' => "$repo/-/blob/$commit/$dir", 'raw' => "$repo/-/raw/$commit/$dir"];
        }

        return ['blob' => "$repo/src/commit/$commit/$dir", 'raw' => "$repo/raw/commit/$commit/$dir"]; // Gitea, Gogs, Forgejo
    }

    private static function absolute(string $url, string $base): string
    {
        if ('' === $url || '' === $base || preg_match('#^([a-z][a-z0-9+.-]*:|//|\#)#i', $url)) {
            return $url;
        }
        if (str_starts_with($url, '/')) {
            // from the root of the repository: drop the folder part of the base
            return preg_replace('#^((?:https?://[^/]+/[^/]+/[^/]+)(?:/-)?/(?:blob|raw|src/commit|raw/commit)/[^/]+/).*$#', '$1', $base).ltrim($url, '/');
        }

        return $base.$url;
    }
}

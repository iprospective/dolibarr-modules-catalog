<?php

namespace App\Help;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The documents of the repository shown in the Help menu (RM3990): README, changelog, roadmap…, read
 * from the deployed code (the same files as on GitHub). A link to another of these documents stays
 * in the Help pages; a link to any other file of the repository goes to GitHub.
 */
final class HelpDocs
{
    /** slug => [file in the repository, title] */
    public const DOCS = [
        'readme' => ['README.md', 'README'],
        'changelog' => ['CHANGELOG.md', 'Changelog'],
        'roadmap' => ['docs/ROADMAP.md', 'Roadmap'],
        'donnees' => ['docs/DATA.md', 'Données'],
        'comptes' => ['docs/ACCOUNTS.md', 'Comptes'],
    ];
    public const REPOSITORY = 'https://github.com/iprospective/dolibarr-modules-catalog';

    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $dir,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function markdown(string $doc): ?string
    {
        $file = $this->dir.'/'.(self::DOCS[$doc][0] ?? '');
        if (!isset(self::DOCS[$doc]) || !is_file($file)) {
            return null;
        }

        return (string) file_get_contents($file);
    }

    /** A section of a document ("## title" up to the next "## "), without its title. */
    public function section(string $doc, string $title): ?string
    {
        $md = $this->markdown($doc) ?? '';
        if (!preg_match('/^## '.preg_quote($title, '/').'\s*\n(.*?)(?=^## |\z)/ms', $md, $m)) {
            return null;
        }

        return trim($m[1]);
    }

    public function render(string $markdown, string $doc): string
    {
        $from = \dirname(self::DOCS[$doc][0]);
        $converter = new GithubFlavoredMarkdownConverter(['html_input' => 'escape', 'allow_unsafe_links' => false, 'max_nesting_level' => 30]);
        $converter->getEnvironment()->addEventListener(DocumentParsedEvent::class, function (DocumentParsedEvent $event) use ($from) {
            foreach ($event->getDocument()->iterator() as $node) {
                if ($node instanceof Link) {
                    $node->setUrl($this->target($node->getUrl(), $from));
                }
            }
        });

        return (string) $converter->convert($markdown);
    }

    /** A relative link of a document → its Help page, or the file on GitHub. */
    private function target(string $url, string $from): string
    {
        if ('' === $url || '#' === $url[0] || preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            return $url;
        }
        [$path, $anchor] = array_pad(explode('#', $url, 2), 2, null);
        $parts = [];
        foreach (explode('/', ('.' === $from ? '' : $from.'/').$path) as $p) {
            if ('..' === $p) {
                array_pop($parts);
            } elseif ('' !== $p && '.' !== $p) {
                $parts[] = $p;
            }
        }
        $path = implode('/', $parts);
        foreach (self::DOCS as $slug => [$file]) {
            if ($file === $path) {
                return $this->urls->generate('help_doc', ['doc' => $slug]).(null !== $anchor ? '#'.$anchor : '');
            }
        }

        return self::REPOSITORY.(str_ends_with($url, '/') || !str_contains(basename($path), '.') && 'LICENSE' !== $path ? '/tree/main/' : '/blob/main/').$path;
    }
}

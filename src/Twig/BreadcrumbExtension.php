<?php

namespace App\Twig;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * breadcrumb_section(route): the section of a page for the default breadcrumb
 * "Dashboard › <section> › <page>" — [label, url], or null for the dashboard itself.
 * mark_current (filter, on a block of links: page tools, drop-down menus): the links to the page
 * being shown get class "active" and aria-current="page".
 */
final class BreadcrumbExtension extends AbstractExtension
{
    /** route prefix => [label, route of the section page] (first match wins) */
    private const SECTIONS = [
        'home' => null,
        'module_' => ['Modules', 'module_index'],
        'quality_' => ['Modules', 'module_index'],
        'editor_' => ['Éditeurs', 'editor_index'],
        'person_' => ['Contributeurs', 'person_index'],
        'feature_' => ['Fonctionnalités', 'feature_classes'],
        'who_' => ['Qui a travaillé sur… ?', 'who_worked_on'],
        'core_proposal_' => ['Cœur : PR et tickets', 'core_proposal_index'],
        'community_' => ['Communauté', 'community_partners'],
        'help_' => ['Aide', 'help_index'],
        'account_' => ['Mon compte', 'account_settings'],
        'admin_' => ['Administration', 'admin_users'],
    ];

    public function __construct(private readonly UrlGeneratorInterface $urls, private readonly RequestStack $requests)
    {
    }

    public function getFilters(): array
    {
        return [new TwigFilter('mark_current', $this->markCurrent(...), ['is_safe' => ['html'], 'pre_escape' => null])];
    }

    /**
     * A link is the current page when its path is the path shown and each of its query parameters
     * has the value shown (a link without parameters matches the page whatever its filters). A link
     * to an anchor of the same page ("#avis") is never "current".
     */
    public function markCurrent(string $html): string
    {
        $request = $this->requests->getCurrentRequest();
        if (null === $request || '' === trim($html)) {
            return $html;
        }
        $path = $request->getPathInfo();
        $query = $request->query->all();

        return (string) preg_replace_callback('/<a\b([^>]*)>/i', static function (array $m) use ($path, $query): string {
            if (!preg_match('/\shref="([^"]*)"/i', $m[1], $h) || str_starts_with($h[1], '#') || str_contains($m[1], 'aria-current')) {
                return $m[0];
            }
            $href = html_entity_decode($h[1], ENT_QUOTES);
            $parts = parse_url($href);
            if (false === $parts || isset($parts['host']) || ($parts['path'] ?? '') !== $path) {
                return $m[0];
            }
            parse_str($parts['query'] ?? '', $wanted);
            foreach ($wanted as $k => $v) {
                if (($query[$k] ?? null) != $v) {
                    return $m[0];
                }
            }
            $attrs = preg_match('/\sclass="([^"]*)"/i', $m[1])
                ? preg_replace('/\sclass="([^"]*)"/i', ' class="$1 active"', $m[1], 1)
                : $m[1].' class="active"';

            return '<a'.$attrs.' aria-current="page">';
        }, $html);
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('breadcrumb_section', $this->section(...))];
    }

    /** @return array{label: string, url: string}|null */
    public function section(?string $route): ?array
    {
        foreach (self::SECTIONS as $prefix => $section) {
            if (null !== $route && ($route === $prefix || str_starts_with($route, $prefix))) {
                return null === $section ? null : ['label' => $section[0], 'url' => $this->urls->generate($section[1])];
            }
        }

        return null;
    }
}
